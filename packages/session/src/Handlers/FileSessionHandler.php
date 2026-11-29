<?php

namespace Codemonster\Session\Handlers;

use Codemonster\DateTime\SystemClock;
use Psr\Clock\ClockInterface;
use SessionHandlerInterface;

/** @api */
class FileSessionHandler implements SessionHandlerInterface
{
    protected ClockInterface $clock;

    public function __construct(protected string $path, ?ClockInterface $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();

        if (file_exists($path) && !is_dir($path)) {
            throw new \RuntimeException("Session path exists and is not a directory: {$path}");
        }

        if (!is_dir($path)) {
            if (!mkdir($path, 0777, true) && !is_dir($path)) {
                throw new \RuntimeException("Failed to create session directory: {$path}");
            }
        }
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
        $file = "{$this->path}/sess_{$id}";

        if (!file_exists($file)) {
            return '';
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            clearstatcache(true, $file);
            if (!file_exists($file)) {
                return '';
            }

            throw new \RuntimeException('Unable to read session data.');
        }

        $contents = false;

        if (flock($handle, LOCK_SH)) {
            $contents = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        }

        fclose($handle);
        if ($contents === false) {
            throw new \RuntimeException('Unable to read session data.');
        }

        return $contents;
    }

    public function write(string $id, string $data): bool
    {
        $file = "{$this->path}/sess_{$id}";

        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
            @unlink($tmp);

            return false;
        }

        if (@rename($tmp, $file)) {
            return true;
        }

        @unlink($tmp);

        return false;
    }

    public function destroy(string $id): bool
    {
        $file = "{$this->path}/sess_{$id}";

        if (!file_exists($file) || @unlink($file)) {
            return true;
        }

        clearstatcache(true, $file);

        return !file_exists($file);
    }

    public function gc(int $max_lifetime): int|false
    {
        $count = 0;

        $files = glob("{$this->path}/sess_*");

        if ($files === false) {
            return false;
        }

        $now = $this->clock->now()->getTimestamp();

        foreach ($files as $file) {
            $modifiedAt = filemtime($file);
            if ($modifiedAt !== false && $modifiedAt + $max_lifetime < $now) {
                if (unlink($file)) {
                    $count++;
                }
            }
        }

        return $count;
    }
}
