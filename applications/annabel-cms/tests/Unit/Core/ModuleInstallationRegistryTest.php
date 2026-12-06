<?php

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Config\Config;
use Codemonster\Database\Connection;
use PDO;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ModuleInstallationRegistryTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSchemaChecksReadConfiguredMigrationHistoryWithoutWrites(): void
    {
        $connection = $this->migrationHistoryConnection();
        $connection->statement('CREATE TABLE site_migration_history (id INTEGER PRIMARY KEY, migration TEXT, batch INTEGER)');
        $connection->statement('CREATE TABLE module_migration_owners (migration TEXT PRIMARY KEY, module TEXT, digest TEXT)');
        $module = $this->demoModule();
        $migration = '2026_11_29_201001_create_s3_demo_table';
        $connection->table('site_migration_history')->insert(['migration' => $migration, 'batch' => 2]);
        $connection->table('site_migration_history')->insert(['migration' => 'bundled_history', 'batch' => 1]);
        $connection->table('site_migration_history')->insert(['migration' => 'later_in_batch', 'batch' => 2]);
        $connection->table('site_migration_history')->insert(['migration' => 'invalid_batch', 'batch' => 'unknown']);
        $connection->table('module_migration_owners')->insert([
            'migration' => $migration,
            'module' => $module->name,
            'digest' => hash_file('sha256', $module->path . '/' . $module->migrations . '/' . $migration . '.php'),
        ]);
        $connection->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        $connection->statement('PRAGMA query_only = ON');

        self::assertSame([
            ['migration' => 'bundled_history', 'batch' => 1],
            ['migration' => $migration, 'batch' => 2],
            ['migration' => 'later_in_batch', 'batch' => 2],
        ], ModuleInstallationRegistry::readMigrationHistory($connection));
        $registry = new ModuleInstallationRegistry($connection);
        self::assertSame([], $registry->schemaIssues([$module->name => $module]));

        $connection->statement('PRAGMA query_only = OFF');
        $connection->table('site_migration_history')->insert(['migration' => $migration, 'batch' => 3]);
        $connection->statement('PRAGMA query_only = ON');
        self::assertSame([$module->name => 'installed_schema_mismatch'], $registry->schemaIssues([$module->name => $module]));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMissingMigrationHistoryIsUnavailableAndStaysAbsent(): void
    {
        $connection = $this->migrationHistoryConnection();
        $connection->statement('CREATE TABLE module_migration_owners (migration TEXT PRIMARY KEY, module TEXT, digest TEXT)');
        $registry = new ModuleInstallationRegistry($connection);
        $module = $this->demoModule();

        self::assertSame([], $registry->schemaIssues([]));
        try {
            $registry->schemaIssues([$module->name => $module]);
            self::fail('Missing migration history must stop the schema check.');
        } catch (ModuleBootFailure $failure) {
            self::assertSame('module_schema_history_unavailable', $failure->getMessage());
        }
        self::assertFalse($connection->table('sqlite_master')->where('name', 'site_migration_history')->exists());
    }

    public function testItPersistsInstallationVersionAndUpdatesIt(): void
    {
        $connection = new Connection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $connection->statement(<<<SQL
            CREATE TABLE module_installations (
                name TEXT PRIMARY KEY,
                installed_version TEXT NULL,
                artifact_digest TEXT NULL,
                pending_digest TEXT NULL,
                pending_operation TEXT NULL,
                previous_enabled INTEGER NULL,
                installed_at TEXT NOT NULL,
                updated_at TEXT NULL,
                is_enabled INTEGER NOT NULL
            )
            SQL);
        $registry = new ModuleInstallationRegistry($connection);

        $first = str_repeat('a', 64);
        $second = str_repeat('b', 64);
        $registry->beginTransition('Demo', $first, 'install');
        try {
            $registry->snapshot();
            self::fail('A pending schema transition must block runtime.');
        } catch (ModuleBootFailure $failure) {
            self::assertSame('module_schema_recovery_required', $failure->getMessage());
        }
        $registry->finishTransition('Demo', '1.0.0', $first);

        $record = $registry->records()['Demo'] ?? null;
        self::assertNotNull($record);
        self::assertSame('1.0.0', $record['installed_version']);
        self::assertFalse($record['is_enabled']);
        self::assertNotNull($record['installed_at']);
        self::assertNotNull($record['updated_at']);

        self::assertSame($first, $record['artifact_digest']);
        $registry->enable('Demo');
        $registry->beginTransition('Demo', $second, 'update');
        self::assertSame(1, $registry->snapshot(allowPending: true)['Demo']['previous_enabled']);
        $registry->finishTransition('Demo', '1.1.0', $second);

        self::assertSame('1.1.0', $registry->snapshot()['Demo']['installed_version']);
        self::assertFalse($registry->snapshot()['Demo']['is_enabled']);

        $connection->table('module_installations')->where('name', 'Demo')->update(['is_enabled' => 2]);
        $this->expectExceptionMessage('module_registry_corrupt');
        $registry->snapshot();
    }

    private function migrationHistoryConnection(): Connection
    {
        $framework = dirname((string) (new ReflectionClass(Application::class))->getFileName());
        require_once $framework . '/helpers/app.php';
        $app = new Application(autoBootstrap: false);
        $configuration = new Config();
        $configuration->set('database.migrations.table', 'site_migration_history');
        $app->getContainer()->instance('config', $configuration);

        return new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
    }

    private function demoModule(): ModuleDefinition
    {
        return new ModuleDefinition(
            'example/demo',
            '1.0.0',
            dirname(__DIR__, 2) . '/fixtures/modules/demo',
            migrations: 'database/migrations',
        );
    }
}
