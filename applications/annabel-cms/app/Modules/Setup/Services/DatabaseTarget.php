<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Codemonster\Cms\Support\Installation\SetupFailure;
use PDO;

final class DatabaseTarget
{
    /**
     * @param array<string, mixed> $input
     * @return array{host:string,port:int,database:string}
     */
    public static function from(array $input): array
    {
        $host = $input['host'] ?? null;
        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $database = $input['database'] ?? null;
        if (!is_string($host) || ($host !== 'localhost' && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host) !== 1)
            || $port === false || ($host === 'localhost' && $port !== 3306) || !is_string($database) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $database) !== 1
            || in_array(strtolower($database), ['information_schema', 'mysql', 'performance_schema', 'sys'], true)
        ) {
            throw new SetupFailure('database_target_invalid', 422);
        }

        return ['host' => $host, 'port' => $port, 'database' => $database];
    }

    /**
     * @return array<int, mixed> */
    public static function options(string $host): array
    {
        $options = [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_PERSISTENT => false];
        if (in_array($host, ['localhost', '127.0.0.1'], true)) {
            return $options;
        }
        $ca = env('DB_SSL_CA');
        if ((!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !env('CMS_SETUP_DB_NETWORK_PINNED', false, true))
            || !is_string($ca) || !is_readable($ca)
        ) {
            throw new SetupFailure('database_transport_unapproved', 422);
        }

        return $options + self::tls($ca);
    }

    /**
     * @return array<int, mixed> */
    public static function tls(string $ca): array
    {
        $caAttribute = 'Pdo\\Mysql::ATTR_SSL_CA';
        $verifyAttribute = 'Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT';
        if (defined($caAttribute) && defined($verifyAttribute)) {
            return [(int) constant($caAttribute) => $ca, (int) constant($verifyAttribute) => true];
        }

        return [PDO::MYSQL_ATTR_SSL_CA => $ca, PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
    }
}
