<?php

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ModuleManifestTest extends TestCase
{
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
}
