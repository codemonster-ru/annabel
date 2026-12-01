<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

final class ComponentTransport
{
    /** @param array<string,mixed> $server */
    public static function rejection(array $server): ?int
    {
        $target = $server['REQUEST_URI'] ?? null;
        $path = is_string($target) ? explode('?', $target, 2)[0] : '';
        if (preg_match('~\A/admin/pages/(structured|content-preview)(?:/[0-9]+)?/*\z~D', $path, $matches) !== 1
            || strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) !== 'POST'
        ) {
            return null;
        }
        $length = $server['CONTENT_LENGTH'] ?? null;
        if (!is_string($length) && !is_int($length) || !preg_match('/\A[0-9]+\z/D', (string) $length)
            || isset($server['HTTP_TRANSFER_ENCODING'])) {
            return 411;
        }
        if ((int) $length > ComponentDocument::TRANSPORT_BYTES) {
            return 413;
        }
        $contentType = explode(';', strtolower((string) ($server['CONTENT_TYPE'] ?? '')), 2)[0];
        $required = $matches[1] === 'structured' ? 'application/json' : 'multipart/form-data';

        return trim($contentType) === $required ? null : 415;
    }
}
