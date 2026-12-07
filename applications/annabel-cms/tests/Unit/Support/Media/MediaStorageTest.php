<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Media;

use Codemonster\Cms\Support\Media\MediaFailure;
use Codemonster\Cms\Support\Media\MediaStorage;
use PHPUnit\Framework\TestCase;

final class MediaStorageTest extends TestCase
{
    private const PNG_PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jCk0AAAAASUVORK5CYII=';

    private string $path;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'annabel-media-');
        self::assertIsString($path);
        $this->path = $path;
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testRecognizesRasterDimensionsAndFileTypeFromBytes(): void
    {
        $pixel = base64_decode(self::PNG_PIXEL, true);
        self::assertIsString($pixel);
        file_put_contents($this->path, $pixel);
        self::assertSame(
            ['mime' => 'image/png', 'size' => strlen($pixel), 'width' => 1, 'height' => 1],
            MediaStorage::inspect($this->path, 'Фото.PNG'),
        );
        $this->expectExceptionMessage('media_unsupported_type');
        MediaStorage::inspect($this->path, 'note.txt');
    }

    public function testPlainTextHasNoImageDimensions(): void
    {
        $text = "A plain text file.\n";
        file_put_contents($this->path, $text);
        self::assertSame(
            ['mime' => 'text/plain', 'size' => strlen($text), 'width' => null, 'height' => null],
            MediaStorage::inspect($this->path, 'note.txt'),
        );
    }

    public function testRejectsOversizeFilesBeforeInspection(): void
    {
        file_put_contents($this->path, str_repeat('x', MediaStorage::MAX_BYTES + 1));
        $this->expectException(MediaFailure::class);
        $this->expectExceptionMessage('media_invalid_size');
        MediaStorage::inspect($this->path, 'large.txt');
    }

    public function testNamesCannotContainPathSegments(): void
    {
        file_put_contents($this->path, 'A plain text file.');
        $this->expectExceptionMessage('media_invalid_name');
        MediaStorage::inspect($this->path, 'folder/note.txt');
    }
}
