<?php

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ModuleManifestTest extends TestCase
{
    public function testSchemaTwoKeepsPlatformAndApiCompatibilityIndependent(): void
    {
        $this->withV2Artifact(function (string $root, array $metadata): void {
            $metadata['requires'] = ['sample/second' => '*', 'Core' => '>=1.0.0 <2.0.0', 'sample/first' => '*'];
            file_put_contents($root . '/module.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            $actual = ModuleManifest::digest($root);
            self::assertSame(ArtifactIntegrity::digest($root), $actual);
            $module = ModuleManifest::read($root, digest: $actual, verifyDigest: true);
            self::assertSame(2, $module->schemaVersion);
            self::assertSame(1, $module->moduleApi);
            self::assertSame(['Core', 'sample/first', 'sample/second'], $module->dependencies);
            self::assertNull(ModuleManifest::compatibilityIssue($module, '1.1.0', 'v1.17.1', '8.5.13'));
            self::assertSame('incompatible_module_api', ModuleManifest::compatibilityIssue($module, '1.1.0', 'v1.17.1', '8.5.13', 2));
            self::assertSame('incompatible_cms', ModuleManifest::compatibilityIssue($module, '2.0.0', 'v1.17.1', '8.5.13'));
            self::assertSame('incompatible_framework', ModuleManifest::compatibilityIssue($module, '1.1.0', 'v1.18.0', '8.5.13'));
            self::assertSame('incompatible_php', ModuleManifest::compatibilityIssue($module, '1.1.0', 'v1.17.1', '8.6.0'));
            $this->assertRejected(fn () => ModuleManifest::read($root, digest: str_repeat('0', 64), verifyDigest: true), 'artifact_digest_mismatch');
        });
    }

    public function testSchemaTwoRejectsAmbiguousShapesAndImpossibleRanges(): void
    {
        $this->withV2Artifact(function (string $root, array $metadata): void {
            foreach ([
                ['requires' => []],
                ['requires' => (object) [1 => '*']],
                ['provider' => null],
                ['optional' => new \stdClass()],
                ['id' => 'annabel/minimal'],
                ['namespace' => 'AnnabelExtension\\Other\\Minimal'],
                ['requires' => ['example/minimal' => '*']],
                ['requires' => ['Core' => '>1.0.0 <1.0.1']],
            ] as $invalid) {
                file_put_contents($root . '/module.json', json_encode(array_replace($metadata, $invalid), JSON_THROW_ON_ERROR));
                try {
                    ModuleManifest::read($root);
                    self::fail('Expected schema two to reject ' . json_encode($invalid, JSON_THROW_ON_ERROR));
                } catch (RuntimeException $error) {
                    self::assertStringStartsWith('invalid_module_', $error->getMessage());
                }
            }
            file_put_contents($root . '/module.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            $this->assertRejected(fn () => ModuleManifest::read($root, system: true), 'invalid_module_metadata');
            $file = fopen($root . '/overflow', 'xb');
            self::assertIsResource($file);
            try {
                self::assertTrue(ftruncate($file, 16 * 1024 * 1024));
            } finally {
                fclose($file);
            }
            $this->assertRejected(fn () => ModuleManifest::digest($root), 'artifact_size_limit');
            unlink($root . '/overflow');
        });
    }

    public function testSchemaTwoDigestMatchesStreamingAcrossTheReadBoundary(): void
    {
        $this->withV2Artifact(function (string $root, array $metadata): void {
            $atLimit = str_repeat("\x00\xff", 32_768);
            file_put_contents($root . '/module.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            file_put_contents($root . '/empty.bin', '');
            file_put_contents($root . '/at-limit.bin', $atLimit);
            file_put_contents($root . '/over-limit.bin', $atLimit . "\x00");

            $digest = ArtifactIntegrity::digest($root);
            self::assertSame($digest, ModuleManifest::digest($root));
            self::assertSame($digest, ModuleManifest::read($root, digest: $digest, verifyDigest: true)->digest);

            file_put_contents($root . '/at-limit.bin', "\x01" . substr($atLimit, 1));
            $this->assertRejected(fn () => ModuleManifest::read($root, digest: $digest, verifyDigest: true), 'artifact_digest_mismatch');
        });
    }

    public function testSchemaTwoRejectsAnUnreadableEmptyFile(): void
    {
        if (!function_exists('openssl_digest')) {
            self::markTestSkipped('The optional OpenSSL digest is unavailable.');
        }

        $this->withV2Artifact(function (string $root, array $metadata): void {
            file_put_contents($root . '/module.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            $file = $root . '/empty.bin';
            file_put_contents($file, '');
            self::assertTrue(chmod($file, 0000));
            clearstatcache(true, $file);

            try {
                if (is_readable($file)) {
                    self::markTestSkipped('The worker can read files regardless of these permissions.');
                }
                $this->assertRejected(fn () => ModuleManifest::digest($root), 'unreadable_artifact_entry');
            } finally {
                chmod($file, 0600);
            }
        });
    }

    public function testReadsFixtureWithoutLoadingProviderClass(): void
    {
        $module = ModuleManifest::read(dirname(__DIR__, 2) . '/fixtures/modules/demo');
        self::assertSame('example/demo', $module->name);
        self::assertFalse(class_exists($module->provider, false));
        self::assertFalse($module->system);
    }

    public function testRejectsDuplicateFieldsAndFilesystemAliases(): void
    {
        $root = sys_get_temp_dir() . '/annabel-manifest-' . bin2hex(random_bytes(5));
        mkdir($root, 0700);
        $root = realpath($root);
        $file = $root . '/module.json';
        try {
            file_put_contents($file, '{"a": {"v": 1, "v": 2}}');
            $this->assertRejected(fn () => ModuleManifest::json($file), 'duplicate_metadata_key');

            file_put_contents($file, '{"schema_version":1,"type":"cms-module","id":"Core","version":"1.0.0","requires":{},"system":true}');
            $this->assertRejected(fn () => ModuleManifest::read($root), 'invalid_module_metadata');
            $firstDigest = ArtifactIntegrity::digest($root);
            self::assertSame($firstDigest, ArtifactIntegrity::digest($root));
            $this->assertRejected(fn () => ArtifactIntegrity::path($root, '../module.json'), 'invalid_artifact_path');
            self::assertTrue(symlink($file, $root . '/linked'));
            $this->assertRejected(fn () => ArtifactIntegrity::digest($root), 'invalid_artifact_tree');
            unlink($root . '/linked');
            self::assertTrue(link($file, $root . '/linked'));
            $this->assertRejected(fn () => ArtifactIntegrity::digest($root), 'missing_or_invalid_artifact_entry');
            unlink($root . '/linked');
            file_put_contents($root . '/added', 'plain resource');
            self::assertNotSame($firstDigest, ArtifactIntegrity::digest($root));
        } finally {
            foreach (glob($root . '/*') ?: [] as $entry) {
                unlink($entry);
            }
            rmdir($root);
        }
    }

    private function assertRejected(\Closure $run, string $message): void
    {
        try {
            $run();
            self::fail('Expected the input to be rejected.');
        } catch (RuntimeException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
    }

    private function withV2Artifact(\Closure $run): void
    {
        $root = sys_get_temp_dir() . '/annabel-v2-' . bin2hex(random_bytes(5));
        mkdir($root . '/src', 0700, true);
        $root = realpath($root);
        try {
            $run($root, [
                'schema_version' => 2,
                'type' => 'cms-module',
                'id' => 'example/minimal',
                'version' => '1.0.0',
                'module_api' => 1,
                'compatibility' => ['cms' => '>=1.1.0 <2.0.0', 'framework' => '>=1.17.1 <1.18.0', 'php' => '>=8.2.0 <8.6.0'],
                'requires' => new \stdClass(),
                'namespace' => 'AnnabelExtension\\Example\\Minimal',
                'source' => 'src',
            ]);
        } finally {
            rmdir($root . '/src');
            foreach (glob($root . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
