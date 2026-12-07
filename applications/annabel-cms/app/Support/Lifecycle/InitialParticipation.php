<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Assets\AssetHttpVerifier;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\AssetStore;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Distribution\Discovery\CliProfile;
use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Distribution\Participation\PolicySnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Database\Contracts\ConnectionInterface;

final readonly class InitialParticipation
{
    private const STEPS = ['participation_publish_intent', 'participation_published', 'participation_readiness', 'reopen_authorized', 'reopen_observed'];

    public function __construct(
        private ConnectionInterface $db,
        private OperationJournal $journal,
        private ModuleManager $modules,
        private ModuleInstallationRegistry $installations,
        private ThemeDeployment $themes,
    ) {
    }

    /** @return array<string,mixed> */
    public function plan(ModuleOperationLock $lock, ParticipationContext $context, CliProfile $profile, PolicySnapshot $policy, string $id): array
    {
        $this->requireSite($lock, $context, $profile, $id);
        if ($this->journal->active($context->site['id']) !== null || $this->journal->find($context->site['id'], $id) !== null) {
            throw new ModuleBootFailure('participation_operation_conflict');
        }
        $plan = $this->buildPlan($context, $profile, $policy, $id, $this->databaseState(), $this->databaseState($id));

        return $this->pins($plan) + ['database_state' => $plan->observations['sourceState']];
    }

    /** @return array<string,mixed> */
    public function provision(
        ModuleOperationLock $lock,
        ParticipationContext $context,
        CliProfile $profile,
        PolicySnapshot $policy,
        ProtectedTrustStore $trust,
        string $id,
        string $checkpointPath,
        string $backupPath,
    ): array {
        $this->requireSite($lock, $context, $profile, $id);
        $source = $lock->restoreRecord($id, 'participation-source');
        $row = $this->journal->find($context->site['id'], $id);
        if ($source === null && $row !== null) {
            throw new ModuleBootFailure('participation_operation_conflict');
        }
        $plan = $this->buildPlan(
            $context,
            $profile,
            $policy,
            $id,
            $source['database_state'] ?? $this->databaseState(),
            $source['continuity'] ?? $this->databaseState($id),
        );
        $checkpoint = $this->file($checkpointPath, $profile->operator, 4_096);
        $backup = $this->file($backupPath, $profile->operator)['sha256'];
        $manifest = StrictJson::decode($checkpoint['bytes'], 8, associative: true);
        $expected = [
            'operation' => $id,
            'fingerprint' => $plan->fingerprint(),
            'backup_sha256' => $backup,
            'database_state' => $plan->observations['sourceState'],
            'writers_stopped' => true,
            'restore_checked' => true,
        ];
        $recovery = ['plan' => $plan->fingerprint(), 'checkpoint' => $checkpoint['sha256'], 'backup' => $backup];
        if (!$this->equal($manifest, $expected) || $lock->recovery($id) !== $recovery
            || $plan->observations['continuity'] !== $this->databaseState($id)
        ) {
            throw new ModuleBootFailure('participation_matching_backup_required');
        }

        if ($row === null) {
            if ($this->journal->active($plan->installation) !== null || $this->databaseState() !== $expected['database_state']) {
                throw new ModuleBootFailure('participation_operation_conflict');
            }
            $context->authority->requireUnprovisioned($trust);
            $lock->writeRestoreRecord($id, 'participation-source', [
                'version' => 1, 'database_state' => $expected['database_state'],
                'continuity' => $plan->observations['continuity'], 'recovery' => $recovery,
            ]);
            $this->journal->prepare($plan, $id, 'uid:' . $profile->operator, $recovery['checkpoint'], $recovery['backup']);
            $row = $this->journal->find($plan->installation, $id);
        }
        $this->requireSource($lock, $plan, $id);
        $revision = $this->revision($row, $plan, $profile, $id, $recovery);
        $policyDigest = $plan->observations['policySha256'];
        if ($revision === 1) {
            $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Applying, self::STEPS[0], $policyDigest);
        }
        if ($revision === 2) {
            $context->authority->provisionInitial($policy, $lock, $trust);
            $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Applying, self::STEPS[1], $policyDigest);
        }
        $context->authority->confirmInitial($policy, $trust);

        return $this->pins($plan) + ['policyGeneration' => 1, 'revision' => $revision];
    }

    /** @return array<string,mixed> */
    public function finish(
        ModuleOperationLock $lock,
        ParticipationContext $context,
        CliProfile $profile,
        PolicySnapshot $policy,
        ProtectedTrustStore $trust,
        string $id,
        string $readinessPath,
        ?string $ca,
    ): array {
        $closed = $this->requireSite($lock, $context, $profile, $id, allowOpen: true);
        $source = $lock->restoreRecord($id, 'participation-source');
        $plan = $this->buildPlan($context, $profile, $policy, $id, $source['database_state'] ?? null, $source['continuity'] ?? null);
        $recovery = $this->requireSource($lock, $plan, $id);
        $row = $this->journal->find($plan->installation, $id);
        $revision = $this->revision($row, $plan, $profile, $id, $recovery);
        $pins = $this->pins($plan);
        $expected = $pins + ['public' => 200, 'admin' => 200, 'setup' => 404, 'ordinary' => 503];
        $readiness = StrictJson::decode($this->file($readinessPath, $profile->operator, 4_096)['bytes'], 8, associative: true);
        if (!$this->equal($readiness, $expected) || $revision < 3) {
            throw new ModuleBootFailure('participation_readiness_mismatch');
        }
        $proof = hash('sha256', AssetRules::encode([$expected, $recovery]));
        $authorization = ['proof' => $proof];
        $record = $lock->restoreRecord($id, 'participation-authorized');
        $receipts = json_decode($row['receipts'], true, 8, JSON_THROW_ON_ERROR);
        if (($record !== null && $record !== $authorization) || ($revision >= 5 && $record !== $authorization)) {
            throw new ModuleBootFailure('participation_reopen_uncertain');
        }
        foreach (array_slice($receipts, 2) as $receipt) {
            if ($receipt['evidence'] !== $proof) {
                throw new ModuleBootFailure('participation_reopen_uncertain');
            }
        }
        if ($closed === null) {
            // Observation repair is forward-only. Ordinary writers may already have committed changes.
            if ($revision < 5) {
                throw new ModuleBootFailure('participation_reopen_uncertain');
            }
            if ($revision === 5) {
                $context->authority->confirmInitial($policy, $trust);
                $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Completed, self::STEPS[4], $proof);
            }

            return $pins + ['phase' => OperationPhase::Completed->value, 'revision' => $revision];
        }
        if ($revision === 6 || $plan->observations['continuity'] !== $this->databaseState($id)) {
            throw new ModuleBootFailure('participation_source_changed');
        }
        $context->authority->confirmInitial($policy, $trust);
        $this->verifyDeployment($pins['generation'], $pins['registry'], $ca);
        if ($revision === 3) {
            $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Verified, self::STEPS[2], $proof);
        }
        $lock->writeRestoreRecord($id, 'participation-authorized', $authorization);
        if ($revision === 4) {
            $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Verified, self::STEPS[3], $proof);
        }
        $lock->reopenWriters($id);
        if ($lock->writersClosedFor() !== null) {
            throw new ModuleBootFailure('participation_reopen_uncertain');
        }
        $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Completed, self::STEPS[4], $proof);

        return $pins + ['phase' => OperationPhase::Completed->value, 'revision' => $revision];
    }

    private function requireSite(ModuleOperationLock $lock, ParticipationContext $context, CliProfile $profile, string $id, bool $allowOpen = false): ?string
    {
        $closed = $lock->writersClosedFor();
        if (!DeploymentTransition::validOperationId($id) || !$lock->exclusive || !$lock->hasInstallationFence()
            || ($closed !== $id && (!$allowOpen || $closed !== null))
            || !function_exists('posix_geteuid') || posix_geteuid() !== $profile->operator
            || !InstallationJournal::matchesRuntime($context->site, $this->db)
        ) {
            throw new ModuleBootFailure('participation_lifecycle_unconfirmed');
        }

        return $closed;
    }

    private function buildPlan(ParticipationContext $context, CliProfile $profile, PolicySnapshot $policy, string $id, mixed $source, mixed $continuity): OperationPlan
    {
        $generation = env('CMS_ASSET_GENERATION');
        $registry = env('CMS_COMPONENT_REGISTRY_SHA256');
        if (!AssetRules::validDigest($generation) || !AssetRules::validDigest($registry)
            || !AssetRules::validDigest($source) || !AssetRules::validDigest($continuity)
        ) {
            throw new ModuleBootFailure('participation_source_unconfirmed');
        }
        $binding = hash('sha256', (new EnvelopeCodec())->encode((object) [
            'profile' => $profile->body, 'operator' => $profile->operator,
            'lifecycle' => env('CMS_EXTENSION_LIFECYCLE_DIR'), 'anchor' => env('CMS_DISTRIBUTION_ANCHOR_DIR'),
        ]));

        return new OperationPlan(
            $context->site['id'],
            DeploymentSnapshot::database($context->site),
            $policy->body->scope->qualification->releaseSha256,
            'participation',
            $context->profile,
            'provision',
            null,
            null,
            [
                'operation' => $id, 'binding' => $binding, 'sourceState' => $source, 'continuity' => $continuity,
                'generation' => $generation, 'registry' => $registry, 'policySha256' => hash('sha256', $policy->bytes),
            ],
            [],
        );
    }

    /** @return array{plan:string,checkpoint:string,backup:string} */
    private function requireSource(ModuleOperationLock $lock, OperationPlan $plan, string $id): array
    {
        $source = $lock->restoreRecord($id, 'participation-source');
        $recovery = $lock->recovery($id);
        if ($recovery === null || $recovery['plan'] !== $plan->fingerprint() || $source !== [
            'version' => 1, 'database_state' => $plan->observations['sourceState'],
            'continuity' => $plan->observations['continuity'], 'recovery' => $recovery,
        ]) {
            throw new ModuleBootFailure('participation_matching_backup_required');
        }

        return $recovery;
    }

    /** @param array<string,mixed>|null $row
     * @param array{plan:string,checkpoint:string,backup:string} $recovery
     */
    private function revision(?array $row, OperationPlan $plan, CliProfile $profile, string $id, array $recovery): int
    {
        $revision = (int) ($row['revision'] ?? 0);
        $phases = [1 => 'prepared', 2 => 'applying', 3 => 'applying', 4 => 'verified', 5 => 'verified', 6 => 'completed'];
        if ($row === null || !isset($phases[$revision]) || $row['phase'] !== $phases[$revision]
            || $row['installation_id'] !== $plan->installation || $row['active_installation_id'] !== ($revision === 6 ? null : $plan->installation)
            || $row['operation_id'] !== $id || $row['correlation_id'] !== $id
            || $row['extension_kind'] !== $plan->kind || $row['extension_id'] !== $plan->extension || $row['operation'] !== $plan->action
            || $row['actor_id'] !== 'uid:' . $profile->operator || $row['actor_authority'] !== 'deployment_operator'
            || $row['fingerprint'] !== $plan->fingerprint() || $row['recovery_point'] !== $recovery['checkpoint']
            || $row['backup_reference'] !== $recovery['backup'] || $row['failure_category'] !== null
            || json_decode($row['plan'], true, 16, JSON_THROW_ON_ERROR) !== $plan->preview()
        ) {
            throw new ModuleBootFailure('participation_operation_conflict');
        }
        $receipts = json_decode($row['receipts'] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
        if (array_column($receipts, 'step') !== array_slice(self::STEPS, 0, $revision - 1)) {
            throw new ModuleBootFailure('participation_operation_conflict');
        }
        foreach (array_slice($receipts, 0, 2) as $receipt) {
            if ($receipt['evidence'] !== $plan->observations['policySha256']) {
                throw new ModuleBootFailure('participation_operation_conflict');
            }
        }

        return $revision;
    }

    /** @return array{id: string, installation: string, fingerprint: string, release: string, generation: string, registry: string, policySha256: string} */
    private function pins(OperationPlan $plan): array
    {
        return [
            'id' => $plan->observations['operation'], 'installation' => $plan->installation, 'fingerprint' => $plan->fingerprint(),
            'release' => $plan->release, 'generation' => $plan->observations['generation'], 'registry' => $plan->observations['registry'],
            'policySha256' => $plan->observations['policySha256'],
        ];
    }

    private function verifyDeployment(string $generation, string $registryDigest, ?string $ca): void
    {
        $store = new AssetStore((string) env('CMS_ASSET_STORE'));
        $metadata = $store->verifyActive($generation);
        $store->catalogue($generation, AssetScope::Public);
        $selection = (new ThemeState())->active();
        if ($selection['asset_generation'] !== $generation) {
            throw new ModuleBootFailure('participation_theme_unready');
        }
        $this->themes->target($this->themes->snapshot(), $selection['theme_id'], $selection['artifact_version'], $selection['artifact_digest']);
        $registry = ComponentRegistry::load(base_path(), $generation, $registryDigest, $this->modules->eligible($this->installations->snapshot())->modules);
        DeploymentSnapshot::pages($registry);
        $age = env('CMS_ASSET_STATIC_MAX_AGE');
        if ($age !== null && (!is_string($age) || !ctype_digit($age) || strlen($age) > 9)) {
            throw new ModuleBootFailure('extension_asset_cache_age_invalid');
        }
        AssetHttpVerifier::verify((string) env('CMS_ORIGIN'), $generation, $metadata['files'], $ca, (int) ($age ?? 31_536_000));
    }

    private function databaseState(?string $operation = null): string
    {
        return RecoveryDatabaseState::fingerprint($this->db->getPdo(), $operation);
    }

    /** @return array{bytes:string,sha256:string} */
    private function file(string $path, int $operator, ?int $limit = null): array
    {
        new AuthorityFiles(dirname($path), $operator);
        $stat = PackageFiles::file($path);
        if ($stat['uid'] !== $operator || ($stat['mode'] & 0077) !== 0 || $stat['size'] < 1
            || ($limit !== null && $stat['size'] > $limit)
        ) {
            throw new ModuleBootFailure('participation_evidence_unprotected');
        }
        $file = PackageFiles::open($path, $stat);
        try {
            $bytes = '';
            $sha256 = PackageFiles::transfer($file, $stat['size'], $limit === null ? null : static function (string $chunk) use (&$bytes): void {
                $bytes .= $chunk;
            });
            PackageFiles::eof($file);
            PackageFiles::unchanged($file, $path, $stat);

            return ['bytes' => $bytes, 'sha256' => $sha256];
        } finally {
            fclose($file);
        }
    }

    /** @param array<string,mixed> $expected */
    private function equal(mixed $actual, array $expected): bool
    {
        if (!is_array($actual)) {
            return false;
        }
        ksort($actual);
        ksort($expected);

        return $actual === $expected;
    }
}
