<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

final class RecoveryDatabaseStateMySqlTest extends TestCase
{
    private const ROWS = 48;
    private const HALF_ROW = 262144;

    public function testStreamsTheSameFingerprintAndRestoresTheConnectionMode(): void
    {
        if (getenv('ANNABEL_S1_MYSQL_TEST') !== '1') {
            self::markTestSkipped('Requires the isolated S1 MySQL test server.');
        }
        $host = getenv('ANNABEL_S1_MYSQL_HOST') ?: '127.0.0.1';
        $port = getenv('ANNABEL_S1_MYSQL_PORT') ?: '3306';
        $username = getenv('ANNABEL_S1_MYSQL_USER') ?: 'root';
        $password = getenv('ANNABEL_S1_MYSQL_PASSWORD') ?: '';
        $dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
        $server = new PDO($dsn, $username, $password);
        $database = 'annabel_restore_' . bin2hex(random_bytes(6));
        $server->exec("CREATE DATABASE $database");
        try {
            $server->exec("USE $database");
            $server->exec('CREATE TABLE dumped_records (
                id INT NOT NULL PRIMARY KEY, bytes LONGBLOB NOT NULL, label VARCHAR(32) NULL
            ) ENGINE=InnoDB');
            $server->exec('CREATE TABLE extension_operations (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, operation_id CHAR(32) NOT NULL, detail VARBINARY(32) NULL
            ) ENGINE=InnoDB');

            $insert = $server->prepare('INSERT INTO dumped_records VALUES (?, UNHEX(REPEAT(\'00ff\', ?)), ?)');
            $payload = str_repeat("\0\xff", self::HALF_ROW);
            $hash = hash_init('sha256');
            $this->shape($server, $hash, 'dumped_records');
            // Physical insertion order differs from the primary-key digest order.
            for ($id = self::ROWS; $id > 0; $id--) {
                $insert->execute([$id, self::HALF_ROW, self::label($id)]);
            }
            for ($id = 1; $id <= self::ROWS; $id++) {
                $this->append($hash, [(string) $id, $payload, self::label($id)]);
            }
            $other = str_repeat('a', 32);
            $excluded = str_repeat('b', 32);
            $journal = $server->prepare('INSERT INTO extension_operations (operation_id, detail) VALUES (?, ?)');
            $journal->execute([$other, "\0\xff"]);
            $journal->execute([$excluded, null]);
            $this->shape($server, $hash, 'extension_operations');
            $this->append($hash, ['1', $other, "\0\xff"]);
            $expected = hash_final($hash);

            foreach (['buffered', 'streaming'] as $mode) {
                $result = $this->observe($dsn . ';dbname=' . $database, $excluded, $mode);
                self::assertSame($expected, $result['fingerprint']);
                self::assertSame($mode === 'buffered', $result['buffered']);
                self::assertSame('17', $result['next']);
                self::assertLessThan(16 * 1024 * 1024, $result['peak']);
            }
        } finally {
            $server->exec("DROP DATABASE $database");
        }
    }

    private function shape(PDO $server, \HashContext $hash, string $table): void
    {
        $statement = $server->query('SHOW CREATE TABLE ' . $table);
        self::assertNotFalse($statement);
        $ddl = $statement->fetch(PDO::FETCH_NUM);
        self::assertIsArray($ddl);
        if ($table === 'extension_operations') {
            $ddl[1] = str_replace(' AUTO_INCREMENT=3', '', $ddl[1]);
        }
        hash_update($hash, json_encode($ddl, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param list<string|null> $fields */
    private function append(\HashContext $hash, array $fields): void
    {
        foreach ($fields as $field) {
            hash_update($hash, $field === null ? "n\n" : strlen($field) . ':' . $field);
        }
        hash_update($hash, "\n");
    }

    private static function label(int $id): ?string
    {
        return match ($id) {
            1 => '',
            2 => "строка\nстрока",
            default => null,
        };
    }

    /** @return array{fingerprint:string,buffered:bool,next:string,peak:int} */
    private function observe(string $dsn, string $excluded, string $mode): array
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $pdo = new PDO($argv[1], getenv('ANNABEL_S1_MYSQL_USER') ?: 'root', getenv('ANNABEL_S1_MYSQL_PASSWORD') ?: '');
            $attribute = PHP_VERSION_ID >= 80400 ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
            if (!$pdo->setAttribute($attribute, $argv[3] === 'buffered')) {
                exit(2);
            }
            $fingerprint = \Codemonster\Cms\Support\Lifecycle\RecoveryDatabaseState::fingerprint($pdo, $argv[2]);
            echo json_encode([
                'fingerprint' => $fingerprint,
                'buffered' => $pdo->getAttribute($attribute),
                'next' => (string) $pdo->query('SELECT 17')->fetchColumn(),
                'peak' => memory_get_peak_usage(true),
            ], JSON_THROW_ON_ERROR);
            PHP;
        $child = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=16M', '-r', $script, $dsn, $excluded, $mode],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
        );
        self::assertIsResource($child);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($child), (string) $errors);
        self::assertIsString($output);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
