<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Database\Contracts\ConnectionInterface;

class DatabaseProbe
{
    /** @param array<string, mixed> $target */
    public function identify(ConnectionInterface $db, array $target): string
    {
        $identity = $db->selectOne('SELECT DATABASE() AS schema_name, @@server_uuid AS server_id, VERSION() AS version, @@default_storage_engine AS engine');
        if ($identity === null || $identity['schema_name'] !== $target['database']
            || !is_string($identity['server_id']) || $identity['server_id'] === ''
            || !is_string($identity['version']) || !str_starts_with($identity['version'], '8.4.')
            || strcasecmp((string) $identity['engine'], 'InnoDB') !== 0
        ) {
            throw new SetupFailure('database_profile_unsupported', 422);
        }
        if (!in_array($target['host'], ['localhost', '127.0.0.1'], true)) {
            $tls = $db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            if (empty($tls['Value'])) {
                throw new SetupFailure('database_transport_unapproved', 422);
            }
        }

        return $identity['server_id'];
    }

    /** @return list<array<string, mixed>> */
    public function objects(ConnectionInterface $db): array
    {
        return $db->select(
            'SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             UNION ALL SELECT ROUTINE_NAME, NULL FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()
             UNION ALL SELECT EVENT_NAME, NULL FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()
             UNION ALL SELECT TRIGGER_NAME, NULL FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()',
        );
    }

    public function assertEmpty(ConnectionInterface $db): void
    {
        if ($this->objects($db) !== []) {
            throw new SetupFailure('database_not_empty');
        }
    }
}
