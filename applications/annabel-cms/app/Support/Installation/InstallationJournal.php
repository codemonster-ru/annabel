<?php

namespace Codemonster\Cms\Support\Installation;

use Codemonster\Database\Contracts\ConnectionInterface;

final class InstallationJournal
{
    public const TABLE = 'annabel_installation';

    /** @return array<string, mixed>|null */
    public static function read(ConnectionInterface $db): ?array
    {
        return $db->table(self::TABLE)->where('slot', 1)->first();
    }

    public static function create(ConnectionInterface $db): void
    {
        $db->statement('CREATE TABLE annabel_installation (
            slot TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            installation_id CHAR(32) NOT NULL,
            plan CHAR(64) NOT NULL,
            phase VARCHAR(20) NOT NULL,
            pending_migration VARCHAR(255) NULL,
            administrator_id BIGINT UNSIGNED NULL,
            CHECK (slot = 1)
        ) ENGINE=InnoDB');
    }

    /** @param array<string, mixed> $state */
    public static function matchesRuntime(array $state, ?ConnectionInterface $db = null): bool
    {
        try {
            $target = config('database.connections.mysql');
            if (!is_array($target) || config('database.default') !== 'mysql' || config('database.installation_id') !== $state['id']
                || array_intersect_key($target, $state['target']) !== $state['target']
            ) {
                return false;
            }
            $db ??= db();
            $record = self::read($db);
            $server = $db->selectOne('SELECT @@server_uuid AS id');

            return $record !== null && $record['installation_id'] === $state['id']
                && $record['phase'] === 'complete' && $record['plan'] === $state['plan']
                && ($server['id'] ?? null) === $state['server'];
        } catch (\Throwable) {
            return false;
        }
    }
}
