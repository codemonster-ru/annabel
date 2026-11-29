<?php

namespace Codemonster\Session\Handlers;

use RedisCluster;
use SessionHandlerInterface;

/** @api */
class RedisClusterSessionHandler implements SessionHandlerInterface
{
    protected RedisCluster $cluster;
    protected string $prefix;
    protected int $ttl;
    protected int $retries;
    protected int $retryDelayMs;

    public function __construct(
        RedisCluster $cluster,
        string $prefix = 'sess_',
        int $ttl = 0,
        int $retries = 1,
        int $retryDelayMs = 50,
    ) {
        $this->cluster = $cluster;
        $this->prefix = $prefix;
        $this->ttl = $ttl;
        $this->retries = max(0, $retries);
        $this->retryDelayMs = max(0, $retryDelayMs);
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $value = $this->retry(function () use ($id) {
            $this->cluster->clearLastError();
            $value = $this->cluster->get($this->prefix . $id);

            return $value === false && $this->cluster->getLastError() === null ? '' : $value;
        });

        return is_string($value) ? $value : false;
    }

    public function write(string $id, string $data): bool
    {
        $key = $this->prefix . $id;

        if ($this->ttl > 0) {
            $result = $this->retry(function () use ($key, $data) {
                return $this->cluster->setex($key, $this->ttl, $data);
            });
        } else {
            $result = $this->retry(function () use ($key, $data) {
                return $this->cluster->set($key, $data);
            });
        }

        return $result === true || is_string($result);
    }

    public function destroy(string $id): bool
    {
        return is_int($this->retry(function () use ($id) {
            return $this->cluster->del($this->prefix . $id);
        }));
    }

    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }

    private function retry(callable $callback): mixed
    {
        $attempt = 0;
        $lastException = null;

        while ($attempt <= $this->retries) {
            try {
                return $callback();
            } catch (\Throwable $exception) {
                $lastException = $exception;
                if ($attempt >= $this->retries) {
                    throw $exception;
                }
                if ($this->retryDelayMs > 0) {
                    usleep($this->retryDelayMs * 1000);
                }
            }

            $attempt++;
        }

        if ($lastException instanceof \Throwable) {
            throw $lastException;
        }

        return null;
    }
}
