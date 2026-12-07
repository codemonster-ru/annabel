<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Cms\Modules\Core\AdmissionOwnershipIndex;
use PHPUnit\Framework\TestCase;

final class AdmissionOwnershipIndexTest extends TestCase
{
    private const OPERATOR_PIN = 'CMS_DISTRIBUTION_OPERATOR_UID';
    private const RELEASE_PIN = 'CMS_EXTENSION_RELEASE_SHA256';

    private string $root;
    private string $workspace;
    /** @var array<string, mixed> */
    private array $previousPins = [];

    protected function setUp(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('Admission ownership tests require POSIX identity checks.');
        }
        $base = realpath(sys_get_temp_dir());
        self::assertIsString($base);
        $uid = posix_geteuid();
        for ($parent = $base; $parent !== '/'; $parent = dirname($parent)) {
            $stat = lstat($parent);
            if ($stat === false || ($stat['mode'] & 0170022) !== 0040000 || !in_array($stat['uid'], [0, $uid], true)) {
                self::markTestSkipped('Set TMPDIR to a directory with protected ancestors.');
            }
        }
        $this->workspace = $base . '/annabel-ownership-' . bin2hex(random_bytes(6));
        $this->root = $this->workspace . '/extensions';
        self::assertTrue(mkdir($this->root, 0700, true));
        $pins = [self::OPERATOR_PIN => $uid, self::RELEASE_PIN => str_repeat('a', 64)];
        $this->previousPins = array_intersect_key($_ENV, $pins);
        foreach ($pins as $name => $value) {
            $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->workspace)) {
            return;
        }
        foreach ([self::OPERATOR_PIN, self::RELEASE_PIN] as $name) {
            unset($_ENV[$name]);
        }
        foreach ($this->previousPins as $name => $value) {
            $_ENV[$name] = $value;
        }
        foreach (glob($this->root . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->root);
        rmdir($this->workspace);
    }

    public function testSelectsEveryVersionAndPotentialCollisionWithoutSelectingUnrelatedTrees(): void
    {
        [$entries, $namespaces] = $this->catalogue([
            ['example/clock', '1.0.0', 'AnnabelExtension\\Example\\Clock'],
            ['example/clock', '2.0.0', 'AnnabelExtension\\Example\\ClockLegacy'],
            ['local/root', '1.0.0', 'AnnabelExtension\\EXAMPLE\\CLOCKLEGACY\\Nested'],
            ['example/clock-calendar', '1.0.0', 'AnnabelExtension\\Example\\ClockCalendar'],
            ['example', '1.0.0', 'AnnabelExtension\\Operator\\Legacy'],
            ['example/clockwork', '1.0.0', 'AnnabelExtension\\Example\\Clockwork'],
            ['other/module', '1.0.0', 'AnnabelExtension\\Other\\Module'],
        ]);
        $index = new AdmissionOwnershipIndex($this->root);
        self::assertTrue($index->publish($entries, $namespaces));
        self::assertSame(array_slice($entries, 0, 5, true), $index->scope($entries, ['example/clock' => true]));
        self::assertSame([], $index->scope($entries, ['absent/module' => true]));
        $both = $index->scope($entries, ['example/clock' => true, 'other/module' => true]);
        self::assertNotNull($both);
        self::assertSame(array_slice($entries, 0, 5, true) + array_slice($entries, -1, 1, true), $both);
    }

    public function testIndexMustDescribeTheExactAdmissionSnapshot(): void
    {
        [$entries, $namespaces] = $this->catalogue([
            ['example/clock', '1.0.0', 'AnnabelExtension\\Example\\Clock'],
            ['new/module', '1.0.0', 'AnnabelExtension\\New\\Module'],
        ]);
        $before = array_slice($entries, 0, 1, true);
        $index = new AdmissionOwnershipIndex($this->root);
        self::assertNull($index->scope($before, ['example/clock' => true]));
        self::assertTrue($index->publish($before, array_intersect_key($namespaces, $before)));

        // Catalogue committed without the next index.
        self::assertNull($index->scope($entries, ['example/clock' => true]));

        // The next index is staged first. A crash here leaves the old catalogue authoritative.
        self::assertTrue($index->publish($entries, $namespaces));
        self::assertNull($index->scope($before, ['example/clock' => true]));
        self::assertSame($before, $index->scope($entries, ['example/clock' => true]));
    }

    public function testAReleaseSwitchInvalidatesTheIndex(): void
    {
        [$entries, $namespaces] = $this->catalogue([
            ['example/clock', '1.0.0', 'AnnabelExtension\\Example\\Clock'],
        ]);
        $index = new AdmissionOwnershipIndex($this->root);
        self::assertTrue($index->publish($entries, $namespaces));
        self::assertSame($entries, $index->scope($entries, ['example/clock' => true]));

        $_ENV[self::RELEASE_PIN] = str_repeat('b', 64);
        self::assertNull($index->scope($entries, ['example/clock' => true]));
        self::assertTrue($index->publish($entries, $namespaces));
        self::assertSame($entries, $index->scope($entries, ['example/clock' => true]));
    }

    public function testOperatorIgnoresPreparedIndexAfterAuthorityOrDirectoryChanges(): void
    {
        [$entries, $namespaces] = $this->catalogue([
            ['example/clock', '1.0.0', 'AnnabelExtension\\Example\\Clock'],
        ]);
        $index = new AdmissionOwnershipIndex($this->root);
        self::assertTrue($index->publish($entries, $namespaces));
        self::assertSame($namespaces, $index->read($entries));

        $_ENV[self::OPERATOR_PIN] = 'unconfigured';
        self::assertNull($index->read($entries));
        $_ENV[self::OPERATOR_PIN] = posix_geteuid();
        self::assertSame($namespaces, $index->read($entries));

        self::assertTrue(chmod($this->workspace, 0770));
        self::assertNull($index->read($entries));
        self::assertNull($index->scope($entries, ['example/clock' => true]));
        self::assertTrue(chmod($this->workspace, 0700));
        self::assertSame($namespaces, $index->read($entries));
    }

    public function testUnprotectedOrDamagedIndexIsIgnored(): void
    {
        [$entries, $namespaces] = $this->catalogue([
            ['example/clock', '1.0.0', 'AnnabelExtension\\Example\\Clock'],
        ]);
        $index = new AdmissionOwnershipIndex($this->root);
        self::assertTrue($index->publish($entries, $namespaces));
        $file = $this->root . '/admission-ownership.json';
        self::assertTrue(chmod($file, 0644));
        self::assertNull($index->scope($entries, ['example/clock' => true]));

        $original = file_get_contents($file);
        self::assertIsString($original);
        self::assertNotFalse(file_put_contents($file, str_replace('Clock', 'Altered', $original)));
        self::assertTrue(chmod($file, 0444));
        self::assertNull($index->scope($entries, ['example/clock' => true]));

        self::assertTrue($index->publish($entries, $namespaces));
        self::assertTrue(link($file, $this->root . '/alias'));
        self::assertNull($index->scope($entries, ['example/clock' => true]));
    }

    /**
     * @param list<array{string,string,string}> $definitions
     * @return array{array<string,array{id:string,version:string,digest:string}>,array<string,string>}
     */
    private function catalogue(array $definitions): array
    {
        $entries = $namespaces = [];
        foreach ($definitions as [$id, $version, $namespace]) {
            $digest = hash('sha256', $id . '@' . $version);
            $entries[$digest] = ['id' => $id, 'version' => $version, 'digest' => $digest];
            $namespaces[$digest] = $namespace;
        }

        return [$entries, $namespaces];
    }
}
