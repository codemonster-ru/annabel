<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Media;

use Codemonster\Cms\Support\RuntimeDirectory;
use RuntimeException;

final class MediaStorage
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_DIMENSION = 12000;
    private const MAX_PIXELS = 40000000;

    /** @var array<string, array{extensions: list<string>, raster: int|null}> */
    private const TYPES = [
        'image/jpeg' => ['extensions' => ['jpeg', 'jpg'], 'raster' => IMAGETYPE_JPEG],
        'image/png' => ['extensions' => ['png'], 'raster' => IMAGETYPE_PNG],
        'image/webp' => ['extensions' => ['webp'], 'raster' => IMAGETYPE_WEBP],
        'application/pdf' => ['extensions' => ['pdf'], 'raster' => null],
        'text/plain' => ['extensions' => ['txt'], 'raster' => null],
    ];

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{32}\z/', $id) === 1;
    }

    public static function image(string $mime): bool
    {
        return isset(self::TYPES[$mime]['raster']);
    }

    public static function supports(string $mime): bool
    {
        return isset(self::TYPES[$mime]);
    }

    /** @return array{mime: string, size: int, width: int|null, height: int|null} */
    public static function inspect(string $path, string $name): array
    {
        if ($name === '' || strlen($name) > 255 || trim($name) !== $name || str_contains($name, '/')
            || str_contains($name, '\\') || preg_match('/\A[^\p{Cc}]+\z/u', $name) !== 1
        ) {
            throw new MediaFailure('media_invalid_name');
        }

        $size = @filesize($path);
        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new MediaFailure('media_invalid_size');
        }
        if (!extension_loaded('fileinfo')) {
            throw new MediaFailure('media_unavailable', 503);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($mime) || !self::supports($mime)
            || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::TYPES[$mime]['extensions'], true)
        ) {
            throw new MediaFailure('media_unsupported_type');
        }

        $type = self::TYPES[$mime];
        $width = $height = null;
        if ($type['raster'] !== null) {
            $info = @getimagesize($path);
            if ($info === false || $info[2] !== $type['raster'] || $info[0] < 1 || $info[1] < 1
                || $info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION || $info[0] * $info[1] > self::MAX_PIXELS
            ) {
                throw new MediaFailure('media_invalid_image');
            }
            [$width, $height] = $info;
        }

        return ['mime' => $mime, 'size' => $size, 'width' => $width, 'height' => $height];
    }

    public function store(string $temporary, string $id): void
    {
        $path = $this->path($id);
        // Reserve the generated path exclusively before replacing it with the upload.
        $reservation = @fopen($path, 'xb');
        if ($reservation === false) {
            throw new MediaFailure('media_unavailable', 503);
        }
        fclose($reservation);
        if (!@move_uploaded_file($temporary, $path) || !@chmod($path, 0600)) {
            @unlink($path);
            throw new MediaFailure('media_unavailable', 503);
        }
    }

    public function read(string $id, int $size): ?string
    {
        if ($size < 1 || $size > self::MAX_BYTES) {
            return null;
        }
        $path = $this->path($id);
        $before = @lstat($path);
        if ($before === false || ($before['mode'] & 0177777) !== 0100600
            || $before['nlink'] !== 1 || $before['size'] !== $size
        ) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
                || $opened['mode'] !== $before['mode'] || $opened['nlink'] !== 1 || $opened['size'] !== $size
            ) {
                return null;
            }
            $contents = stream_get_contents($handle, $size + 1);

            return is_string($contents) && strlen($contents) === $size ? $contents : null;
        } finally {
            fclose($handle);
        }
    }

    public function remove(string $id): void
    {
        $path = $this->path($id);
        if (!@unlink($path) && (file_exists($path) || is_link($path))) {
            throw new MediaFailure('media_unavailable', 503);
        }
    }

    private function path(string $id): string
    {
        if (!self::validId($id)) {
            throw new MediaFailure('media_not_found', 404);
        }
        try {
            $directory = RuntimeDirectory::prepare(base_path(), 'storage/app/media');
        } catch (RuntimeException) {
            throw new MediaFailure('media_unavailable', 503);
        }

        return $directory . '/' . $id . '.bin';
    }
}
