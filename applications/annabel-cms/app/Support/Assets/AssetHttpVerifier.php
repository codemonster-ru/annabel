<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

final class AssetHttpVerifier
{
    public static function verify(string $origin, string $generation, mixed $files, ?string $caFile, int $staticMaxAge): void
    {
        if (!preg_match('~\Ahttps://(?:[A-Za-z0-9.-]+|\[[a-fA-F0-9:]+\])(?::[0-9]{1,5})?\z~D', $origin)
            || filter_var($origin, FILTER_VALIDATE_URL) === false || !is_array($files)) {
            throw new AssetFailure('asset_http_origin_invalid');
        }
        $context = stream_context_create([
            'http' => ['follow_location' => 0, 'timeout' => 5, 'ignore_errors' => true, 'header' => 'Accept-Encoding: identity'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true] + ($caFile === null ? [] : ['cafile' => $caFile]),
        ]);
        $prefix = $origin . '/_assets/' . $generation . '/';
        foreach ($files as $path => $meta) {
            if (!is_string($path) || !is_array($meta)) {
                throw new AssetFailure('asset_http_inventory_invalid');
            }
            [$status, $headers, $sha256, $size] = self::inspect($prefix . $path, $context);
            $type = strtok(strtolower($headers['content-type'] ?? ''), ';');
            if ($type === 'application/javascript') {
                $type = 'text/javascript';
            }
            if ($status !== 200 || $type !== $meta['mime'] || $sha256 !== $meta['sha256']
                || $size !== $meta['size'] || strtolower($headers['x-content-type-options'] ?? '') !== 'nosniff'
                || preg_replace('/\s+/', '', strtolower($headers['cache-control'] ?? '')) !== 'public,max-age=' . $staticMaxAge . ',immutable') {
                throw new AssetFailure('asset_http_delivery_invalid ' . $path);
            }
        }
        foreach (['missing-' . bin2hex(random_bytes(8)) . '.js', 'catalogue.json', 'admin/.vite/manifest.json'] as $missing) {
            [$status] = self::inspect($prefix . $missing, $context);
            if ($status !== 404) {
                throw new AssetFailure('asset_http_missing_not_static ' . $missing);
            }
        }
    }

    /**
     * @param resource $context
     *
     * @return array{int, array<string, string>, string, int}
     */
    private static function inspect(string $url, $context): array
    {
        $file = @fopen($url, 'rb', false, $context);
        if ($file === false) {
            throw new AssetFailure('asset_http_unavailable');
        }
        try {
            $raw = stream_get_meta_data($file)['wrapper_data'] ?? [];
            $headers = [];
            $status = 0;
            foreach ($raw as $line) {
                if (preg_match('/^HTTP\/\S+ (\d{3})\b/', $line, $match)) {
                    $status = (int) $match[1];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower($name);
                    if (in_array($name, ['content-type', 'x-content-type-options', 'cache-control'], true) && isset($headers[$name])) {
                        throw new AssetFailure('asset_http_duplicate_header');
                    }
                    $headers[$name] = trim($value);
                }
            }
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $file, AssetRules::MAX_FILE + 1);

            return [$status, $headers, hash_final($hash), $bytes];
        } finally {
            fclose($file);
        }
    }
}
