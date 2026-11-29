<?php

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Database\Connection;
use PHPUnit\Framework\TestCase;

class ModuleInstallationRegistryTest extends TestCase
{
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
}
