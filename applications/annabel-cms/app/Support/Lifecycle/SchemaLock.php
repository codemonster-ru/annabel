<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Closure;
use Codemonster\Database\Contracts\ConnectionInterface;
use RuntimeException;

final class SchemaLock
{
    /** @param Closure(Closure(?ConnectionInterface=):void):void $operation */
    public static function run(ConnectionInterface $db, Closure $operation): void
    {
        [$assertHeld, $release] = self::guard($db);
        try {
            $operation($assertHeld);
        } finally {
            $release();
        }
    }

    /**
     * @return array{Closure(?ConnectionInterface=):void,Closure():void}
     */
    public static function guard(ConnectionInterface $db): array
    {
        $pdo = $db->getPdo();
        $initial = $db->selectOne('SELECT DATABASE() AS name, @@server_uuid AS server, CONNECTION_ID() AS session');
        $database = $initial['name'] ?? null;
        $server = $initial['server'] ?? null;
        $session = $initial['session'] ?? null;
        if (!is_string($database) || $database === '' || !is_string($server) || $server === ''
            || (!is_int($session) && !is_string($session)) || !ctype_digit((string) $session) || $db->getPdo() !== $pdo
        ) {
            throw new RuntimeException('module_schema_database_required');
        }
        $name = self::name($database);
        if ((int) ($db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('module_schema_busy');
        }

        $assertHeld = static function (?ConnectionInterface $actual = null) use ($db, $pdo, $name, $database, $server, $session): void {
            $actual ??= $db;
            if ($actual->getPdo() !== $pdo) {
                throw new RuntimeException('module_schema_lock_lost');
            }
            $current = $actual->selectOne('SELECT DATABASE() AS name, @@server_uuid AS server, CONNECTION_ID() AS session,
                IS_USED_LOCK(?) = CONNECTION_ID() AS held', [$name]);
            if ($actual->getPdo() !== $pdo || ($current['name'] ?? null) !== $database
                || ($current['server'] ?? null) !== $server || !in_array($current['session'] ?? null, [(string) $session, (int) $session], true)
                || !in_array($current['held'] ?? null, [1, '1'], true)
            ) {
                throw new RuntimeException('module_schema_lock_lost');
            }
        };
        $release = static function () use ($assertHeld, $db, $name): void {
            try {
                $assertHeld();
                $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
            } catch (\Throwable) {
                // A disconnected or replaced session must not release another session's lock.
            }
        };
        try {
            $assertHeld();
        } catch (\Throwable $error) {
            $release();
            throw $error;
        }

        return [$assertHeld, $release];
    }

    public static function name(string $database): string
    {
        return 'annabel.setup.' . substr(hash('sha256', strtolower($database)), 0, 50);
    }

}
