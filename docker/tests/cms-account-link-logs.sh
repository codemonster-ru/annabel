#!/usr/bin/env bash
# Run with a local CMS CLI development image and the local Compose nginx image.
set -euo pipefail

php_image=${1:?Usage: cms-account-link-logs.sh LOCAL_PHP_DEV_IMAGE}
nginx_image=nginx:1.28.3-alpine
root=$(cd "$(dirname "$0")/../.." && pwd)
fixture=$(mktemp -d "${TMPDIR:-/tmp}/annabel-account-link-logs.XXXXXX")
php_id=
nginx_id=
cleanup() {
    if [ -n "$nginx_id" ]; then docker rm -f "$nginx_id" >/dev/null 2>&1 || true; fi
    if [ -n "$php_id" ]; then docker rm -f "$php_id" >/dev/null 2>&1 || true; fi
    rm -rf "$fixture"
}
trap cleanup EXIT

mkdir -p "$fixture/tls" "$fixture/app/vendor/bin" "$fixture/app/vendor/codemonster-ru" "$fixture/app/public"
touch "$fixture/app/vendor/autoload.php"
for package in annabel database datetime http security session ui view; do
    ln -s /tmp "$fixture/app/vendor/codemonster-ru/$package"
done
cat > "$fixture/app/vendor/bin/annabel" <<'PHP'
<?php
file_put_contents('/tmp/annabel-upstream.pid', (string) getmypid());
pcntl_exec(PHP_BINARY, ['-S', '127.0.0.1:8001', '-t', 'public', 'fixture-router.php']);
PHP
cat > "$fixture/app/fixture-router.php" <<'PHP'
<?php
// Route this synthetic request through the PHP server's own access logging.
if (isset($_GET['fixture_static'])) {
    return false;
}
header('Referrer-Policy: ' . ($_SERVER['REQUEST_URI'] === '/health' ? 'origin' : 'no-referrer'));
header('Cache-Control: private, no-store');
echo $_SERVER['HTTP_X_FORWARDED_PROTO'], '|', $_SERVER['HTTP_HOST'], '|', $_GET['token'] ?? '';
PHP

php_id=$(docker run --rm -d --pull never -p 127.0.0.1::8443 \
    -v "$fixture/app:/workspace/applications/annabel-cms:ro" \
    -v "$fixture/tls:/run/annabel-cms-tls" \
    -v "$root/docker/php/serve-cms:/tmp/serve-cms:ro" \
    --entrypoint /bin/bash "$php_image" -c 'bash /tmp/serve-cms; exec sleep 120')
for _ in {1..20}; do
    [ -s "$fixture/tls/cert.pem" ] && break
    sleep 1
done
if [ ! -s "$fixture/tls/cert.pem" ]; then
    docker logs "$php_id" >&2
    exit 1
fi

nginx_id=$(docker run --rm -d --pull never --network "container:$php_id" \
    -v "$fixture/tls:/run/annabel-cms-tls:ro" \
    -v "$root/docker/nginx/cms-local.conf:/etc/nginx/conf.d/default.conf:ro" \
    "$nginx_image")
address=$(docker port "$php_id" 8443/tcp)
[[ "$address" == 127.0.0.1:* ]]
port=${address##*:}
origin="https://localhost:$port"
request() {
    curl --noproxy '*' --cacert "$fixture/tls/cert.pem" --max-time 3 \
        --silent --show-error --dump-header "$fixture/headers" "$@"
}
response_header() {
    awk -v name="$1" 'tolower($1) == name ":" { sub(/\r$/, ""); sub(/^[^:]*:[ \t]*/, ""); print }' "$fixture/headers"
}
for _ in {1..20}; do
    if request --fail "$origin/health" >/dev/null 2>&1; then break; fi
    sleep 1
done
test "$(request --fail "$origin/health")" = "https|localhost:$port|"
test "$(response_header referrer-policy)" = origin

marker=synthetic-local-log-marker
for route in forgot-password reset-password invitation verify-email; do
    test "$(request --fail "$origin/admin/$route?token=$marker")" = "https|localhost:$port|$marker"
    test "$(response_header referrer-policy)" = no-referrer
    test "$(response_header cache-control)" = 'private, no-store'
    result=$(request --output /dev/null --write-out '%{http_code}' "$origin/admin/$route?token=$marker&fixture_static=1")
    test "$result" = 404
    test "$(response_header referrer-policy)" = no-referrer
done

# The upstream is only the synthetic built-in PHP server in this fixture.
docker exec "$php_id" sh -ec 'kill -TERM "$(cat /tmp/annabel-upstream.pid)"'
result=
for _ in {1..10}; do
    result=$(request --output /dev/null --write-out '%{http_code}' "$origin/admin/reset-password?token=$marker")
    test "$result" = 502 && break
    sleep 1
done
test "$result" = 502
for route in forgot-password reset-password invitation verify-email; do
    result=$(request --output /dev/null --write-out '%{http_code}' "$origin/admin/$route?token=$marker")
    test "$result" = 502
    test "$(response_header referrer-policy)" = no-referrer
done
ordinary_result=$(request --output /dev/null --write-out '%{http_code}' "$origin/health")
test "$ordinary_result" = 502
test -z "$(response_header referrer-policy)"

docker logs "$php_id" > "$fixture/php.log" 2>&1
docker logs "$nginx_id" > "$fixture/nginx.log" 2>&1
if grep -Fq "$marker" "$fixture/php.log" "$fixture/nginx.log"; then
    printf '%s\n' 'Synthetic account-link query marker appeared in a local log.' >&2
    exit 1
fi
for route in forgot-password reset-password invitation verify-email; do
    grep -Fq "/admin/$route?[redacted]" "$fixture/php.log"
    grep -Eq "\"GET /admin/$route\" 200 request_id=[a-f0-9]{32} upstream_status=200" "$fixture/nginx.log"
    grep -Eq "\"GET /admin/$route\" 502 request_id=[a-f0-9]{32} upstream_status=502" "$fixture/nginx.log"
done
grep -Eq 'connect\(\) failed .*request: "GET /health HTTP/' "$fixture/nginx.log"

printf '%s\n' 'CMS local account-link logs and referrer-policy smoke passed (healthy upstream and gateway failure).'
