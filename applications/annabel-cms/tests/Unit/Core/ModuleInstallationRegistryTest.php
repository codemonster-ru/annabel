<?php

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ReleaseCatalog;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Modules\Core\Services\ModuleSchemaTransition;
use Codemonster\Config\Config;
use Codemonster\Database\Connection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

class ModuleInstallationRegistryTest extends TestCase
{
    private const DEMO_MIGRATION = '2026_11_29_201001_create_s3_demo_table';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSchemaChecksReadConfiguredMigrationHistoryWithoutWrites(): void
    {
        $module = $this->demoModule();
        $connection = $this->installedMigrationHistoryConnection($module);
        $connection->table('site_migration_history')->insert(['migration' => 'bundled_history', 'batch' => -1]);
        $connection->table('site_migration_history')->insert(['migration' => 'later_in_batch', 'batch' => 2]);
        $connection->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        $connection->statement('PRAGMA query_only = ON');

        self::assertSame([
            ['migration' => 'bundled_history', 'batch' => -1],
            ['migration' => self::DEMO_MIGRATION, 'batch' => 2],
            ['migration' => 'later_in_batch', 'batch' => 2],
        ], ModuleInstallationRegistry::readMigrationHistory($connection));
        $registry = new ModuleInstallationRegistry($connection);
        self::assertSame([], $registry->schemaIssues([$module->name => $module]));

        $transition = $this->schemaTransition($registry, $connection);
        self::assertSame([self::DEMO_MIGRATION], array_keys($transition->preview($module)['migrations']));
    }

    #[DataProvider('duplicateMigrationNames')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRuntimeRejectsAmbiguousMigrationHistory(string $duplicate): void
    {
        $module = $this->demoModule();
        $connection = $this->installedMigrationHistoryConnection($module);
        $connection->table('site_migration_history')->insert(['migration' => $duplicate, 'batch' => 3]);
        $connection->statement('PRAGMA query_only = ON');
        $registry = new ModuleInstallationRegistry($connection);

        self::assertSame([$module->name => 'installed_schema_mismatch'], $registry->schemaIssues([$module->name => $module]));
    }

    /** @return array<string, array{string}> */
    public static function duplicateMigrationNames(): array
    {
        return [
            'same name' => [self::DEMO_MIGRATION],
            'same folded name' => [strtoupper(self::DEMO_MIGRATION)],
        ];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMalformedMigrationHistoryBlocksRuntimeAndPreview(): void
    {
        $module = $this->demoModule();
        $connection = $this->installedMigrationHistoryConnection($module);
        $connection->table('site_migration_history')->insert(['migration' => self::DEMO_MIGRATION, 'batch' => 'unknown']);
        $connection->statement('PRAGMA query_only = ON');
        $registry = new ModuleInstallationRegistry($connection);

        try {
            $registry->schemaIssues([$module->name => $module]);
            self::fail('Malformed migration history must stop the schema check.');
        } catch (ModuleBootFailure $failure) {
            self::assertSame('module_schema_history_unavailable', $failure->getMessage());
        }

        $transition = $this->schemaTransition($registry, $connection);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('module_migration_identity_conflict');
        $transition->preview($module);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMissingMigrationHistoryIsUnavailableAndStaysAbsent(): void
    {
        $connection = $this->migrationHistoryConnection();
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
        require_once $framework . '/helpers/basePath.php';
        $app = new Application(dirname(__DIR__, 3), autoBootstrap: false);
        $configuration = new Config();
        $configuration->set('database.migrations.table', 'site_migration_history');
        $app->getContainer()->instance('config', $configuration);

        $connection = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection->statement('CREATE TABLE module_migration_owners (migration TEXT PRIMARY KEY, module TEXT, digest TEXT)');

        return $connection;
    }

    private function schemaTransition(ModuleInstallationRegistry $registry, Connection $connection): ModuleSchemaTransition
    {
        $app = Application::getInstance();
        $modules = new ModuleManager($app);
        (new ReflectionProperty(ModuleManager::class, 'system'))->setValue($modules, ReleaseCatalog::definitions($app->getBasePath()));

        return new ModuleSchemaTransition($modules, $registry, $connection);
    }

    private function installedMigrationHistoryConnection(ModuleDefinition $module): Connection
    {
        $connection = $this->migrationHistoryConnection();
        $connection->statement('CREATE TABLE site_migration_history (id INTEGER PRIMARY KEY, migration TEXT, batch INTEGER)');
        $connection->statement('CREATE TABLE module_table_owners (name TEXT PRIMARY KEY, module TEXT)');
        $connection->table('site_migration_history')->insert(['migration' => self::DEMO_MIGRATION, 'batch' => 2]);
        $connection->table('module_migration_owners')->insert([
            'migration' => self::DEMO_MIGRATION,
            'module' => $module->name,
            'digest' => hash_file('sha256', $module->path . '/' . $module->migrations . '/' . self::DEMO_MIGRATION . '.php'),
        ]);

        return $connection;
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
