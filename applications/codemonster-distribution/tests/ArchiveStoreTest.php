<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Tests;

use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Distribution\Distribution\ArchiveStore;
use PHPUnit\Framework\TestCase;

final class ArchiveStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/distribution-test-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testReturnsVerifiedAndRewoundHandle(): void
    {
        $bytes = 'fixture archive';
        $digest = hash('sha256', $bytes);
        file_put_contents($this->directory . '/' . $digest . '.tar', $bytes);
        $handle = (new ArchiveStore($this->directory))->open($digest, strlen($bytes), PackageKind::Module);
        try {
            self::assertSame($bytes, stream_get_contents($handle));
        } finally {
            fclose($handle);
        }
    }

    public function testArchiveLengthUsesItsPackageKind(): void
    {
        $length = PackageKind::Module->archiveBytes() + 1;
        $path = $this->directory . '/theme';
        $file = fopen($path, 'wb');
        self::assertTrue(ftruncate($file, $length));
        fclose($file);
        $digest = hash_file('sha256', $path);
        rename($path, $this->directory . '/' . $digest . '.tar');
        $store = new ArchiveStore($this->directory);
        $handle = $store->open($digest, $length, PackageKind::Theme);
        try {
            self::assertSame($length, fstat($handle)['size']);
            self::assertSame(0, ftell($handle));
        } finally {
            fclose($handle);
        }

        $this->expectException(ProtocolError::class);
        $this->expectExceptionMessage('invalid_document_integer');
        $store->open($digest, $length, PackageKind::Module);
    }

    public function testRejectsFileWithDifferentDigest(): void
    {
        $digest = hash('sha256', 'aaaa');
        file_put_contents($this->directory . '/' . $digest . '.tar', 'bbbb');
        $this->expectException(ProtocolError::class);
        $this->expectExceptionMessage('archive_conflict');
        (new ArchiveStore($this->directory))->open($digest, 4, PackageKind::Module);
    }

    public function testRejectsLinkedBlobDespiteMatchingBytes(): void
    {
        $bytes = 'same content';
        $digest = hash('sha256', $bytes);
        $source = $this->directory . '/source';
        file_put_contents($source, $bytes);
        link($source, $this->directory . '/' . $digest . '.tar');
        $this->expectException(ProtocolError::class);
        $this->expectExceptionMessage('archive_unavailable');
        (new ArchiveStore($this->directory))->open($digest, strlen($bytes), PackageKind::Module);
    }

    public function testRejectsSymlinkDespiteMatchingBytes(): void
    {
        $bytes = 'same content';
        $digest = hash('sha256', $bytes);
        $source = $this->directory . '/source';
        file_put_contents($source, $bytes);
        symlink($source, $this->directory . '/' . $digest . '.tar');
        $this->expectException(ProtocolError::class);
        $this->expectExceptionMessage('archive_unavailable');
        (new ArchiveStore($this->directory))->open($digest, strlen($bytes), PackageKind::Module);
    }
}
