<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\StrictJson;

final class WriterFence
{
    public function __construct(private readonly string $directory)
    {
        if ($directory === '' || $directory === '/' || !str_starts_with($directory, '/')
            || realpath($directory) !== $directory
        ) {
            throw new ModuleBootFailure('extension_gate_invalid');
        }
        for ($path = $directory; $path !== '/'; $path = dirname($path)) {
            $stat = @lstat($path);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || ($stat['mode'] & 0022) !== 0
                || (PHP_SAPI !== 'cli' && is_writable($path))
            ) {
                throw new ModuleBootFailure('extension_gate_unprotected');
            }
        }
    }

    public function lockPath(): string
    {
        return $this->path('operation.lock');
    }

    /** Null denotes open. Call while holding the installation file lock. */
    public function closedFor(): ?string
    {
        $path = $this->path('writers');
        $value = @file_get_contents($path, length: 42);
        if ($value === "open\n") {
            return null;
        }
        if (is_string($value) && preg_match('/\Aclosed ([a-f0-9]{32})\n\z/D', $value, $match) === 1) {
            return $match[1];
        }

        throw new ModuleBootFailure('extension_writer_fence_invalid');
    }

    /** Close under the exclusive installation lock using the operator identity. */
    public function close(string $operationId): void
    {
        if (PHP_SAPI !== 'cli' || preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1) {
            throw new ModuleBootFailure('extension_writer_fence_invalid');
        }
        $current = $this->closedFor();
        if ($current === $operationId) {
            return;
        }
        if ($current !== null) {
            throw new ModuleBootFailure('extension_operation_busy');
        }
        if ($this->restoreRecord($operationId, 'participation-authorized') !== null) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $this->publish('writers', "closed $operationId\n");
    }

    /** @return array{plan:string,checkpoint:string,backup:string}|null */
    public function recovery(string $operationId): ?array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1) {
            return null;
        }
        $quarantine = 'quarantine-' . $operationId;
        if (file_exists($this->directory . '/' . $quarantine) || is_link($this->directory . '/' . $quarantine)) {
            $this->path($quarantine);

            return null;
        }
        $file = 'recovery-' . $operationId . '.json';
        if (!file_exists($this->directory . '/' . $file) && !is_link($this->directory . '/' . $file)) {
            return null;
        }
        $contents = file_get_contents($this->path($file), length: 1024);
        $receipt = is_string($contents) ? json_decode($contents, true, 4, JSON_THROW_ON_ERROR) : null;
        if (!is_array($receipt) || count($receipt) !== 3 || !AssetRules::validDigest($receipt['plan'] ?? null)
            || !AssetRules::validDigest($receipt['checkpoint'] ?? null) || !AssetRules::validDigest($receipt['backup'] ?? null)
        ) {
            throw new ModuleBootFailure('extension_recovery_receipt_invalid');
        }

        return $receipt;
    }

    public function bindRecovery(string $id, string $plan, string $checkpoint, string $backup): void
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== $id || !AssetRules::validDigest($plan)
            || !AssetRules::validDigest($checkpoint) || !AssetRules::validDigest($backup)
        ) {
            throw new ModuleBootFailure('extension_recovery_receipt_invalid');
        }
        $quarantine = $this->directory . '/quarantine-' . $id;
        if (file_exists($quarantine) || is_link($quarantine)) {
            throw new ModuleBootFailure('extension_recovery_quarantined');
        }
        $receipt = compact('plan', 'checkpoint', 'backup');
        $existing = $this->recovery($id);
        if ($existing !== null && $existing !== $receipt) {
            throw new ModuleBootFailure('extension_recovery_receipt_conflict');
        }
        if ($existing === null) {
            $this->publish('recovery-' . $id . '.json', json_encode($receipt, JSON_THROW_ON_ERROR));
        }
    }

    public function stageTransition(string $bytes): string
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== null) {
            throw new ModuleBootFailure('extension_transition_stage_unavailable');
        }
        $description = DeploymentTransition::decode($bytes);
        $this->publishOnce('transition-' . $description->digest . '.json', $bytes);

        return $description->digest;
    }

    public function stagedTransition(string $digest): ?DeploymentTransition
    {
        if (!AssetRules::validDigest($digest)) {
            return null;
        }
        $bytes = $this->optionalBytes('transition-' . $digest . '.json', DeploymentTransition::MAX_BYTES);
        if ($bytes === null) {
            return null;
        }
        if (!hash_equals($digest, hash('sha256', $bytes))) {
            throw new ModuleBootFailure('extension_transition_digest_mismatch');
        }

        return DeploymentTransition::decode($bytes);
    }

    public function bindTransition(string $id, string $plan, string $digest): void
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== $id) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $backup = $this->recovery($id);
        $description = $this->stagedTransition($digest);
        if ($backup === null || !hash_equals($backup['plan'], $plan) || $description === null) {
            throw new ModuleBootFailure('extension_transition_binding_invalid');
        }
        $this->publishOnce(
            'bound-transition-' . $id . '.json',
            AssetRules::encode($description->binding($id, $plan, $backup['checkpoint'])),
        );
    }

    public function boundTransition(string $id, string $plan): ?DeploymentTransition
    {
        if (!DeploymentTransition::validOperationId($id)) {
            throw new ModuleBootFailure('extension_transition_binding_invalid');
        }
        $bytes = $this->optionalBytes('bound-transition-' . $id . '.json', 1024);
        if ($bytes === null) {
            return null;
        }
        $binding = StrictJson::decode($bytes, 4, associative: true);
        $backup = $this->recovery($id);
        $digest = $binding['description'] ?? null;
        $description = AssetRules::validDigest($digest) ? $this->stagedTransition($digest) : null;
        if ($this->closedFor() !== $id || $backup === null || !hash_equals($backup['plan'], $plan)
            || $description === null || $description->binding($id, $plan, $backup['checkpoint']) !== $binding
        ) {
            throw new ModuleBootFailure('extension_transition_binding_invalid');
        }

        return $description;
    }

    public function quarantine(string $operationId): void
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== $operationId) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $this->publish('quarantine-' . $operationId, "quarantined\n");
    }

    public function open(string $operationId): void
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== $operationId) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }

        if ($this->recovery($operationId) === null) {
            throw new ModuleBootFailure('extension_recovery_receipt_unavailable');
        }
        $this->publish('writers', "open\n");
    }

    /** @param array<string,mixed> $record */
    public function writeRestoreRecord(string $id, string $step, array $record): void
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== (in_array($step, ['observed', 'roll-forward-observed'], true) ? null : $id)) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $this->publishOnce($this->restoreFile($id, $step), AssetRules::encode($record), private: true);
    }

    /** @return array<string,mixed>|null */
    public function restoreRecord(string $id, string $step): ?array
    {
        if (PHP_SAPI !== 'cli') {
            throw new ModuleBootFailure('extension_operator_required');
        }
        $bytes = $this->optionalBytes($this->restoreFile($id, $step), 8_388_608, private: true);

        return $bytes === null ? null : StrictJson::decode($bytes, 24, associative: true);
    }

    public function openRestored(string $id): void
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== $id
            || $this->restoreRecord($id, 'authorized') === null || $this->restoreRecord($id, 'incident') === null
            || !is_file($this->directory . '/quarantine-' . $id)
        ) {
            throw new ModuleBootFailure('extension_restore_reopen_unverified');
        }
        $this->publish('writers', "open\n");
    }

    public function faqLedger(string $id): string
    {
        if (PHP_SAPI !== 'cli' || $this->closedFor() !== $id || !DeploymentTransition::validOperationId($id)) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $directory = $this->directory . '/faq-' . $id;
        if (!is_dir($directory) && !@mkdir($directory, 0700)) {
            throw new ModuleBootFailure('extension_faq_ledger_unavailable');
        }
        if (realpath($directory) !== $directory || (fileperms($directory) & 0077) !== 0) {
            throw new ModuleBootFailure('extension_faq_ledger_unavailable');
        }

        return $directory;
    }

    private function restoreFile(string $id, string $step): string
    {
        if (!DeploymentTransition::validOperationId($id) || !in_array($step, [
            'source', 'incident', 'authorized', 'observed', 'current', 'roll-forward-authorized', 'roll-forward-observed',
            'participation-source', 'participation-authorized',
        ], true)) {
            throw new ModuleBootFailure('extension_restore_record_invalid');
        }

        return "restore-$id-$step.json";
    }

    private function publish(string $destination, string $bytes, bool $private = false): void
    {
        $file = $this->directory . '/.pending-' . bin2hex(random_bytes(12));
        $handle = @fopen($file, 'xb');
        if ($handle === false) {
            throw new ModuleBootFailure('extension_writer_fence_unwritable');
        }
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)
                || !chmod($file, $private ? 0600 : 0644) || !rename($file, $this->directory . '/' . $destination)
            ) {
                throw new ModuleBootFailure('extension_writer_fence_unwritable');
            }
        } finally {
            fclose($handle);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function publishOnce(string $name, string $bytes, bool $private = false): void
    {
        if ($private && strlen($bytes) > 8_388_608) {
            throw new ModuleBootFailure('extension_restore_record_invalid');
        }
        $current = $this->optionalBytes($name, strlen($bytes), $private);
        if ($current === null) {
            $this->publish($name, $bytes, $private);
        } elseif (!hash_equals($current, $bytes)) {
            throw new ModuleBootFailure('extension_transition_binding_conflict');
        }
    }

    private function optionalBytes(string $name, int $limit, bool $private = false): ?string
    {
        $candidate = $this->directory . '/' . $name;
        if (!file_exists($candidate) && !is_link($candidate)) {
            return null;
        }
        $path = $this->path($name);
        if ($private && (fileperms($path) & 0077) !== 0) {
            throw new ModuleBootFailure('extension_restore_record_invalid');
        }
        $bytes = @file_get_contents($path, length: $limit + 1);
        if ($bytes === false || strlen($bytes) > $limit) {
            throw new ModuleBootFailure('extension_transition_manifest_invalid');
        }

        return $bytes;
    }

    private function path(string $name): string
    {
        $path = $this->directory . '/' . $name;
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1 || ($stat['mode'] & 0022) !== 0
            || (PHP_SAPI !== 'cli' && is_writable($path))
        ) {
            throw new ModuleBootFailure('extension_gate_unprotected');
        }

        return $path;
    }
}
