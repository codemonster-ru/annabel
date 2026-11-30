<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Assets;

use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetPublisher;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\AssetStore;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class AssetStoreTest extends TestCase
{
    private string $root;
    private AssetStore $store;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/annabel-asset-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root));
        self::assertTrue(mkdir($this->root . '/store'));
        $this->store = new AssetStore($this->root . '/store');
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testInterruptedStagingCannotChangeServedBytes(): void
    {
        $a = $this->publish('body{color:red}');
        self::assertSame($a, $this->publish('body{color:red}'));
        $b = $this->publish('body{color:blue}');
        self::assertNotSame($a, $b);
        self::assertSame('body{color:red}', file_get_contents($this->directory($a) . '/public/core/main.css'));
        self::assertSame('body{color:blue}', file_get_contents($this->directory($b) . '/public/core/main.css'));

        try {
            $this->store->publish(static function (string $stage): never {
                file_put_contents($stage . '/partial', 'interrupted');
                throw new AssetFailure('interrupted');
            });
            self::fail('Expected interrupted staging to fail.');
        } catch (AssetFailure $failure) {
            self::assertSame('interrupted', $failure->getMessage());
        }
        self::assertSame([], glob($this->root . '/store/staging/*'));
        $this->store->verify($a);
        $this->store->verify($b);
    }

    public function testFailedRenameLeavesThePreviousGenerationIntact(): void
    {
        $existing = $this->publish('body{color:red}');
        $generations = dirname($this->directory($existing));
        $retained = $this->root . '/temporarily-unavailable';
        set_error_handler(static fn (): bool => true);
        try {
            $this->store->publish(static function (string $stage) use ($generations, $retained): array {
                AssetPublisher::directory($stage . '/public/core');
                file_put_contents($stage . '/public/core/main.css', 'body{color:blue}');
                if (!rename($generations, $retained)) {
                    throw new AssetFailure('fixture_setup_failed');
                }

                return [
                    'entries' => [],
                    'files' => ['core/main.css' => AssetRules::inspect($stage . '/public', 'core/main.css')],
                ];
            });
            self::fail('Expected the final rename to fail.');
        } catch (AssetFailure $failure) {
            self::assertSame('asset_publication_atomic_failure', $failure->getMessage());
        } finally {
            restore_error_handler();
            if (is_dir($retained)) {
                self::assertTrue(rename($retained, $generations));
            }
        }
        self::assertSame([], glob($this->root . '/store/staging/*'));
        self::assertSame('body{color:red}', file_get_contents($this->directory($existing) . '/public/core/main.css'));
        $this->store->verify($existing);
    }

    public function testCorruptionInvalidatesReadinessAndRequiresOperatorRecovery(): void
    {
        $generation = $this->publish('body{color:red}');
        $directory = $this->directory($generation);
        file_put_contents($directory . '/ready', '{}');
        self::assertSame($generation, $this->store->catalogue($generation, AssetScope::Public)->generation);
        file_put_contents($directory . '/public/core/main.css', 'invalid');
        try {
            $this->store->check($generation);
            self::fail('Expected a corrupt file to invalidate readiness.');
        } catch (AssetFailure $failure) {
            self::assertStringContainsString('asset_file_integrity', $failure->getMessage());
        }
        self::assertFileDoesNotExist($directory . '/ready');
        $this->expectExceptionMessage('asset_generation_unavailable');
        $this->store->catalogue($generation, AssetScope::Public);
    }

    public function testCorruptExistingPublicationIsNotReplaced(): void
    {
        $generation = $this->publish('body{color:red}');
        $file = $this->directory($generation) . '/public/core/main.css';
        file_put_contents($file, 'unexpected');
        try {
            $this->publish('body{color:red}');
            self::fail('Expected conflicting generation to fail.');
        } catch (AssetFailure $failure) {
            self::assertStringContainsString('asset_file_integrity', $failure->getMessage());
        }
        self::assertSame('unexpected', file_get_contents($file));
    }

    public function testRetirementArchiveDryRunRestoreAndEmergencyWithdrawal(): void
    {
        $old = $this->publish('body{color:red}');
        $active = $this->publish('body{color:blue}');
        $this->publish('body{color:green}');
        file_put_contents($this->root . '/store/state.json', AssetRules::encode([
            'active' => $active,
            'last_served' => [$old => time() - 31 * 86400, $active => time()],
        ]));
        $archive = $this->root . '/archive';
        foreach (AssetPublisher::allFiles($this->directory($old)) as $file) {
            AssetPublisher::directory(dirname($archive . '/' . $file));
            self::assertTrue(copy($this->directory($old) . '/' . $file, $archive . '/' . $file));
        }
        $activeResult = $this->store->retire($active, null, false, 30 * 86400);
        self::assertContains('active_generation', $activeResult['reasons']);
        self::assertSame(
            ['generation' => $old, 'reasons' => [], 'retired' => false],
            $this->store->retire($old, $archive, false, 30 * 86400),
        );
        self::assertDirectoryExists($this->directory($old));
        self::assertTrue($this->store->retire($old, $archive, true, 30 * 86400)['retired']);
        self::assertDirectoryDoesNotExist($this->directory($old));
        $this->store->restore($old, $archive);
        self::assertDirectoryExists($this->directory($old));
        $this->store->verify($old);
        $this->store->withdraw($active);
        self::assertDirectoryDoesNotExist($this->directory($active));
        $this->expectExceptionMessage('asset_generation_withdrawn');
        $this->publish('body{color:blue}');
    }

    public function testTraversalLinksAndMislabelledBinaryAreRejected(): void
    {
        $source = $this->root . '/source';
        mkdir($source);
        file_put_contents($source . '/main.css', 'body{}');
        link($source . '/main.css', $source . '/hard.css');
        symlink($source . '/main.css', $source . '/link.css');
        file_put_contents($source . '/fake.woff2', 'not a font');
        foreach ([
            '../escape.css' => 'asset_path_invalid',
            'hard.css' => 'missing_or_invalid_artifact_entry',
            'link.css' => 'invalid_artifact_path',
            'fake.woff2' => 'asset_mime_mismatch',
        ] as $path => $reason) {
            try {
                AssetRules::inspect($source, $path);
                self::fail('Unexpected path acceptance: ' . $path);
            } catch (RuntimeException $failure) {
                self::assertStringContainsString($reason, $failure->getMessage());
            }
        }
    }

    private function publish(string $contents): string
    {
        return $this->store->publish(static function (string $stage) use ($contents): array {
            AssetPublisher::directory($stage . '/public/core');
            file_put_contents($stage . '/public/core/main.css', $contents);

            return [
                'entries' => [],
                'files' => ['core/main.css' => AssetRules::inspect($stage . '/public', 'core/main.css')],
            ];
        });
    }

    private function directory(string $generation): string
    {
        return $this->root . '/store/generations/' . $generation;
    }
}
