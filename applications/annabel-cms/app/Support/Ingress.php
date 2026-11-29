<?php

namespace Codemonster\Cms\Support;

use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Http\Request;

final class Ingress
{
    public static function authority(mixed $origin): ?string
    {
        if (!is_string($origin) || !preg_match('~\Ahttps://(\[[0-9A-Fa-f:]+\]|[a-zA-Z0-9.-]+)(?::([1-9][0-9]{0,4}))?\z~D', $origin, $parts)) {
            return null;
        }
        $host = $parts[1];
        if ((str_starts_with($host, '[')
                ? !filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                : !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
            || (isset($parts[2]) && (int) $parts[2] > 65535)
        ) {
            return null;
        }

        return strtolower(substr($origin, strlen('https://')));
    }

    public static function accept(Request $request, mixed $origin, mixed $proxy): void
    {
        $authority = self::authority($origin);
        if ($authority === null || !is_string($proxy) || ($proxy !== '' && !filter_var($proxy, FILTER_VALIDATE_IP))) {
            throw new SetupFailure('invalid_ingress_configuration', 503);
        }

        $server = $request->server();
        $peer = $server['REMOTE_ADDR'] ?? null;
        $proxied = $proxy !== '' && $peer === $proxy;
        Request::setTrustedProxies($proxy === '' ? [] : [$proxy]);
        $nativeTls = in_array($server['HTTPS'] ?? null, ['on', '1'], true);
        $validTransport = $proxied
            ? ($server['HTTP_X_FORWARDED_PROTO'] ?? null) === 'https'
                && filter_var($server['HTTP_X_FORWARDED_FOR'] ?? '', FILTER_VALIDATE_IP) !== false
            : $nativeTls;
        if (!is_string($peer) || !filter_var($peer, FILTER_VALIDATE_IP) || !$validTransport
            || !is_string($server['HTTP_HOST'] ?? null) || strtolower($server['HTTP_HOST']) !== $authority
        ) {
            throw new SetupFailure('request_denied', 400);
        }
    }
}
