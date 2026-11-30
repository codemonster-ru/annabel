<?php

namespace Codemonster\Cms\Support\Installation;

use Codemonster\DateTime\SystemClock;
use Psr\Clock\ClockInterface;

class InstallationState
{
    private ClockInterface $clock;

    public function __construct(private string $path, ?ClockInterface $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function isInstalled(): bool
    {
        try {
            return ($this->data()['phase'] ?? null) === 'installed';
        } catch (SetupFailure) {
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    public function data(): ?array
    {
        $data = PrivateFile::read($this->path, true);
        if ($data === null) {
            return null;
        }
        if (!array_key_exists('version', $data) && is_string($data['installed_at'] ?? null) && $data['installed_at'] !== '') {
            return ['phase' => 'installed', 'legacy' => true, 'installed_at' => $data['installed_at']];
        }
        if (($data['version'] ?? null) !== 1
            || !is_string($data['id'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $data['id']) !== 1
            || !is_array($data['target'] ?? null) || array_keys($data['target']) !== ['host', 'port', 'database']
            || !is_string($data['target']['host']) || !is_int($data['target']['port']) || !is_string($data['target']['database'])
            || !is_string($data['server'] ?? null) || preg_match('/\A[0-9a-f-]{36}\z/', $data['server']) !== 1
            || !is_string($data['plan'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $data['plan']) !== 1
            || !is_int($data['revision'] ?? null) || $data['revision'] < 0
            || !array_key_exists('generation', $data) || ($data['generation'] !== null && !is_int($data['generation']))
            || !is_string($data['phase'] ?? null)
            || !in_array($data['phase'], ['configure', 'migrations', 'seeds', 'administrator', 'verify', 'installed'], true)
            || (fileperms($this->path) & 0077) !== 0
        ) {
            throw new SetupFailure('state_unreadable');
        }

        return $data;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    public function locked(callable $operation): mixed
    {
        PrivateFile::directory(dirname($this->path));
        $path = $this->path . '.lock';
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new SetupFailure('state_unwritable', 503);
        }
        $previousUmask = umask(0077);
        try {
            $lock = @fopen($path, 'c');
        } finally {
            umask($previousUmask);
        }
        if ($lock === false) {
            throw new SetupFailure('state_unwritable', 503);
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new SetupFailure('busy');
            }

            return $operation();
        } finally {
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $data */
    public function write(array $data): void
    {
        if ($data['phase'] === 'installed') {
            $data['installed_at'] = $this->clock->now()->format(DATE_ATOM);
        }
        PrivateFile::write($this->path, $data);
    }
}
