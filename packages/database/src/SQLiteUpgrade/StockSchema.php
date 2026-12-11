<?php

declare(strict_types=1);

namespace Codemonster\Database\SQLiteUpgrade;

/** @internal Published SQLite schemas for the stock Framework and Skeleton migrations. */
final class StockSchema
{
    public const TOKEN_MIGRATION = '2026_12_11_000001_add_reservation_token_to_jobs_table';

    public const MIGRATIONS = [
        '2025_01_01_000001_create_throttle_requests_table' => 'throttle_requests',
        '2025_12_10_213456_create_users_table' => 'users',
        '2026_06_09_000001_create_jobs_table' => 'jobs',
        '2026_06_09_000002_create_failed_jobs_table' => 'failed_jobs',
    ];

    public const ID = 'INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT';
    public const LEGACY_ID_TABLES = ['jobs', 'failed_jobs', 'users'];

    private const COLUMNS = [
        'migrations' => ['id' => self::ID, 'migration' => 'TEXT NOT NULL', 'batch' => 'INTEGER NOT NULL'],
        'jobs' => [
            'id' => self::ID,
            'queue' => 'TEXT',
            'payload' => 'TEXT',
            'attempts' => 'INTEGER',
            'max_attempts' => 'INTEGER',
            'reserved_at' => 'INTEGER',
            'available_at' => 'INTEGER',
            'created_at' => 'INTEGER',
        ],
        'failed_jobs' => [
            'id' => self::ID,
            'connection' => 'TEXT',
            'queue' => 'TEXT',
            'payload' => 'TEXT',
            'exception' => 'TEXT',
            'failed_at' => 'INTEGER',
        ],
        'users' => [
            'id' => self::ID,
            'name' => 'TEXT',
            'email' => 'TEXT UNIQUE',
            'email_verified_at' => 'TEXT',
            'password' => 'TEXT',
            'remember_token' => 'TEXT',
            'created_at' => 'TEXT',
            'updated_at' => 'TEXT',
        ],
        'throttle_requests' => [
            'key' => 'TEXT NOT NULL PRIMARY KEY',
            'attempts' => 'INTEGER DEFAULT 0',
            'expires_at' => 'INTEGER DEFAULT 0',
        ],
    ];

    public const INDEXES = [
        'jobs' => ['queue', 'available_at'],
        'failed_jobs' => ['queue', 'failed_at'],
    ];

    /** @return array<string, string> */
    public static function columns(string $table, bool $token = false): array
    {
        $columns = self::COLUMNS[$table];
        if ($table === 'jobs' && $token) {
            $columns['reservation_token'] = 'TEXT';
        }

        return $columns;
    }

    public static function createSql(string $table, bool $token = false): string
    {
        $columns = [];
        foreach (self::columns($table, $token) as $column => $definition) {
            $columns[] = self::quote($column) . ' ' . $definition;
        }

        return 'CREATE TABLE ' . self::quote($table) . ' (' . implode(', ', $columns) . ')';
    }

    public static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public static function normalizeSql(string $sql): string
    {
        // The stock DDL contains only simple identifiers and numeric defaults.
        $unquoted = preg_replace('/"([a-z_][a-z_0-9]*)"|`([a-z_][a-z_0-9]*)`|\[([a-z_][a-z_0-9]*)\]/i', '$1$2$3', $sql) ?? '';

        $words = preg_replace('/\s+/', ' ', trim($unquoted)) ?? '';

        return strtolower(preg_replace('/ *([(),]) */', '$1', $words) ?? '');
    }
}
