<?php

use Codemonster\Session\Handlers\RedisClusterSessionHandler;
use PHPUnit\Framework\TestCase;

class RedisClusterSessionTestClient
{
    /** @var array<string, mixed> */
    public array $store = [];
    /** @var array<int, array<int, mixed>> */
    public array $calls = [];

    public function __construct(mixed ...$arguments)
    {
        unset($arguments);
    }

    public function get(string $key): string|false
    {
        $this->calls[] = ['get', $key];
        $value = $this->store[$key] ?? null;

        return is_string($value) ? $value : false;
    }

    public function clearLastError(): bool
    {
        return true;
    }

    public function getLastError(): ?string
    {
        return null;
    }

    public function set(string $key, mixed $value, mixed $options = null): RedisCluster|string|bool
    {
        $this->calls[] = ['set', $key, $value];
        $this->store[$key] = $value;

        return true;
    }

    public function setex(string $key, int $seconds, string $value): true
    {
        $this->calls[] = ['setex', $key, $seconds, $value];
        $this->store[$key] = $value;

        return true;
    }

    public function del(string $key): int
    {
        $this->calls[] = ['del', $key];
        unset($this->store[$key]);

        return 1;
    }
}

if (!class_exists('RedisCluster')) {
    class_alias(RedisClusterSessionTestClient::class, 'RedisCluster');
}

final class RedisClusterSessionHandlerTest extends TestCase
{
    public function testReadWriteAndDestroy(): void
    {
        if (!class_exists('RedisCluster')) {
            $this->markTestSkipped('RedisCluster class is not available.');
        }
        if (getenv('REDIS_CLUSTER_TESTS') === false || getenv('REDIS_CLUSTER_TESTS') === '') {
            $this->markTestSkipped('Set REDIS_CLUSTER_TESTS=1 to run RedisCluster integration tests.');
        }

        $seeds = getenv('REDIS_CLUSTER_SEEDS');
        $seeds = $seeds === false || $seeds === ''
            ? '127.0.0.1:7000,127.0.0.1:7001,127.0.0.1:7002'
            : $seeds;
        $seedList = array_filter(array_map('trim', explode(',', $seeds)));
        if ($seedList === []) {
            $this->markTestSkipped('REDIS_CLUSTER_SEEDS is empty.');
        }

        $cluster = new RedisCluster(null, $seedList);
        $handler = new RedisClusterSessionHandler($cluster, 'sess_', 0);
        $id = bin2hex(random_bytes(8));

        $this->assertSame('', $handler->read($id));

        $this->assertTrue($handler->write($id, 'value'));
        $this->assertSame('value', $handler->read($id));

        $this->assertTrue($handler->destroy($id));
        $this->assertSame('', $handler->read($id));
    }

    public function testWriteUsesTtlWhenConfigured(): void
    {
        if (!class_exists('RedisCluster')) {
            $this->markTestSkipped('RedisCluster class is not available.');
        }
        if (getenv('REDIS_CLUSTER_TESTS') === false || getenv('REDIS_CLUSTER_TESTS') === '') {
            $this->markTestSkipped('Set REDIS_CLUSTER_TESTS=1 to run RedisCluster integration tests.');
        }

        $seeds = getenv('REDIS_CLUSTER_SEEDS');
        $seeds = $seeds === false || $seeds === ''
            ? '127.0.0.1:7000,127.0.0.1:7001,127.0.0.1:7002'
            : $seeds;
        $seedList = array_filter(array_map('trim', explode(',', $seeds)));
        if ($seedList === []) {
            $this->markTestSkipped('REDIS_CLUSTER_SEEDS is empty.');
        }

        $cluster = new RedisCluster(null, $seedList);
        $handler = new RedisClusterSessionHandler($cluster, 'sess_', 60);

        $handler->write('abc', 'value');

        if (property_exists($cluster, 'calls')) {
            $this->assertSame(['setex', 'sess_abc', 60, 'value'], $cluster->calls[0] ?? []);
        } elseif (method_exists($cluster, 'ttl')) {
            $ttl = $cluster->ttl('sess_abc');
            $this->assertGreaterThan(0, $ttl);
            $this->assertLessThanOrEqual(60, $ttl);
        }
    }

    public function testRetryOnFailure(): void
    {
        if (!class_exists('RedisCluster')) {
            $this->markTestSkipped('RedisCluster class is not available.');
        }
        if (getenv('REDIS_CLUSTER_TESTS') === false || getenv('REDIS_CLUSTER_TESTS') === '') {
            $this->markTestSkipped('Set REDIS_CLUSTER_TESTS=1 to run RedisCluster integration tests.');
        }

        $seeds = getenv('REDIS_CLUSTER_SEEDS');
        $seeds = $seeds === false || $seeds === ''
            ? '127.0.0.1:7000,127.0.0.1:7001,127.0.0.1:7002'
            : $seeds;
        $seedList = array_filter(array_map('trim', explode(',', $seeds)));
        if ($seedList === []) {
            $this->markTestSkipped('REDIS_CLUSTER_SEEDS is empty.');
        }

        $cluster = new class (null, $seedList) extends RedisCluster {
            private int $tries = 0;
            public function set(string $key, mixed $value, mixed $options = null): RedisCluster|string|bool
            {
                $this->tries++;
                if ($this->tries === 1) {
                    throw new \RuntimeException('fail');
                }
                if (!is_string($value) || (!is_array($options) && !is_int($options) && $options !== null)) {
                    return false;
                }

                return $options === null
                    ? parent::set($key, $value)
                    : parent::set($key, $value, $options);
            }
        };

        assert($cluster instanceof RedisCluster);
        $handler = new RedisClusterSessionHandler($cluster, 'sess_', 0, 1, 0);
        $this->assertTrue($handler->write('abc', 'value'));
    }
}
