<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use JsonException;

final class AssetRules
{
    public const SCHEMA = 1;
    public const POLICY = 1;
    public const THEME_POLICY = 2;
    public const MAX_CATALOGUE = 2_097_152;
    public const MAX_FILE = 67_108_864;
    public const UI_COHORT = 'ui-razor/2.0.0';

    private const SEGMENT = '[a-z][a-z0-9]*(?:-[a-z0-9]+)*';
    private const MIMES = [
        'css' => 'text/css',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'json' => 'application/json',
        'txt' => 'text/plain',
    ];

    public static function validId(string $id): bool
    {
        return strlen($id) <= 128
            && preg_match('~\A' . self::SEGMENT . '(?:/' . self::SEGMENT . ')+:' . self::SEGMENT . '\z~D', $id) === 1;
    }

    public static function validDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    public static function mime(string $path): string
    {
        if (strlen($path) > 240 || preg_match('~\A[A-Za-z0-9][A-Za-z0-9_.-]*(?:/[A-Za-z0-9][A-Za-z0-9_.-]*)*\z~D', $path) !== 1) {
            throw new AssetFailure('asset_path_invalid');
        }

        return self::MIMES[pathinfo($path, PATHINFO_EXTENSION)] ?? throw new AssetFailure('asset_mime_unsupported');
    }

    /** @return array{sha256: string, mime: string, size: int} */
    public static function inspect(string $root, string $path): array
    {
        $mime = self::mime($path);
        $file = ArtifactIntegrity::path($root, $path);
        $size = filesize($file);
        if ($size === false || $size < 1 || $size > self::MAX_FILE) {
            throw new AssetFailure('asset_size_invalid ' . $path);
        }
        $sample = file_get_contents($file, length: min(1024, $size));
        if (!is_string($sample) || !self::matchesFormat($sample, $mime)) {
            throw new AssetFailure('asset_mime_mismatch ' . $path);
        }
        $digest = hash_file('sha256', $file);
        if ($digest === false) {
            throw new AssetFailure('asset_unreadable ' . $path);
        }

        return ['sha256' => $digest, 'mime' => $mime, 'size' => $size];
    }

    private static function matchesFormat(string $sample, string $mime): bool
    {
        return match ($mime) {
            'font/woff2' => str_starts_with($sample, 'wOF2'),
            'image/png' => str_starts_with($sample, "\x89PNG\r\n\x1a\n"),
            'image/gif' => str_starts_with($sample, 'GIF87a') || str_starts_with($sample, 'GIF89a'),
            'image/jpeg' => str_starts_with($sample, "\xff\xd8\xff"),
            'image/webp' => str_starts_with($sample, 'RIFF') && substr($sample, 8, 4) === 'WEBP',
            'image/x-icon' => str_starts_with($sample, "\x00\x00\x01\x00"),
            'image/svg+xml' => preg_match('/(?:\A|\?>)\s*<svg[\s>]/', ltrim($sample)) === 1,
            'application/json' => preg_match('/\A\s*[{\[]/', $sample) === 1,
            default => !str_contains($sample, "\0") && !preg_match('/\A\s*<(?:\?php|!DOCTYPE|html[ >])/i', $sample),
        };
    }

    /** @param array<mixed> $data */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public static function read(string $file, int $limit = self::MAX_CATALOGUE): array
    {
        $bytes = @file_get_contents($file, length: $limit + 1);
        if ($bytes === false || strlen($bytes) > $limit || !str_starts_with($bytes, '{')) {
            throw new AssetFailure('asset_metadata_unavailable');
        }

        try {
            $data = json_decode($bytes, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new AssetFailure('asset_metadata_invalid', previous: $failure);
        }
        if (!is_array($data)) {
            throw new AssetFailure('asset_metadata_invalid');
        }

        return $data;
    }
}
