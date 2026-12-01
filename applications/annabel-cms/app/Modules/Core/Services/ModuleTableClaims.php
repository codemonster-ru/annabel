<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core\Services;

use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Database\Contracts\ConnectionInterface;
use RuntimeException;

/** @internal Table declarations are checked before DDL; PHP is deployment-trusted. */
final readonly class ModuleTableClaims
{
    public function __construct(private ConnectionInterface $connection)
    {
    }

    /** @return array<string, string> */
    public function owners(): array
    {
        $owners = [];
        foreach ($this->connection->table('module_table_owners')->select(['name', 'module'])->get() as $row) {
            if (!is_string($row['name'] ?? null) || !is_string($row['module'] ?? null)) {
                throw new RuntimeException('module_table_ownership_unavailable');
            }
            $owners[$row['name']] = $row['module'];
        }

        return $owners;
    }

    /** @return list<string> */
    public function preflight(ModuleDefinition $module): array
    {
        $owners = $this->owners();
        $prefix = 'm_' . ModuleDefinition::tableStem($module->name) . '_';
        foreach ($owners as $table => $owner) {
            if ($owner === $module->name && !in_array($table, $module->tables, true)) {
                throw new RuntimeException('module_table_history_missing');
            }
            if ($owner !== $module->name && $module->tables !== []) {
                $otherPrefix = 'm_' . ModuleDefinition::tableStem($owner) . '_';
                if (str_starts_with($prefix, $otherPrefix) || str_starts_with($otherPrefix, $prefix)) {
                    throw new RuntimeException('module_table_prefix_collision');
                }
            }
        }
        if ($module->tables === []) {
            return [];
        }
        $physical = $this->physicalTables();
        $claims = [];
        foreach ($module->tables as $table) {
            $owner = $owners[$table] ?? null;
            if ($owner === $module->name && ($physical[$table] ?? null) === [$table, 'BASE TABLE']) {
                continue;
            }
            if ($owner !== null || isset($physical[$table])) {
                throw new RuntimeException('module_table_ownership_conflict');
            }
            $claims[] = $table;
        }

        return $claims;
    }

    /** @param list<string> $claims */
    public function record(ModuleDefinition $module, array $claims): void
    {
        foreach ($claims as $table) {
            $this->connection->table('module_table_owners')->insert(['name' => $table, 'module' => $module->name]);
        }
    }

    public function assertPhysical(ModuleDefinition $module): void
    {
        if ($module->tables === []) {
            return;
        }
        $physical = $this->physicalTables();
        foreach ($module->tables as $table) {
            if (($physical[$table] ?? null) !== [$table, 'BASE TABLE']) {
                throw new RuntimeException('module_owned_table_missing');
            }
        }
    }

    /** @return array<string, array{string, string}> */
    private function physicalTables(): array
    {
        $tables = [];
        foreach ($this->connection->select(
            'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()',
        ) as $row) {
            $name = $row['table_name'] ?? null;
            $type = $row['table_type'] ?? null;
            if (!is_string($name) || !is_string($type) || isset($tables[strtolower($name)])) {
                throw new RuntimeException('module_table_ownership_unavailable');
            }
            $tables[strtolower($name)] = [$name, $type];
        }

        return $tables;
    }
}
