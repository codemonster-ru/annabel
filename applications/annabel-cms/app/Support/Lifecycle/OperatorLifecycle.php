<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Assets\AssetStore;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRows;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeReconciler;
use Codemonster\Cms\Support\Themes\ThemeState;

final class OperatorLifecycle
{
    public function __construct(
        private readonly OperationJournal $journal,
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ThemeDeployment $themes,
    ) {
    }

    public function stage(ModuleOperationLock $lock, string $bytes, ?string $ca, ?string $faqSource = null): string
    {
        $lock->requireWritersOpen();
        $transition = DeploymentTransition::decode($bytes);
        $pins = $transition->description();
        $installed = (new InstallationState(base_path('storage/app/setup/installed.json')))->data();
        if (($installed['phase'] ?? null) !== 'installed' || ($installed['legacy'] ?? false)
            || $pins['installation'] !== $installed['id'] || $pins['database'] !== DeploymentSnapshot::database($installed)
            || $pins['source']['theme']['id'] !== $pins['target']['theme']['id']
            || ($pins['component'] === 'reference_faq_v1_v2') !== ($faqSource !== null)
        ) {
            throw new ModuleBootFailure('extension_transition_stage_unavailable');
        }
        ParticipationContext::transition(base_path(), $transition);
        app(TransitionTarget::class)->staged($transition, $ca);
        if ($faqSource !== null) {
            $inventory = ReferenceFaqTransition::migration($transition, $faqSource, '')->inventory();
            if ($inventory['sourceInventory'] !== $pins['source']['pages'] || $inventory['targetInventory'] !== $pins['target']['pages']) {
                throw new ModuleBootFailure('extension_faq_page_inventory_changed');
            }
        }

        return $lock->stageTransition($bytes);
    }

    public function verifyAssets(string $id, int $revision, ?string $ca): void
    {
        $attempt = TransitionAttempt::require($this->journal, $this->modules, $id, $revision, ['schema_installed_disabled', 'pages_transformed']);
        $step = $attempt->manifest->description()['component'] === 'compatible' ? 'schema_installed_disabled' : 'pages_transformed';
        if ($attempt->checkpoint !== $step) {
            throw new ModuleBootFailure('extension_transition_checkpoint_conflict');
        }
        app(TransitionTarget::class)->assets($attempt->manifest, $ca);
        $attempt->observe($this->journal, 'asset_activation');
    }

    public function transformFaq(ModuleOperationLock $lock, string $id, int $revision, string $source): void
    {
        $attempt = TransitionAttempt::require($this->journal, $this->modules, $id, $revision, 'schema_installed_disabled');
        if ($attempt->manifest->description()['component'] !== 'reference_faq_v1_v2') {
            throw new ModuleBootFailure('extension_transition_checkpoint_conflict');
        }
        $ledger = $lock->faqLedger($id);
        $migration = ReferenceFaqTransition::migration($attempt->manifest, $source, $ledger);
        $pins = $attempt->manifest->description();
        $inventory = $migration->inventory(resume: true);
        if ($inventory['sourceInventory'] !== $pins['source']['pages'] || $inventory['targetInventory'] !== $pins['target']['pages']) {
            throw new ModuleBootFailure('extension_faq_page_inventory_changed');
        }
        $migration->run('apply');
        if (DeploymentSnapshot::pages() !== $pins['target']['pages']) {
            throw new ModuleBootFailure('extension_faq_page_inventory_changed');
        }
        $attempt->observe($this->journal, 'pages_transformed');
    }

    public function reconcileTheme(string $id, int $revision): void
    {
        $attempt = TransitionAttempt::require($this->journal, $this->modules, $id, $revision, 'asset_activation');
        $pins = $attempt->manifest->description();
        app(ThemeReconciler::class)->reconcile(
            static function (array $source) use ($pins): void {
                if ($source['asset_generation'] !== $pins['source']['assets']
                    || DeploymentSnapshot::theme($source) != $pins['source']['theme']
                ) {
                    throw new ModuleBootFailure('extension_source_theme_state_changed');
                }
            },
            function (array $target) use ($attempt, $pins): void {
                if ($target['asset_generation'] !== $pins['target']['assets']
                    || DeploymentSnapshot::theme($target) != $pins['target']['theme']
                ) {
                    throw new ModuleBootFailure('extension_target_theme_state_invalid');
                }
                $attempt->observe($this->journal, 'theme_reconciled');
            },
            $id,
            $attempt,
        );
    }

    public function verifyDisabledOwner(string $id, int $revision): void
    {
        $attempt = TransitionAttempt::require($this->journal, $this->modules, $id, $revision, 'theme_reconciled');
        if ($attempt->manifest->description()['target']['owner']['enabled']) {
            throw new ModuleBootFailure('extension_target_enable_required');
        }
        app(TransitionTarget::class)->installed($attempt->manifest);
        $attempt->observe($this->journal, 'target_owner_verified');
    }

    /** @param array<string,mixed> $readiness */
    public function finishTransition(ModuleOperationLock $lock, string $id, int $revision, array $readiness, ?string $ca): void
    {
        $state = (new InstallationState(base_path('storage/app/setup/installed.json')))->data();
        $row = $this->journal->find($state['id'], $id);
        $verified = ($row['phase'] ?? null) === OperationPhase::Verified->value;
        $attempt = TransitionAttempt::require(
            $this->journal,
            $this->modules,
            $id,
            $revision,
            $verified ? 'target_readiness' : 'target_owner_verified',
            $verified ? OperationPhase::Verified : OperationPhase::Applying,
        );
        $pins = $attempt->manifest->description()['target'];
        $expect = [
            'id' => $id,
            'installation' => $attempt->row['installation_id'],
            'fingerprint' => $attempt->row['fingerprint'],
            'manifest' => $attempt->manifest->digest,
            'release' => $pins['release'],
            'generation' => $pins['assets'],
            'registry' => $pins['registry'],
            'public' => 200,
            'admin' => 200,
            'setup' => 404,
        ];
        ksort($readiness);
        ksort($expect);
        if ($readiness !== $expect) {
            throw new ModuleBootFailure('extension_readiness_identity_mismatch');
        }
        $target = app(TransitionTarget::class);
        $target->assets($attempt->manifest, $ca);
        $target->installed($attempt->manifest);
        $installation = $attempt->row['installation_id'];
        $evidence = hash('sha256', AssetRules::encode($expect));
        if (!$verified) {
            $this->journal->record($installation, $id, $revision++, OperationPhase::Verified, 'target_readiness', $evidence);
        }
        $this->journal->record($installation, $id, $revision++, OperationPhase::Verified, 'reopen_authorized', $evidence);
        $lock->reopenWriters($id);
        if ($lock->writersClosedFor() !== null) {
            throw new ModuleBootFailure('extension_reopen_unverified');
        }
        $this->journal->record($installation, $id, $revision, OperationPhase::Completed, 'reopen_observed');
    }

    /** @param array<string,mixed> $readiness */
    public function resolve(ModuleOperationLock $lock, string $id, array $readiness, bool $abort = false): void
    {
        $installed = (new InstallationState(base_path('storage/app/setup/installed.json')))->data();
        if (($installed['phase'] ?? null) !== 'installed' || ($installed['legacy'] ?? false)
            || !$lock->exclusive || $lock->writersClosedFor() !== $id
        ) {
            throw new ModuleBootFailure('extension_writer_fence_conflict');
        }
        $installation = $installed['id'];
        $row = $this->journal->find($installation, $id);
        $allowed = $abort ? ['prepared', 'recovery_required'] : ['applying', 'verified'];
        if ($row === null || !in_array($row['phase'], $allowed, true)
            || $row['extension_kind'] !== 'module' || !is_string($row['backup_reference'])
            || !is_string($row['recovery_point'])
        ) {
            throw new ModuleBootFailure('extension_operation_not_ready');
        }
        $plan = json_decode($row['plan'], true, 16, JSON_THROW_ON_ERROR);
        if (!$abort && isset($plan['observations']['manifest'])) {
            throw new ModuleBootFailure('extension_transition_requires_target_readiness');
        }
        $receipts = $row['receipts'] === null ? [] : json_decode($row['receipts'], true, 8, JSON_THROW_ON_ERROR);
        $steps = array_column($receipts, 'step');
        if (in_array('reopen_authorized', $steps, true) || in_array('abort_reopen_authorized', $steps, true)) {
            $this->journal->record(
                $installation,
                $id,
                (int) $row['revision'],
                OperationPhase::RecoveryRequired,
                'reopen_uncertain',
                failureCategory: 'live_writes_possible',
            );
            throw new ModuleBootFailure('extension_reopen_outcome_uncertain');
        }
        $record = $this->installations->snapshot()[$row['extension_id']] ?? null;
        if ($abort) {
            $source = $plan['source'];
            if (array_diff($steps, ['operator_review']) !== []
                || ($record['artifact_digest'] ?? null) !== ($source['digest'] ?? null)
                || ($record['installed_version'] ?? null) !== ($source['version'] ?? null)
                || ($record['is_enabled'] ?? null) !== $plan['observations']['enabled']
            ) {
                throw new ModuleBootFailure('extension_source_mutation_uncertain');
            }
        } else {
            $target = $plan['target'];
            $module = $this->modules->verified($row['extension_id'], $target['digest']);
            if (($record['artifact_digest'] ?? null) !== $target['digest']
                || $module?->version !== $target['version'] || $record['installed_version'] !== $module->version
                || $record['is_enabled'] || !in_array('schema_installed_disabled', $steps, true)
                || $this->installations->schemaIssues([$module->name => $module]) !== []
            ) {
                throw new ModuleBootFailure('extension_schema_not_ready');
            }
        }
        $generation = env('CMS_ASSET_GENERATION');
        $registryDigest = env('CMS_COMPONENT_REGISTRY_SHA256');
        $release = env('CMS_EXTENSION_RELEASE_SHA256');
        $backup = $lock->recovery($id);
        $expected = [
            'id' => $id,
            'installation' => $installation,
            'fingerprint' => $row['fingerprint'],
            'release' => $release,
            'generation' => $generation,
            'registry' => $registryDigest,
            'public' => 200,
            'admin' => 200,
            'setup' => 404,
        ];
        $sortedReadiness = $readiness;
        ksort($sortedReadiness);
        $sortedExpected = $expected;
        ksort($sortedExpected);
        if (!AssetRules::validDigest($generation) || !AssetRules::validDigest($registryDigest)
            || !AssetRules::validDigest($release) || $release !== $plan['release']
            || $backup === null || $backup['plan'] !== $row['fingerprint'] || $backup['backup'] !== $row['backup_reference']
            || $backup['checkpoint'] !== $row['recovery_point']
            || $generation !== $plan['observations']['assetGeneration']
            || $registryDigest !== $plan['observations']['componentRegistry']
            || $sortedExpected !== $sortedReadiness
        ) {
            throw new ModuleBootFailure('extension_readiness_identity_mismatch');
        }
        $store = new AssetStore((string) env('CMS_ASSET_STORE'));
        $store->verify($generation);
        $catalogue = $store->catalogue($generation, AssetScope::Public);
        $deployment = $this->themes->snapshot();
        $selection = (new ThemeState())->active();
        if ($selection['asset_generation'] !== $catalogue->generation) {
            throw new ModuleBootFailure('extension_theme_not_ready');
        }
        $this->themes->target($deployment, $selection['theme_id'], $selection['artifact_version'], $selection['artifact_digest']);
        $registry = ComponentRegistry::load(
            base_path(),
            $catalogue->generation,
            $registryDigest,
            $this->modules->eligible($this->installations->snapshot())->modules,
        );
        foreach (ComponentRows::allStructured() as $page) {
            ComponentDocument::persisted($page['content_document'], $page['content'], $registry);
        }

        $revision = (int) $row['revision'];
        $evidence = hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR));
        if ($abort) {
            $this->journal->record($installation, $id, $revision++, OperationPhase::RecoveryRequired, 'abort_reopen_authorized', $evidence);
        } else {
            $this->journal->record($installation, $id, $revision++, OperationPhase::Verified, 'readiness_verified', $evidence);
            $this->journal->record($installation, $id, $revision++, OperationPhase::Verified, 'reopen_authorized', $evidence);
        }
        $lock->reopenWriters($id);
        if ($lock->writersClosedFor() !== null) {
            throw new ModuleBootFailure('extension_reopen_unverified');
        }
        $this->journal->record(
            $installation,
            $id,
            $revision,
            $abort ? OperationPhase::Aborted : OperationPhase::Completed,
            'reopen_observed',
        );
    }
}
