<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Assets\AssetRules;
use PDO;

final class RecoveryDatabaseState
{
    /**
     * Compare full logical MySQL state while the operator holds the writer
     * fence. Keep only a digest outside the encrypted backup.
     */
    public static function fingerprint(PDO $pdo, ?string $participationOperation = null): string
    {
        if ($participationOperation !== null && !DeploymentTransition::validOperationId($participationOperation)) {
            throw new ModuleBootFailure('extension_restore_operation_invalid');
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new ModuleBootFailure('extension_restore_database_unsupported');
        }
        $extraSchema = $pdo->query('SELECT
            (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()) +
            (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()) +
            (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE())');
        if ($extraSchema === false) {
            throw new ModuleBootFailure('extension_restore_database_unsupported');
        }
        try {
            $objects = $extraSchema->fetchColumn();
        } finally {
            $extraSchema->closeCursor();
        }
        if ($objects === false || (int) $objects !== 0) {
            throw new ModuleBootFailure('extension_restore_database_unsupported');
        }
        $inventory = $pdo->query('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() ORDER BY BINARY TABLE_NAME');
        if ($inventory === false) {
            throw new ModuleBootFailure('extension_restore_database_unavailable');
        }
        try {
            $tables = $inventory->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $inventory->closeCursor();
        }
        $keys = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY'
            ORDER BY SEQ_IN_INDEX");
        if ($tables === [] || $keys === false) {
            throw new ModuleBootFailure('extension_restore_database_unavailable');
        }
        $hash = hash_init('sha256');
        foreach ($tables as $table) {
            if ($table['TABLE_TYPE'] !== 'BASE TABLE' || !$keys->execute([$table['TABLE_NAME']])) {
                throw new ModuleBootFailure('extension_restore_table_unsupported');
            }
            try {
                $columns = $keys->fetchAll(PDO::FETCH_COLUMN);
            } finally {
                $keys->closeCursor();
            }
            if ($columns === []) {
                throw new ModuleBootFailure('extension_restore_primary_key_required');
            }
            $name = self::identifier($table['TABLE_NAME']);
            $schema = $pdo->query("SHOW CREATE TABLE $name");
            if ($schema === false) {
                throw new ModuleBootFailure('extension_restore_database_unavailable');
            }
            try {
                $shape = $schema->fetch(PDO::FETCH_NUM);
            } finally {
                $schema->closeCursor();
            }
            if ($shape === false) {
                throw new ModuleBootFailure('extension_restore_database_unavailable');
            }
            $order = implode(', ', array_map(self::identifier(...), $columns));
            $ownJournal = $participationOperation !== null && $table['TABLE_NAME'] === 'extension_operations';
            // Only our journal row and its sequence allocation may change while this fence is closed.
            if ($ownJournal) {
                $shape[1] = preg_replace('/(\n\) ENGINE=[A-Za-z0-9_]+) AUTO_INCREMENT=[0-9]+(?= |\z)/D', '$1', $shape[1]);
            }
            hash_update($hash, AssetRules::encode($shape) . "\n");
            self::hashRows($pdo, $hash, $name, $order, $ownJournal ? $participationOperation : null);
        }

        return hash_final($hash);
    }

    private static function hashRows(PDO $pdo, \HashContext $hash, string $table, string $order, ?string $excludeOperation): void
    {
        $nativeAttribute = 'Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY';
        $attribute = defined($nativeAttribute) ? (int) constant($nativeAttribute) : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        $buffered = $pdo->getAttribute($attribute);
        if (!is_bool($buffered) || ($buffered && !$pdo->setAttribute($attribute, false))) {
            throw new ModuleBootFailure('extension_restore_database_unavailable');
        }

        $rows = false;
        try {
            $rows = $excludeOperation === null ? $pdo->query("SELECT * FROM $table ORDER BY $order")
                : $pdo->prepare("SELECT * FROM $table WHERE operation_id <> ? ORDER BY $order");
            if ($rows === false || ($excludeOperation !== null && !$rows->execute([$excludeOperation]))) {
                throw new ModuleBootFailure('extension_restore_database_unavailable');
            }
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                // Length-prefixed fields cover binary data, null and empty
                // strings without putting private values in receipts.
                foreach ($row as $value) {
                    if ($value === null) {
                        hash_update($hash, "n\n");
                    } else {
                        $bytes = (string) $value;
                        hash_update($hash, strlen($bytes) . ':');
                        hash_update($hash, $bytes);
                    }
                }
                hash_update($hash, "\n");
            }
            if ($rows->errorCode() !== '00000') {
                throw new ModuleBootFailure('extension_restore_database_unavailable');
            }
        } finally {
            try {
                if ($rows !== false && !$rows->closeCursor()) {
                    throw new ModuleBootFailure('extension_restore_database_unavailable');
                }
            } finally {
                if ($buffered && !$pdo->setAttribute($attribute, true)) {
                    throw new ModuleBootFailure('extension_restore_database_unavailable');
                }
            }
        }
    }

    private static function identifier(string $value): string
    {
        $quote = chr(96);

        return $quote . str_replace($quote, $quote . $quote, $value) . $quote;
    }
}
