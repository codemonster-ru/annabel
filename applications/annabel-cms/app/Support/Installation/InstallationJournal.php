<?php

namespace Codemonster\Cms\Support\Installation;

use Closure;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\DatabaseManager;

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
            return self::matches(
                $state,
                config('database.connections.mysql'),
                config('database.default'),
                config('database.installation_id'),
                static fn (): ConnectionInterface => $db ?? db(),
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Verify the same S2 receipt for an operator CLI that has no application container.
     *
     * @param array<string,mixed> $state
     * @param array<string,mixed> $configuration
     */
    public static function matchesDeployment(array $state, #[\SensitiveParameter] array $configuration): bool
    {
        try {
            return self::matches(
                $state,
                $configuration['connections']['mysql'] ?? null,
                $configuration['default'] ?? null,
                $configuration['installation_id'] ?? null,
                static fn (): ConnectionInterface => (new DatabaseManager($configuration))->connection(),
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $state
     *  @param Closure(): ConnectionInterface $connection
     */
    private static function matches(
        array $state,
        #[\SensitiveParameter] mixed $target,
        mixed $driver,
        mixed $installation,
        Closure $connection,
    ): bool {
        if (!is_array($target) || $driver !== 'mysql' || $installation !== $state['id']
            || array_intersect_key($target, $state['target']) !== $state['target']
        ) {
            return false;
        }
        $db = $connection();
        $record = self::read($db);
        $server = $db->selectOne('SELECT @@server_uuid AS id');

        return $record !== null && $record['installation_id'] === $state['id']
            && $record['phase'] === 'complete' && $record['plan'] === $state['plan']
            && ($server['id'] ?? null) === $state['server'];
    }
}
