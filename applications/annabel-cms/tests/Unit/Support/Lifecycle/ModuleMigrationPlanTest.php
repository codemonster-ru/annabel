<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\Services\ModuleMigrationPlan;
use PHPUnit\Framework\TestCase;

final class ModuleMigrationPlanTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cms-migration-plan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/migrations', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/migrations/*.php') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root . '/migrations');
        rmdir($this->root);
    }

    public function testReadOnlyPlanPreservesExactBasenameAndNeverLoadsPhp(): void
    {
        $basename = '2026_12_01_000001_example_minimal_change';
        $file = $this->root . '/migrations/' . $basename . '.php';
        file_put_contents($file, '<?php throw new RuntimeException("candidate must not be executed");');
        $plan = ModuleMigrationPlan::read($this->module(), [], [], []);
        self::assertSame([$basename], array_keys($plan->files));
        self::assertSame(hash_file('sha256', $file), $plan->claims[$basename]);
    }

    public function testHistoryCaseCollisionCannotBeCollapsed(): void
    {
        $this->expectExceptionMessage('module_migration_identity_conflict');
        ModuleMigrationPlan::read($this->module(), [], [
            ['migration' => 'historicalName', 'batch' => 1],
            ['migration' => 'historicalname', 'batch' => 2],
        ], []);
    }

    public function testPreviouslyClaimedMigrationCannotDisappear(): void
    {
        $this->expectExceptionMessage('module_migration_history_missing');
        ModuleMigrationPlan::read($this->module(), [], [], [
            ['migration' => 'historical', 'module' => 'example/minimal', 'digest' => str_repeat('a', 64)],
        ]);
    }

    private function module(): ModuleDefinition
    {
        return new ModuleDefinition('example/minimal', '1.0.0', $this->root, migrations: 'migrations', schemaVersion: 2);
    }
}
