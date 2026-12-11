<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Package\PackageBuilder;
use Codemonster\Cms\Support\Distribution\Package\PackageError;
use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Package\UstarHeader;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use stdClass;

/** @phpstan-import-type Inventory from \Codemonster\Cms\Support\Distribution\Package\PackageTree */
abstract class PackageTestCase extends TestCase
{
    protected string $area;
    protected string $output;
    protected string $staging;
    protected EnvelopeCodec $codec;

    protected function setUp(): void
    {
        $this->area = realpath(sys_get_temp_dir()) . '/annabel-g2-test-' . bin2hex(random_bytes(8));
        mkdir($this->area, 0700);
        $this->output = $this->directory('build');
        $this->staging = $this->directory('stage');
        $this->codec = new EnvelopeCodec();
    }

    protected function tearDown(): void
    {
        self::remove($this->area);
    }

    protected function directory(string $name): string
    {
        $full = $this->area . '/' . $name;
        mkdir($full, 0700, true);

        return $full;
    }

    protected static function fixtures(): string
    {
        return dirname(__DIR__, 4) . '/fixtures';
    }

    /** @return array{path: string, wrapper: string, package: stdClass, compatibility: stdClass, requires: stdClass, inventory: Inventory} */
    protected function minimal(?string $source = null): array
    {
        return (new PackageBuilder())->build(
            $source ?? self::fixtures() . '/modules-v2/minimal',
            $this->output,
            PackageKind::Module,
            'codemonster/minimal',
        );
    }

    /** @param array{wrapper: string, package: stdClass, compatibility: stdClass, requires: stdClass} $build */
    protected function projection(array $build): stdClass
    {
        $wrapper = $this->codec->wrapper($build['wrapper']);

        return (object) [
            'repositoryId' => 'reference', 'publisherId' => 'codemonster', 'productId' => $wrapper->productId,
            'extension' => $wrapper->extension, 'owner' => $wrapper->owner, 'package' => clone $build['package'],
            'compatibility' => $build['compatibility'], 'requires' => $build['requires'],
            'publishedAt' => '2026-12-03T00:00:00Z', 'access' => 'free',
        ];
    }

    protected function target(stdClass $projection): PackageTarget
    {
        $bytes = $this->codec->encode($projection);

        return new PackageTarget($bytes, hash('sha256', $bytes));
    }

    protected function rejects(string $code, callable $work): void
    {
        try {
            $work();
        } catch (PackageError $error) {
            self::assertSame($code, $error->getMessage());

            return;
        }

        self::fail('Package operation accepted the negative fixture.');
    }

    protected static function member(string $path, ?string $body): string
    {
        if ($body === null) {
            return (new UstarHeader($path, true, 0))->encode();
        }

        return (new UstarHeader($path, false, strlen($body)))->encode()
            . $body . str_repeat("\0", UstarHeader::padding(strlen($body)));
    }

    /** @param list<string> $members */
    protected static function archive(string $wrapper, array $members): string
    {
        return self::member('package.json', $wrapper) . self::member('artifact', null) . implode('', $members) . str_repeat("\0", 1024);
    }

    /** @return array{path: string, targetRef: string, archiveSha256: string, existing: bool} */
    protected function extractBytes(string $bytes, stdClass $target): array
    {
        $path = $this->area . '/download.tar';
        file_put_contents($path, $bytes);
        $target->package->archiveSha256 = hash('sha256', $bytes);
        $target->package->archiveBytes = strlen($bytes);

        return (new PackageExtractor())->extract($path, $this->target($target), $this->staging);
    }

    protected function noCandidate(): void
    {
        self::assertSame([], array_values(array_filter(scandir($this->staging) ?: [], static fn (string $x): bool =>
            !in_array($x, ['.', '..', '.g2-lock'], true))));
    }

    protected static function copy(string $from, string $to, bool $reverse = false): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0700);
        }
        $entries = array_diff(scandir($from) ?: [], ['.', '..']);
        foreach ($reverse ? array_reverse($entries) : $entries as $entry) {
            $source = $from . '/' . $entry;
            $target = $to . '/' . $entry;
            if (is_dir($source)) {
                self::copy($source, $target, $reverse);
            } else {
                copy($source, $target);
                chmod($target, $reverse ? 0700 : 0600);
                touch($target, $reverse ? 1_700_000_000 : 1_600_000_000);
            }
        }
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }

        chmod($path, 0700);
        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
            self::remove($entry->getPathname());
        }
        rmdir($path);
    }
}
