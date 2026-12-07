<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use Closure;
use JsonException;

/**
 * Local adapter for an explicitly provisioned operator area. Keep the anchor
 * directory outside the state restore unit. Neither path belongs in Web space.
 */
final readonly class ProtectedTrustStore implements TrustStore
{
    private const MAX_SNAPSHOT = 16_777_216;

    public function __construct(private string $stateDirectory, private string $anchorDirectory)
    {
        self::protectedDirectory($stateDirectory);
        self::protectedDirectory($anchorDirectory);
        if ($stateDirectory === $anchorDirectory || str_starts_with($anchorDirectory . '/', $stateDirectory . '/')
            || str_starts_with($stateDirectory . '/', $anchorDirectory . '/')
        ) {
            throw new ProtocolError('trust_state_paths_overlap');
        }
    }

    /** @param array<string, mixed> $state */
    public function provision(array $state): TrustSnapshot
    {
        return $this->locked(function () use ($state): TrustSnapshot {
            $this->requireEmpty();

            return $this->publish(1, $state);
        }, provision: true);
    }

    /** @internal For initial participation before publishing its independent intent. */
    public function requireUnprovisioned(): void
    {
        $this->locked($this->requireEmpty(...), provision: true);
    }

    /**
     * Resume only the revision-one state already fixed by a protected lifecycle intent.
     * @internal
     * @param array<string,mixed> $state
     */
    public function provisionExact(array $state): TrustSnapshot
    {
        return $this->locked(function () use ($state): TrustSnapshot {
            $bytes = self::encode(['revision' => 1, 'state' => $state]);
            if (strlen($bytes) > self::MAX_SNAPSHOT) {
                throw new ProtocolError('trust_state_capacity');
            }
            $digest = hash('sha256', $bytes);
            $pointer = self::encode(['revision' => 1, 'sha256' => $digest]);
            $stateTemporary = self::checkInitialFiles($this->stateDirectory, [$digest . '.json'], $bytes);
            $anchorTemporary = self::checkInitialFiles($this->anchorDirectory, ['anchor', 'pending'], $pointer, allowLock: true);
            $anchor = $this->anchor('anchor');
            if ($anchor !== null || $this->anchor('pending') !== null) {
                // A pointer is meaningful only if its exact snapshot is present.
                $this->snapshot(['revision' => 1, 'sha256' => $digest]);
            }
            if ($stateTemporary !== null && $anchorTemporary !== null) {
                throw new ProtocolError('trust_state_recovery_mismatch');
            }
            $temporary = $stateTemporary ?? $anchorTemporary;
            if ($temporary !== null) {
                if (!@unlink($temporary)) {
                    throw new ProtocolError('trust_state_interrupted');
                }
                self::syncDirectory(dirname($temporary));
            }
            if ($anchor !== null) {
                return $this->read();
            }

            return $this->publish(1, $state);
        }, provision: true);
    }

    private function requireEmpty(): void
    {
        foreach ([$this->stateDirectory, $this->anchorDirectory] as $directory) {
            $entries = @scandir($directory);
            if ($entries === false || array_diff($entries, ['.', '..', 'lock'])) {
                throw new ProtocolError('trust_state_already_present');
            }
        }
    }

    /** @param non-empty-list<string> $authoritative */
    private static function checkInitialFiles(string $directory, array $authoritative, string $expected, bool $allowLock = false): ?string
    {
        $entries = @scandir($directory);
        if ($entries === false) {
            throw new ProtocolError('trust_state_unavailable');
        }
        $temporary = null;
        foreach (array_diff($entries, $allowLock ? ['.', '..', 'lock'] : ['.', '..']) as $name) {
            $file = $directory . '/' . $name;
            if (in_array($name, $authoritative, true) && self::file($file, strlen($expected)) === $expected) {
                continue;
            }
            if ($temporary === null && preg_match('/\A\.pending-[a-f0-9]{32}\z/D', $name) === 1) {
                $bytes = self::file($file, strlen($expected));
                if ($bytes !== null && str_starts_with($expected, $bytes)) {
                    $temporary = $file;

                    continue;
                }
            }

            throw new ProtocolError('trust_state_recovery_mismatch');
        }

        return $temporary;
    }

    public function load(): TrustSnapshot
    {
        return $this->locked(fn (): TrustSnapshot => $this->read());
    }

    /** @param array<string, mixed> $state */
    public function advance(TrustSnapshot $expected, array $state): TrustSnapshot
    {
        return $this->locked(function () use ($expected, $state): TrustSnapshot {
            $current = $this->read();
            if ($current->revision !== $expected->revision || !hash_equals($current->sha256, $expected->sha256)) {
                throw new ProtocolError('trust_state_stale_writer');
            }

            if ($state === $current->state) {
                return $current;
            }

            if ($current->revision >= ReferenceProfile::MAX_INTEGER) {
                throw new ProtocolError('trust_state_capacity');
            }

            return $this->publish($current->revision + 1, $state);
        });
    }

    /**
     * Retry an interrupted commit only with a separately confirmed exact
     * expected anchor. The pending file alone does not authorise recovery.
     *
     * @param array{revision: int, sha256: string} $confirmed
     */
    public function recoverInterrupted(array $confirmed): TrustSnapshot
    {
        return $this->locked(function () use ($confirmed): TrustSnapshot {
            $pending = $this->anchor('pending');
            if ($pending === null || count($confirmed) !== 2 || ($confirmed['revision'] ?? null) !== $pending['revision']
                || ($confirmed['sha256'] ?? null) !== $pending['sha256']
            ) {
                throw new ProtocolError('trust_state_recovery_mismatch');
            }
            $anchor = $this->anchor('anchor');
            if (($anchor === null && $pending['revision'] !== 1)
                || ($anchor !== null && $anchor !== $pending && $anchor['revision'] + 1 !== $pending['revision'])
            ) {
                throw new ProtocolError('trust_state_recovery_mismatch');
            }

            $snapshot = $this->snapshot($pending);
            self::atomic($this->anchorDirectory . '/anchor', self::encode($pending));
            $this->clearPending();

            return $snapshot;
        });
    }

    private function read(): TrustSnapshot
    {
        $anchor = $this->anchor('anchor');
        if ($anchor === null) {
            throw new ProtocolError('trust_anchor_missing');
        }

        $pending = $this->anchor('pending');
        if ($pending !== null && $pending !== $anchor) {
            throw new ProtocolError('trust_state_interrupted');
        }

        $snapshot = $this->snapshot($anchor);
        if ($pending !== null) {
            // The new anchor already commits this exact snapshot.
            $this->clearPending();
        }

        return $snapshot;
    }

    /** @param array{revision: int, sha256: string} $anchor */
    private function snapshot(array $anchor): TrustSnapshot
    {
        $bytes = self::file($this->stateDirectory . '/' . $anchor['sha256'] . '.json', self::MAX_SNAPSHOT);
        if ($bytes === null || !hash_equals($anchor['sha256'], hash('sha256', $bytes))) {
            throw new ProtocolError('trust_state_anchor_mismatch');
        }

        $record = self::decode($bytes);
        if (($record['revision'] ?? null) !== $anchor['revision'] || !is_array($record['state'] ?? null)) {
            throw new ProtocolError('trust_state_anchor_mismatch');
        }

        return new TrustSnapshot($anchor['revision'], $anchor['sha256'], $record['state']);
    }

    /** @param array<string, mixed> $state */
    private function publish(int $revision, array $state): TrustSnapshot
    {
        $bytes = self::encode(['revision' => $revision, 'state' => $state]);
        if (strlen($bytes) > self::MAX_SNAPSHOT) {
            throw new ProtocolError('trust_state_capacity');
        }

        $digest = hash('sha256', $bytes);
        $pointer = self::encode(['revision' => $revision, 'sha256' => $digest]);
        self::atomic($this->stateDirectory . '/' . $digest . '.json', $bytes);
        self::atomic($this->anchorDirectory . '/pending', $pointer);
        self::atomic($this->anchorDirectory . '/anchor', $pointer);
        $this->clearPending();

        return new TrustSnapshot($revision, $digest, $state);
    }

    private function clearPending(): void
    {
        if (!@unlink($this->anchorDirectory . '/pending')) {
            throw new ProtocolError('trust_state_interrupted');
        }
        self::syncDirectory($this->anchorDirectory);
    }

    /** @return array{revision: int, sha256: string}|null */
    private function anchor(string $name): ?array
    {
        $bytes = self::file($this->anchorDirectory . '/' . $name, 128);
        if ($bytes === null) {
            return null;
        }
        $record = self::decode($bytes);
        if (array_keys($record) !== ['revision', 'sha256']) {
            throw new ProtocolError('invalid_trust_anchor');
        }

        return ['revision' => Wire::integer($record['revision']), 'sha256' => Wire::digest($record['sha256'])];
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function locked(Closure $operation, bool $provision = false): mixed
    {
        $stateOwner = self::protectedDirectory($this->stateDirectory);
        $anchorOwner = self::protectedDirectory($this->anchorDirectory);
        if ($stateOwner !== $anchorOwner) {
            throw new ProtocolError('trust_state_path_unprotected');
        }

        $path = $this->anchorDirectory . '/lock';
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false) {
            self::regular($stat, $anchorOwner);
        } elseif (!$provision) {
            throw new ProtocolError('trust_anchor_missing');
        }

        $created = $provision ? self::createPrivate($path) : false;
        $handle = $created !== false ? $created : @fopen($path, 'rb');
        if ($handle === false) {
            throw new ProtocolError('trust_anchor_missing');
        }

        try {
            if ($created !== false && !@chmod($path, 0600)) {
                throw new ProtocolError('trust_state_unavailable');
            }
            self::regular(fstat($handle), $anchorOwner);
            if (!@flock($handle, LOCK_EX)) {
                throw new ProtocolError('trust_state_unavailable');
            }

            return $operation();
        } finally {
            fclose($handle);
        }
    }

    private static function protectedDirectory(string $path): int
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || realpath($path) !== $path || ($stat['mode'] & 0170077) !== 0040000) {
            throw new ProtocolError('trust_state_path_unprotected');
        }

        return $stat['uid'];
    }

    /** @param array<string|int, int>|false $stat */
    private static function regular(array|false $stat, int $owner): void
    {
        if ($stat === false || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1 || $stat['uid'] !== $owner) {
            throw new ProtocolError('trust_state_path_unprotected');
        }
    }

    private static function file(string $path, int $limit): ?string
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return null;
        }

        $owner = self::protectedDirectory(dirname($path));
        self::regular($stat, $owner);
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ProtocolError('trust_state_unavailable');
        }

        try {
            self::regular(fstat($handle), $owner);
            $bytes = stream_get_contents($handle, $limit + 1);
            if ($bytes === false || strlen($bytes) > $limit) {
                throw new ProtocolError('trust_state_unavailable');
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    private static function atomic(string $destination, string $bytes): void
    {
        $temp = dirname($destination) . '/.pending-' . bin2hex(random_bytes(16));
        $handle = self::createPrivate($temp);
        if ($handle === false) {
            throw new ProtocolError('trust_state_write_failed');
        }

        try {
            if (!@chmod($temp, 0600) || @fwrite($handle, $bytes) !== strlen($bytes) || !@fflush($handle)
                || !@fsync($handle) || !@rename($temp, $destination)
            ) {
                throw new ProtocolError('trust_state_write_failed');
            }
        } finally {
            fclose($handle);
            if (is_file($temp)) {
                @unlink($temp);
            }
        }

        self::syncDirectory(dirname($destination));
    }

    /** @return resource|false */
    private static function createPrivate(string $path)
    {
        $mask = umask(0077);
        try {
            return @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }
    }

    private static function syncDirectory(string $directory): void
    {
        $handle = @fopen($directory, 'rb');
        if ($handle === false) {
            throw new ProtocolError('trust_state_write_failed');
        }

        try {
            if (!@fsync($handle)) {
                throw new ProtocolError('trust_state_write_failed');
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $value */
    private static function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProtocolError('invalid_trust_state');
        }
    }

    /** @return array<string, mixed> */
    private static function decode(string $bytes): array
    {
        try {
            $record = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProtocolError('invalid_trust_state');
        }

        if (!is_array($record)) {
            throw new ProtocolError('invalid_trust_state');
        }

        return $record;
    }
}
