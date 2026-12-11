<?php

declare(strict_types=1);

namespace Codemonster\Database\SQLiteUpgrade;

use DomainException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * @internal Operator-only workflow for offline stock Annabel SQLite snapshots.
 * @phpstan-type Inspection array{status: string, tables: list<string>, token: bool, missing: array<string, list<string>>, rebuild: array<string, string>, indexes: array<string, array<string, string>>, sequences: array<string, int>}
 */
final class Upgrade
{
    /** @param list<string> $arguments */
    public function handle(array $arguments): int
    {
        try {
            [$action, $source] = $arguments + [null, null];
            if ($source === null || !in_array($action, ['preflight', 'add-index', 'rebuild'], true)
                || count($arguments) !== ($action === 'rebuild' ? 3 : 2)) {
                throw new DomainException('Usage: database-sqlite-upgrade preflight|add-index <offline.sqlite> or rebuild <offline.sqlite> <new.sqlite>');
            }

            $source = $this->path($source);
            $this->checkSidecars($source);
            if (is_link($source)) {
                throw new DomainException('SOURCE_NOT_REGULAR: symbolic links are outside the offline workflow.');
            }
            if ($action === 'preflight' && !file_exists($source)) {
                $this->connect(null, true);
                $this->report('READY', ['state' => 'fresh', 'source_sha256' => null]);

                return 0;
            }
            if (!is_file($source)) {
                throw new DomainException('SOURCE_NOT_REGULAR: supply a regular offline SQLite file.');
            }

            $digest = $this->digest($source);
            if ($action === 'add-index') {
                $result = $this->addIndexes($source, $digest);
            } elseif ($action === 'rebuild' && isset($arguments[2])) {
                $result = $this->rebuild($source, $this->path($arguments[2]), $digest);
            } else {
                $pdo = $this->connect($source, true);
                $pdo->exec('PRAGMA query_only = ON');
                if ($this->query($pdo, 'PRAGMA query_only')->fetchColumn() !== 1) {
                    throw new DomainException('UNSUPPORTED_SQLITE: query_only could not be enabled.');
                }
                $inspection = $this->inspect($pdo, 'main');
                $this->assertDigest($source, $digest);
                $result = [
                    'status' => $inspection['status'],
                    'state' => $inspection['tables'] === [] ? 'fresh' : 'existing',
                    'source_sha256' => $digest,
                    'missing_indexes' => $inspection['missing'],
                    'key_defects' => $inspection['rebuild'],
                ];
            }

            $status = $result['status'];
            $this->report($status, $result);

            return match ($status) {
                'READY' => 0,
                'ADD_INDEX' => 2,
                'REBUILD_REQUIRED' => 3,
                default => 1,
            };
        } catch (DomainException $error) {
            $this->report('BLOCKED', ['reason' => $error->getMessage()]);
        } catch (PDOException $error) {
            $message = strtolower($error->getMessage());
            $this->report('BLOCKED', ['reason' => match (true) {
                str_contains($message, 'foreign key mismatch') => 'FOREIGN_KEY_MISMATCH: SQLite rejected the declared parent key.',
                str_contains($message, 'file is not a database'), str_contains($message, 'disk image is malformed') => 'CORRUPT_DATABASE: SQLite cannot read the database.',
                str_contains($message, 'database is locked') => 'DATABASE_LOCKED: stop all database users and prepare an offline snapshot.',
                default => 'SQLITE_ERROR: SQLite could not complete the guarded operation.',
            }]);
        }

        return 1;
    }

    /** @param array<string, mixed> $details */
    private function report(string $status, array $details): void
    {
        echo json_encode([
            'status' => $status,
            'profile' => 'annabel-stock-sqlite',
            'report_id' => bin2hex(random_bytes(8)),
            ...$details,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), PHP_EOL;
    }

    private function path(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || str_ends_with($path, DIRECTORY_SEPARATOR)) {
            throw new DomainException('INVALID_PATH: supply a local SQLite filename.');
        }
        $directory = realpath(dirname($path));
        $name = basename($path);
        if ($directory === false || !is_dir($directory) || in_array($name, ['.', '..'], true)) {
            throw new DomainException('INVALID_PATH: supply a local SQLite filename in an existing directory.');
        }

        return rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }

    private function checkSidecars(string $path): void
    {
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($path . $suffix) || is_link($path . $suffix)) {
                throw new DomainException('SQLITE_SIDECAR_PRESENT: obtain a verified offline snapshot with all committed writes before proceeding.');
            }
        }
    }

    private function digest(string $path): string
    {
        $digest = @hash_file('sha256', $path);
        if ($digest === false) {
            throw new DomainException('FINGERPRINT_UNAVAILABLE: the snapshot cannot be read.');
        }

        return $digest;
    }

    private function assertDigest(string $path, string $expected): void
    {
        $this->checkSidecars($path);
        if ($this->digest($path) !== $expected) {
            throw new DomainException('SNAPSHOT_CHANGED: repeat with an offline copy.');
        }
    }

    private function uri(string $path, bool $readOnly): string
    {
        return 'file:' . implode('/', array_map('rawurlencode', explode('/', $path))) . ($readOnly ? '?mode=ro&immutable=1' : '?mode=rw');
    }

    private function connect(?string $path, bool $readOnly): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new DomainException('SQLITE_DRIVER_UNAVAILABLE: install pdo_sqlite.');
        }
        $pdo = new PDO('sqlite:' . ($path === null ? ':memory:' : $this->uri($path, $readOnly)), options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 0,
        ]);
        $pdo->exec('PRAGMA trusted_schema = OFF');
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($this->query($pdo, 'PRAGMA foreign_keys')->fetchColumn() !== 1
            || $this->query($pdo, 'PRAGMA trusted_schema')->fetchColumn() !== 0) {
            throw new DomainException('UNSUPPORTED_SQLITE: foreign key enforcement and trusted_schema OFF are required.');
        }

        return $pdo;
    }

    private function query(PDO $pdo, string $sql): PDOStatement
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new DomainException('SQLITE_QUERY_FAILED: required diagnostics were unavailable.');
        }

        return $statement;
    }

    /** @return list<array<string, mixed>> */
    private function rows(PDO $pdo, string $sql): array
    {
        $result = [];
        $statement = $this->query($pdo, $sql);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                throw new DomainException('SQLITE_QUERY_FAILED: unexpected diagnostic row.');
            }
            $normalized = [];
            foreach ($row as $name => $value) {
                if (!is_string($name)) {
                    throw new DomainException('SQLITE_QUERY_FAILED: unexpected diagnostic column.');
                }
                $normalized[$name] = $value;
            }
            $result[] = $normalized;
        }

        return $result;
    }

    /**
     * @param 'main'|'legacy' $db
     * @return Inspection
     */
    private function inspect(PDO $pdo, string $db): array
    {
        if ($this->query($pdo, "PRAGMA {$db}.integrity_check")->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
            throw new DomainException('INTEGRITY_CHECK_FAILED: the SQLite integrity check did not pass.');
        }
        if ($this->rows($pdo, "PRAGMA {$db}.foreign_key_check") !== []) {
            throw new DomainException('FOREIGN_KEY_VIOLATION: the database contains orphaned links.');
        }
        if ($this->query($pdo, "PRAGMA {$db}.encoding")->fetchColumn() !== 'UTF-8'
            || (int) $this->query($pdo, "PRAGMA {$db}.application_id")->fetchColumn() !== 0
            || (int) $this->query($pdo, "PRAGMA {$db}.user_version")->fetchColumn() !== 0) {
            throw new DomainException('UNKNOWN_DATABASE_PROFILE: unexpected encoding or application metadata.');
        }

        $tables = [];
        $hasSequence = false;
        foreach ($this->rows($pdo, "SELECT type, name, sql FROM {$db}.sqlite_master WHERE type <> 'index' ORDER BY name") as $object) {
            if ($object['type'] !== 'table' || !is_string($object['name']) || !is_string($object['sql'])) {
                throw new DomainException('UNKNOWN_SCHEMA_OBJECT: views, triggers and other extensions require separate acceptance.');
            }
            if ($object['name'] === 'sqlite_sequence') {
                $hasSequence = true;
                continue;
            }
            if (!in_array($object['name'], ['migrations', ...array_values(StockSchema::MIGRATIONS)], true)) {
                throw new DomainException('UNKNOWN_TABLE: the database contains a table outside the stock profile.');
            }
            $tables[$object['name']] = StockSchema::normalizeSql($object['sql']);
        }

        $token = false;
        if ($tables !== []) {
            if (!isset($tables['migrations'])) {
                throw new DomainException('MISSING_LEDGER: the migrations table is required for a nonempty profile.');
            }
            $this->checkTable($pdo, $db, 'migrations', $tables['migrations'], false);
            $token = $this->checkLedger($pdo, $db, array_keys($tables));
        }

        $missing = [];
        $rebuild = [];
        $indexes = [];
        foreach ($tables as $table => $sql) {
            $keyDefect = $this->checkTable($pdo, $db, $table, $sql, $token);
            if ($keyDefect !== null) {
                $rebuild[$table] = $keyDefect;
            }
            $this->checkIdentifiers($pdo, $db, $table);
            $this->checkQueueData($pdo, $db, $table, $token);
            $indexes[$table] = $this->checkIndexes($pdo, $db, $table);
            $needed = array_values(array_diff(StockSchema::INDEXES[$table] ?? [], array_keys($indexes[$table])));
            if ($needed !== []) {
                $missing[$table] = $needed;
            }
        }
        $sequences = $this->sequences($pdo, $db, $hasSequence, array_keys($tables), array_keys($rebuild));

        return [
            'status' => $rebuild !== [] ? 'REBUILD_REQUIRED' : ($missing !== [] ? 'ADD_INDEX' : 'READY'),
            'tables' => array_keys($tables),
            'token' => $token,
            'missing' => $missing,
            'rebuild' => $rebuild,
            'indexes' => $indexes,
            'sequences' => $sequences,
        ];
    }

    /**
     * @param 'main'|'legacy' $db
     * @param list<string> $tables
     */
    private function checkLedger(PDO $pdo, string $db, array $tables): bool
    {
        $expected = [];
        $token = false;
        foreach ($this->rows($pdo, "SELECT migration, batch FROM {$db}.migrations ORDER BY batch, id") as $entry) {
            if (!is_string($entry['migration']) || !is_int($entry['batch']) || $entry['batch'] < 1) {
                throw new DomainException('UNKNOWN_LEDGER: invalid migration identity or batch in migrations.');
            }
            if ($entry['migration'] === StockSchema::TOKEN_MIGRATION) {
                if ($token || !isset($expected['jobs'])) {
                    throw new DomainException('UNKNOWN_LEDGER: reservation-token migration is duplicated or precedes jobs.');
                }
                $token = true;
                continue;
            }
            $table = StockSchema::MIGRATIONS[$entry['migration']] ?? null;
            if ($table === null || isset($expected[$table])) {
                throw new DomainException('UNKNOWN_LEDGER: unexpected or duplicate migration identity.');
            }
            $expected[$table] = true;
        }
        if (array_diff($tables, ['migrations', ...array_keys($expected)]) !== []
            || array_diff(array_keys($expected), $tables) !== [] || ($token && !isset($expected['jobs']))) {
            throw new DomainException('LEDGER_SCHEMA_MISMATCH: migration history and known tables differ.');
        }

        return $token;
    }

    /** @param 'main'|'legacy' $db */
    private function checkTable(PDO $pdo, string $db, string $table, string $actual, bool $token): ?string
    {
        $quoted = StockSchema::quote($table);
        $columns = $this->rows($pdo, "PRAGMA {$db}.table_xinfo({$quoted})");
        $definitions = StockSchema::columns($table, $token);
        if (array_column($columns, 'name') !== array_keys($definitions)) {
            throw new DomainException("UNKNOWN_COLUMNS: {$table} does not match the recorded stock migration variant.");
        }
        if ($this->rows($pdo, "PRAGMA {$db}.foreign_key_list({$quoted})") !== []) {
            throw new DomainException("UNKNOWN_FOREIGN_KEY: {$table} has an unexpected foreign key declaration.");
        }
        $canonical = StockSchema::createSql($table, $token);
        $withoutExplicitNotNull = StockSchema::normalizeSql(str_replace(StockSchema::ID, 'INTEGER PRIMARY KEY AUTOINCREMENT', $canonical));
        $withoutPrimary = StockSchema::normalizeSql(str_replace(StockSchema::ID, 'INTEGER', $canonical));
        $missingIdKey = in_array($table, StockSchema::LEGACY_ID_TABLES, true) && $actual === $withoutPrimary;
        $nullableThrottleKey = $table === 'throttle_requests'
            && $actual === StockSchema::normalizeSql(str_replace('TEXT NOT NULL PRIMARY KEY', 'TEXT PRIMARY KEY', $canonical));
        if ($actual === StockSchema::normalizeSql($canonical) || $actual === $withoutExplicitNotNull || $missingIdKey || $nullableThrottleKey) {
            foreach ($columns as $column) {
                $name = $column['name'];
                if (!is_string($name) || !is_string($column['type'])) {
                    throw new DomainException("TABLE_METADATA_MISMATCH: {$table} column metadata could not be read.");
                }
                $definition = $definitions[$name];
                if ($missingIdKey && $name === 'id') {
                    $definition = 'INTEGER';
                }
                $expectedType = explode(' ', $definition)[0];
                $expectedPk = str_contains($definition, 'PRIMARY KEY') ? 1 : 0;
                if (strtoupper($column['type']) !== $expectedType || $column['pk'] !== $expectedPk || $column['hidden'] !== 0) {
                    throw new DomainException("TABLE_METADATA_MISMATCH: {$table} column metadata differs from its required DDL.");
                }
            }

            return match (true) {
                $missingIdKey => 'MISSING_PRIMARY_KEY',
                $nullableThrottleKey => 'MISSING_KEY_NOT_NULL',
                default => null,
            };
        }
        if (!in_array(1, array_column($columns, 'pk'), true)) {
            throw new DomainException("MISSING_PRIMARY_KEY: {$table} lacks its required primary key.");
        }
        if ($table === 'users' && !in_array('u', array_column($this->rows($pdo, "PRAGMA {$db}.index_list({$quoted})"), 'origin'), true)) {
            throw new DomainException('MISSING_UNIQUE: users.email requires a table UNIQUE constraint.');
        }

        throw new DomainException("UNKNOWN_TABLE_DDL: {$table} key, column or constraint definition is outside the stock profile.");
    }

    /** @param 'main'|'legacy' $db */
    private function checkIdentifiers(PDO $pdo, string $db, string $table): void
    {
        $key = $table === 'throttle_requests' ? 'key' : 'id';
        $type = $key === 'id' ? 'integer' : 'text';
        $qualified = $db . '.' . StockSchema::quote($table);
        $id = StockSchema::quote($key);
        if ((int) $this->query($pdo, "SELECT EXISTS(SELECT 1 FROM {$qualified} WHERE typeof({$id}) <> '{$type}')")->fetchColumn() === 1) {
            throw new DomainException("INVALID_IDENTIFIER: {$table}.{$key} contains NULL or has an unexpected SQLite storage class.");
        }
        if ((int) $this->query($pdo, "SELECT EXISTS(SELECT 1 FROM {$qualified} GROUP BY {$id} HAVING COUNT(*) > 1)")->fetchColumn() === 1) {
            throw new DomainException("DUPLICATE_IDENTIFIER: {$table}.{$key} is ambiguous.");
        }
    }

    /** @param 'main'|'legacy' $db */
    private function checkQueueData(PDO $pdo, string $db, string $table, bool $token): void
    {
        if (!isset(StockSchema::INDEXES[$table])) {
            return;
        }
        $invalid = ["typeof(queue) <> 'text'", "typeof(payload) NOT IN ('text', 'blob')"];
        if ($table === 'jobs') {
            $invalid = [
                ...$invalid,
                "typeof(attempts) <> 'integer' OR attempts < 0",
                "typeof(max_attempts) <> 'integer' OR max_attempts < 1",
                "typeof(reserved_at) NOT IN ('integer', 'null')",
                "typeof(available_at) <> 'integer'",
                "typeof(created_at) <> 'integer'",
            ];
            if ($token) {
                $invalid[] = "reservation_token IS NOT NULL AND (typeof(reservation_token) <> 'text' OR length(reservation_token) <> 32 OR reservation_token GLOB '*[^0-9a-f]*')";
            }
        } else {
            $invalid[] = "typeof(connection) <> 'text'";
            $invalid[] = "typeof(exception) NOT IN ('text', 'blob', 'null')";
            $invalid[] = "typeof(failed_at) <> 'integer'";
        }
        $qualified = $db . '.' . StockSchema::quote($table);
        $condition = implode(' OR ', $invalid);
        if ($this->query($pdo, "SELECT EXISTS(SELECT 1 FROM {$qualified} WHERE {$condition})")->fetchColumn() === 1) {
            throw new DomainException("INVALID_QUEUE_METADATA: {$table} contains unsupported values for the stock queue contract.");
        }
    }

    /**
     * @param 'main'|'legacy' $db
     * @return array<string, string>
     */
    private function checkIndexes(PDO $pdo, string $db, string $table): array
    {
        $ordinary = [];
        $required = match ($table) {
            'users' => ['u' => 'email'],
            'throttle_requests' => ['pk' => 'key'],
            default => [],
        };
        $quoted = StockSchema::quote($table);
        foreach ($this->rows($pdo, "PRAGMA {$db}.index_list({$quoted})") as $index) {
            if (!is_string($index['name']) || !is_string($index['origin']) || $index['partial'] !== 0) {
                throw new DomainException("UNKNOWN_INDEX: {$table} has an unsupported index shape.");
            }
            $info = $this->rows($pdo, "PRAGMA {$db}.index_xinfo(" . StockSchema::quote($index['name']) . ')');
            $keys = array_values(array_filter($info, static fn (array $column): bool => $column['key'] === 1));
            $key = $keys[0] ?? [];
            $column = $key['name'] ?? null;
            if (count($keys) !== 1 || !is_string($column) || !is_int($key['cid']) || $key['cid'] < 0
                || $key['desc'] !== 0 || !is_string($key['coll']) || strtoupper($key['coll']) !== 'BINARY') {
                throw new DomainException("UNKNOWN_INDEX: {$table} has an unsupported indexed column, collation or order.");
            }
            if ($index['origin'] === 'c' && $index['unique'] === 0
                && in_array($column, StockSchema::INDEXES[$table] ?? [], true) && !isset($ordinary[$column])) {
                $ordinary[$column] = $index['name'];
                continue;
            }
            if ($index['unique'] === 1 && ($required[$index['origin']] ?? null) === $column) {
                unset($required[$index['origin']]);
                continue;
            }

            throw new DomainException("UNKNOWN_INDEX: {$table} has an unexpected or duplicate index.");
        }
        if ($required !== []) {
            throw new DomainException("MISSING_KEY_INDEX: {$table} lacks its required constraint index.");
        }

        return $ordinary;
    }

    /**
     * @param 'main'|'legacy' $db
     * @param list<string> $tables
     * @param list<string> $rebuild
     * @return array<string, int>
     */
    private function sequences(PDO $pdo, string $db, bool $present, array $tables, array $rebuild): array
    {
        $result = [];
        $autoTables = array_diff($tables, ['throttle_requests', ...$rebuild]);
        $sequences = $present ? $this->rows($pdo, "SELECT name, seq FROM {$db}.sqlite_sequence") : [];
        foreach ($sequences as $entry) {
            if (!is_string($entry['name']) || !in_array($entry['name'], $autoTables, true)
                || !is_int($entry['seq']) || $entry['seq'] < 0 || isset($result[$entry['name']])) {
                throw new DomainException('INVALID_SEQUENCE: an unexpected sqlite_sequence entry was found.');
            }
            $result[$entry['name']] = $entry['seq'];
        }
        foreach ($autoTables as $table) {
            $max = $this->query($pdo, 'SELECT MAX(id) FROM ' . $db . '.' . StockSchema::quote($table))->fetchColumn();
            if (is_int($max) && $max > ($result[$table] ?? 0)) {
                throw new DomainException("INVALID_SEQUENCE: {$table} has an ID above its stored sequence.");
            }
        }

        return $result;
    }

    /** @return array{status: string, action: string, source_sha256: string} */
    private function addIndexes(string $source, string $digest): array
    {
        clearstatcache(true, $source);
        $stat = @stat($source);
        if ($stat === false || $stat['nlink'] !== 1) {
            throw new DomainException('SOURCE_NOT_PRIVATE: add-index requires an offline copy with one filesystem link.');
        }
        $pdo = $this->connect($source, false);
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($this->digest($source) !== $digest) {
                throw new DomainException('SNAPSHOT_CHANGED: repeat with an offline copy.');
            }
            $inspection = $this->inspect($pdo, 'main');
            if ($inspection['status'] === 'REBUILD_REQUIRED') {
                throw new DomainException('KEY_REBUILD_REQUIRED: repair the recognized key defects in a separate file.');
            }
            foreach ($inspection['missing'] as $table => $columns) {
                foreach ($columns as $column) {
                    $this->createIndex($pdo, $table, $column);
                }
            }
            if ($this->inspect($pdo, 'main')['status'] !== 'READY') {
                throw new DomainException('RECHECK_FAILED: added indexes did not satisfy the stock schema.');
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
        unset($pdo);

        return ['status' => 'READY', 'action' => $inspection['status'] === 'READY' ? 'unchanged' : 'indexes_added', 'source_sha256' => $this->digest($source)];
    }

    private function createIndex(PDO $pdo, string $table, string $column, ?string $name = null): void
    {
        $name ??= 'annabel_upgrade_' . bin2hex(random_bytes(16)) . '_' . $table . '_' . $column;
        $pdo->exec('CREATE INDEX ' . StockSchema::quote($name) . ' ON ' . StockSchema::quote($table) . ' (' . StockSchema::quote($column) . ')');
    }

    /** @return array{status: string, action: string, source_sha256: string, target_sha256: string} */
    private function rebuild(string $source, string $destination, string $digest): array
    {
        $this->checkSidecars($destination);
        if (file_exists($destination) || is_link($destination)) {
            throw new DomainException('DESTINATION_EXISTS: choose an unused filename for the recovery artifact.');
        }
        $temporary = @tempnam(dirname($destination), '.annabel-rebuild-');
        if ($temporary === false) {
            throw new DomainException('DESTINATION_UNAVAILABLE: cannot create a private staging file.');
        }
        try {
            if (dirname($temporary) !== dirname($destination)) {
                throw new DomainException('DESTINATION_UNAVAILABLE: cannot stage in the destination directory.');
            }
            $this->buildCopy($source, $temporary, $digest);
            $verified = $this->connect($temporary, true);
            if ($this->inspect($verified, 'main')['status'] !== 'READY') {
                throw new DomainException('RECHECK_FAILED: the recovered file failed independent reopen checks.');
            }
            unset($verified);
            $this->assertDigest($source, $digest);
            $this->checkSidecars($destination);
            $targetDigest = $this->digest($temporary);
            if (!@link($temporary, $destination)) {
                throw new DomainException('DESTINATION_PUBLISH_FAILED: no recovery artifact was admitted at the requested path.');
            }

            return ['status' => 'READY', 'action' => 'verified_copy', 'source_sha256' => $digest, 'target_sha256' => $targetDigest];
        } finally {
            @unlink($temporary);
        }
    }

    private function buildCopy(string $source, string $target, string $digest): void
    {
        $pdo = $this->connect($target, false);
        $attach = $pdo->prepare('ATTACH DATABASE ? AS legacy');
        $attach->execute([$this->uri($source, true)]);
        $pdo->beginTransaction();
        try {
            $inspection = $this->inspect($pdo, 'legacy');
            if ($inspection['status'] !== 'REBUILD_REQUIRED') {
                throw new DomainException('REBUILD_NOT_APPLICABLE: only recognized legacy key defects can be rebuilt.');
            }
            foreach ($inspection['tables'] as $table) {
                $pdo->exec(StockSchema::createSql($table, $inspection['token']));
                $name = StockSchema::quote($table);
                $columns = array_map(StockSchema::quote(...), array_keys(StockSchema::columns($table, $inspection['token'])));
                $list = implode(', ', $columns);
                $pdo->exec("INSERT INTO main.{$name} ({$list}) SELECT {$list} FROM legacy.{$name}");
                $this->compareRows($pdo, $name, $columns);
                foreach (StockSchema::INDEXES[$table] ?? [] as $column) {
                    $this->createIndex($pdo, $table, $column, $inspection['indexes'][$table][$column] ?? null);
                }
            }
            $deleteSequence = $pdo->prepare('DELETE FROM main.sqlite_sequence WHERE name = ?');
            foreach (array_diff($inspection['tables'], array_keys($inspection['rebuild'])) as $table) {
                $deleteSequence->execute([$table]);
            }
            $pdo->exec('INSERT INTO main.sqlite_sequence SELECT name, seq FROM legacy.sqlite_sequence');
            $reopened = $this->inspect($pdo, 'main');
            if ($reopened['status'] !== 'READY' || array_diff_assoc($inspection['sequences'], $reopened['sequences']) !== []) {
                throw new DomainException('RECHECK_FAILED: the rebuilt schema or high-water marks differ.');
            }
            $this->assertDigest($source, $digest);
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    /** @param list<string> $columns */
    private function compareRows(PDO $pdo, string $table, array $columns): void
    {
        $sourceCount = $this->query($pdo, "SELECT COUNT(*) FROM legacy.{$table}")->fetchColumn();
        $targetCount = $this->query($pdo, "SELECT COUNT(*) FROM main.{$table}")->fetchColumn();
        $projection = [];
        foreach ($columns as $column) {
            $projection[] = $column . ' COLLATE BINARY';
            $projection[] = "typeof({$column})";
        }
        $list = implode(', ', $projection);
        $left = "SELECT {$list} FROM legacy.{$table}";
        $right = "SELECT {$list} FROM main.{$table}";
        if ($sourceCount !== $targetCount || (int) $this->query($pdo, "SELECT EXISTS({$left} EXCEPT {$right}) OR EXISTS({$right} EXCEPT {$left})")->fetchColumn() !== 0) {
            throw new DomainException("ROW_COPY_MISMATCH: {$table} values, row counts or storage classes differ.");
        }
    }
}
