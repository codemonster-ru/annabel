<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Http\Request;
use Codemonster\Http\Response;

/** @internal Defer body capture until the installed route format is known. */
final class ModuleIncomingRequest
{
    public const MAX_BYTES = 16_384;

    /** @param array<string, mixed> $server */
    public static function owner(array $server): ?string
    {
        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return null;
        }
        $uri = $server['REQUEST_URI'] ?? '';
        if (!is_string($uri) || preg_match('~\A/extensions/([a-z0-9-]+/[a-z0-9-]+)/api/[a-z0-9][a-z0-9_/-]*(?:\?|\z)~D', $uri, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function head(): Request
    {
        $server = array_filter($_SERVER, static fn (mixed $key): bool => is_string($key), ARRAY_FILTER_USE_KEY);
        $headers = [];
        foreach ($server as $key => $value) {
            if (is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($key, 5))] = $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'CONTENT-TYPE', 'CONTENT_LENGTH' => 'CONTENT-LENGTH'] as $key => $header) {
            if (is_string($server[$key] ?? null)) {
                $headers[$header] = $server[$key];
            }
        }

        return (new Request('POST', (string) $server['REQUEST_URI'], $_GET, headers: $headers, server: $server))
            ->withCookieParams($_COOKIE);
    }

    public static function capture(Request $head): Request|Response
    {
        $length = $head->header('Content-Length');
        if (!is_string($length) || !preg_match('/\A[0-9]+\z/D', $length) || $head->hasHeader('Transfer-Encoding')) {
            return self::failure('module_body_length_required', 411);
        }
        if ((int) $length > self::MAX_BYTES) {
            return self::failure('module_body_limit', 413);
        }
        if (trim(explode(';', strtolower((string) $head->header('Content-Type')), 2)[0]) !== 'application/json') {
            return self::failure('module_content_type', 415);
        }
        if ($head->hasHeader('X-HTTP-Method-Override')) {
            return self::failure('module_method_override', 422);
        }
        $raw = file_get_contents('php://input', length: self::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) !== (int) $length) {
            return is_string($raw) && strlen($raw) > self::MAX_BYTES
                ? self::failure('module_body_limit', 413) : self::failure('module_body_length_invalid', 422);
        }

        return (new Request(
            'POST',
            (string) $head->getUri(),
            $head->query(),
            headers: $head->headers(),
            rawBody: $raw,
            server: $head->getServerParams(),
        ))->withCookieParams($head->getCookieParams());
    }

    private static function failure(string $code, int $status): Response
    {
        return Response::json(['code' => $code], $status, ['Cache-Control' => 'private, no-store']);
    }
}
