<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use Codemonster\Annabel\Http\Exceptions\HttpException;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Services\AccessAdministration;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\Services\ModuleActivationManager;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Modules\Core\Services\ModuleInstaller;
use Codemonster\Cms\Modules\Core\Services\ModuleSchemaTransition;
use Codemonster\Cms\Modules\Core\Services\ModuleUpdater;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRows;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Cms\Support\Themes\ThemeAdministration;
use Codemonster\Cms\Support\Themes\ThemeAuthority;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Database\Contracts\ConnectionInterface;
use Psr\Clock\ClockInterface;

final class ExtensionLifecycleCoordinator
{
    private const SHORT = ['enable', 'disable', 'uninstall'];
    private const STATUS_HISTORY_LIMIT = 64;

    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleInstallationRegistry $installations,
        private readonly ModuleInstaller $installer,
        private readonly ModuleUpdater $updater,
        private readonly ModuleActivationManager $activation,
        private readonly AccessAdministration $access,
        private readonly OperationJournal $journal,
        private readonly ConnectionInterface $db,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function configured(): bool
    {
        return env('CMS_EXTENSION_LIFECYCLE_DIR') !== null;
    }

    /** @return array<string,mixed> */
    public function previewModule(AuthenticatedUser $actor, string $module, string $action, ?string $digest, ?string $manifest = null): array
    {
        $transition = $manifest === null ? null : $this->modules->stagedTransition($manifest);
        if ($manifest !== null && $transition === null) {
            $this->conflict('extension_transition_not_staged');
        }
        $plan = $this->modulePlan($actor, $module, $action, $digest, $transition);

        return ['plan' => $plan->preview(), 'fingerprint' => $plan->fingerprint(), 'confirmation' => $plan->blockers === []
            ? $this->confirmation()->issue($plan, (string) $actor->id) : null];
    }

    /** @return array<string,mixed> */
    public function applyModule(
        AuthenticatedUser $actor,
        string $module,
        string $action,
        bool $restoreGrants,
        #[\SensitiveParameter] string $token,
    ): array {
        if (!$this->modules->hasExclusiveLock() || !in_array($action, self::SHORT, true)) {
            $this->conflict('extension_maintenance_required');
        }
        $this->access->previewModuleChange($actor, $module);
        $installation = $this->installation()['id'];
        $confirmation = $this->confirmation();
        $claims = $confirmation->authenticate($installation, (string) $actor->id, $token);
        if ($claims === null) {
            $this->conflict('extension_plan_stale');
        }
        $operationId = $claims['operationId'];
        $existing = $this->journal->find($installation, $operationId);
        if ($existing !== null) {
            if ($existing['operation'] !== $action || $existing['extension_id'] !== $module
                || (string) $existing['actor_id'] !== (string) $actor->id || !hash_equals($existing['fingerprint'], $claims['fingerprint'])
            ) {
                $this->conflict('extension_plan_stale');
            }

            return self::outcome($existing);
        }

        $plan = $this->modulePlan($actor, $module, $action, null);
        if ($confirmation->verify($plan, (string) $actor->id, $token) !== $operationId
            || ($action === 'enable' && $plan->observations['grants']['count'] > 0 && !$restoreGrants)
        ) {
            $this->conflict('extension_plan_stale');
        }
        if ($this->db->getPdo() !== db()->getPdo()) {
            throw new PublicHttpException(503, 'The operation journal is unavailable.');
        }

        $this->access->changeModuleState($actor, $module, $action, $restoreGrants, function () use ($actor, $plan, $operationId, $module, $action): void {
            if ($this->access->previewModuleChange($actor, $module) !== $plan->observations['grants']) {
                $this->conflict('extension_plan_stale');
            }
            $this->requireParticipation($plan);
            $this->journal->prepare($plan, $operationId, (string) $actor->id);
            $this->journal->record($plan->installation, $operationId, 1, OperationPhase::Applying, 'domain_mutation');
            match ($action) {
                'enable' => $this->activation->enable($module),
                'disable' => $this->activation->disable($module),
                'uninstall' => $this->installer->uninstall($module),
            };
            $this->journal->record($plan->installation, $operationId, 2, OperationPhase::Verified, 'domain_verified');
            $this->journal->record($plan->installation, $operationId, 3, OperationPhase::Completed, 'domain_completed');
        }, correlation: $operationId);

        return $this->status($actor, $operationId);
    }

    /** @return array<string,mixed> */
    public function applySchema(
        AuthenticatedUser $actor,
        string $module,
        string $action,
        string $digest,
        #[\SensitiveParameter] string $token,
    ): array {
        if (!$this->modules->hasExclusiveLock() || !in_array($action, ['install', 'update'], true)) {
            $this->conflict('extension_operation_busy');
        }
        $this->access->previewModuleChange($actor, $module);
        $site = $this->installation();
        $confirmation = $this->confirmation();
        $claims = $confirmation->authenticate($site['id'], (string) $actor->id, $token);
        if ($claims === null) {
            $this->conflict('extension_plan_stale');
        }
        $id = $claims['operationId'];
        $existing = $this->journal->find($site['id'], $id);
        if ($existing !== null) {
            $preview = json_decode($existing['plan'], true, 16, JSON_THROW_ON_ERROR);
            if ($existing['operation'] !== $action || $existing['extension_id'] !== $module
                || (string) $existing['actor_id'] !== (string) $actor->id
                || ($preview['target']['digest'] ?? null) !== $digest
                || !hash_equals($existing['fingerprint'], $claims['fingerprint'])
            ) {
                $this->conflict('extension_plan_stale');
            }

            return self::outcome($existing);
        }

        $transition = $this->modules->boundTransition($id, $claims['fingerprint']);
        $plan = $this->modulePlan($actor, $module, $action, $digest, $transition);
        if ($confirmation->verify($plan, (string) $actor->id, $token) !== $id) {
            $this->conflict('extension_plan_stale');
        }
        $receipt = $this->modules->recoveryReceipt($id);
        if ($this->modules->writersClosedFor() !== $id || $receipt === null
            || !hash_equals($plan->fingerprint(), $receipt['plan'])
        ) {
            $this->conflict('extension_recovery_point_required');
        }
        if ($this->db->getPdo() !== db()->getPdo() || $this->db->getPdo()->inTransaction()) {
            throw new PublicHttpException(503, 'The operation journal is unavailable.');
        }

        $this->journal->prepare($plan, $id, (string) $actor->id, $receipt['checkpoint'], $receipt['backup']);
        $revision = 1;
        $checkpoint = function (string $step, ?string $evidence) use ($plan, $id, &$revision): void {
            $this->journal->record($plan->installation, $id, $revision++, OperationPhase::Applying, $step, $evidence);
        };
        $authorize = function (ModuleDefinition $target, ConnectionInterface $connection, \Closure $prepare) use ($actor, $plan, $id, $action, $checkpoint, $transition): void {
            $this->access->authorizeModuleSchemaChange($actor, $target, $action, $connection, function () use ($actor, $plan, $prepare, $checkpoint, $transition): void {
                if ($this->access->previewModuleChange($actor, $plan->extension) !== $plan->observations['grants']) {
                    $this->conflict('extension_plan_stale');
                }
                $this->requireParticipation($plan);
                if ($transition !== null) {
                    ParticipationContext::transition(base_path(), $transition);
                    $checkpoint('target_staging_verified', $transition->digest);
                }
                $checkpoint('s1_s3_prepare', $plan->target['digest'] ?? null);
                $prepare();
            }, correlation: $id);
        };
        try {
            if ($action === 'install') {
                $this->installer->install($module, $authorize, $digest, $checkpoint);
            } else {
                $this->updater->update($module, $authorize, $digest, $checkpoint, $transition);
            }
        } catch (\Throwable $error) {
            $reason = in_array($error->getMessage(), [
                'module_schema_lock_lost', 'module_schema_busy', 'module_migration_identity_conflict',
                'module_migration_bytes_changed', 'module_migration_history_missing', 'extension_checkpoint_conflict',
                'participation_stale', 'participation_target_unknown', 'participation_unavailable', 'entitlement_required', 'distribution_withdrawn',
                'entitlement_release_ineligible', 'clock_discrepancy', 'document_expired', 'document_not_yet_valid',
                'license_installation_unconfirmed',
            ], true) ? $error->getMessage() : 'schema_step_incomplete';
            error_log(sprintf('Annabel lifecycle %s %s %s:%d', $id, $reason, basename($error->getFile()), $error->getLine()));
            $outcome = $this->journal->find($plan->installation, $id);
            if ($outcome !== null) {
                $this->journal->record(
                    $plan->installation,
                    $id,
                    (int) $outcome['revision'],
                    OperationPhase::RecoveryRequired,
                    'operator_review',
                    failureCategory: $reason,
                );
            }
        }

        return $this->status($actor, $id);
    }

    /** @return array<string,mixed> */
    public function enableTransition(AuthenticatedUser $actor, string $name, string $id, int $revision, bool $restoreGrants): array
    {
        $this->access->previewModuleChange($actor, $name);
        try {
            $attempt = TransitionAttempt::require($this->journal, $this->modules, $id, $revision, 'theme_reconciled');
            $description = $attempt->manifest->description();
            if ($description['module'] !== $name || (string) $attempt->row['actor_id'] !== (string) $actor->id
                || !$description['target']['owner']['enabled'] || $this->db->getPdo() !== db()->getPdo()
            ) {
                $this->conflict('extension_transition_checkpoint_conflict');
            }
            $target = app(TransitionTarget::class);
            $target->installed($attempt->manifest, beforeEnable: true);
            $this->access->changeModuleState($actor, $name, 'enable', $restoreGrants, function () use ($name, $attempt, $target): void {
                $this->activation->enable($name, $attempt);
                $target->installed($attempt->manifest);
                $attempt->observe($this->journal, 'target_owner_verified');
            }, correlation: $id);
        } catch (ModuleBootFailure $error) {
            $this->conflict($error->getMessage());
        }

        return $this->status($actor, $id);
    }

    /** @param array{id:string,version:string,digest:string,generation:string} $target
     * @return array<string,mixed>
     */
    public function previewTheme(array $target): array
    {
        $actor = app(ThemeAuthority::class)->actor('themes.activate', confirm: true);
        $plan = $this->themePlan($target);

        return ['plan' => $plan->preview(), 'confirmation' => $plan->blockers === []
            ? $this->confirmation()->issue($plan, (string) $actor->id) : null];
    }

    /** @param array{id:string,version:string,digest:string,generation:string} $target
     * @return array<string,mixed>
     */
    public function applyTheme(
        array $target,
        int $revision,
        int $settingsRevision,
        #[\SensitiveParameter] string $token,
    ): array {
        if (!$this->modules->hasExclusiveLock()) {
            $this->conflict('extension_operation_busy');
        }
        $actor = app(ThemeAuthority::class)->actor('themes.activate', confirm: true);
        $site = $this->installation();
        $confirmation = $this->confirmation();
        $claims = $confirmation->authenticate($site['id'], (string) $actor->id, $token);
        if ($claims === null) {
            $this->conflict('extension_plan_stale');
        }
        $operationId = $claims['operationId'];
        $existing = $this->journal->find($site['id'], $operationId);
        if ($existing !== null) {
            $preview = json_decode($existing['plan'], true, 16, JSON_THROW_ON_ERROR);
            if ($existing['extension_kind'] !== 'theme' || $existing['extension_id'] !== $target['id']
                || (string) $existing['actor_id'] !== (string) $actor->id
                || !hash_equals($existing['fingerprint'], $claims['fingerprint'])
                || ($preview['target']['version'] ?? null) !== $target['version']
                || ($preview['target']['digest'] ?? null) !== $target['digest']
                || ($preview['observations']['assetGeneration'] ?? null) !== $target['generation']
            ) {
                $this->conflict('extension_plan_stale');
            }

            return self::outcome($existing);
        }

        $plan = $this->themePlan($target);
        if ($confirmation->verify($plan, (string) $actor->id, $token) !== $operationId
            || $plan->observations['activationRevision'] !== $revision
            || $plan->observations['settingsRevision'] !== $settingsRevision
        ) {
            $this->conflict('extension_plan_stale');
        }
        if ($this->db->getPdo() !== db()->getPdo()) {
            throw new PublicHttpException(503, 'The operation journal is unavailable.');
        }

        app(ThemeAdministration::class)->write(
            'activate',
            $target,
            $revision,
            $settingsRevision,
            beforeTransition: function () use ($plan, $operationId, $actor): void {
                $this->requireParticipation($plan);
                $this->journal->prepare($plan, $operationId, (string) $actor->id);
                $this->journal->record($plan->installation, $operationId, 1, OperationPhase::Applying, 'domain_mutation');
            },
            afterTransition: function () use ($plan, $operationId): void {
                $this->journal->record($plan->installation, $operationId, 2, OperationPhase::Verified, 'domain_verified');
                $this->journal->record($plan->installation, $operationId, 3, OperationPhase::Completed, 'domain_completed');
            },
            correlation: $operationId,
        );
        $outcome = $this->journal->find($site['id'], $operationId);

        return $outcome === null ? throw new PublicHttpException(503, 'Theme journal outcome is unavailable.') : self::outcome($outcome);
    }

    /** @param array{id:string,version:string,digest:string,generation:string} $target */
    private function themePlan(array $target): OperationPlan
    {
        $site = $this->installation();
        $deployment = app(ThemeDeployment::class);
        $prepared = $deployment->snapshot();
        $theme = $deployment->target($prepared, $target['id'], $target['version'], $target['digest']);
        $generation = $prepared['catalogue']->generation;
        $state = new ThemeState();
        $active = $state->active();
        $snapshot = $state->snapshot($theme);
        $values = $state->values($theme, $snapshot);
        $blockers = [];
        if ($target['generation'] !== $generation || $generation !== $active['asset_generation']
            || $this->modules->writersClosedFor() !== null
        ) {
            $blockers[] = 'extension_maintenance_required';
        }
        if ($active['theme_id'] === $target['id'] && $active['artifact_digest'] === $target['digest']
            && (int) $active['settings_revision'] === (int) ($snapshot['revision'] ?? 0)
        ) {
            $blockers[] = 'theme_already_selected';
        }
        if ($this->journal->active($site['id']) !== null) {
            $blockers[] = 'extension_operation_busy';
        }

        return new OperationPlan(
            $site['id'],
            $site['database'],
            $site['release'],
            'theme',
            $target['id'],
            'activate',
            ['version' => $active['artifact_version'], 'digest' => $active['artifact_digest']],
            ['version' => $target['version'], 'digest' => $target['digest']],
            [
                'sourceTheme' => $active['theme_id'],
                'activationRevision' => (int) $active['activation_revision'],
                'settingsRevision' => (int) ($snapshot['revision'] ?? 0),
                'settingsFingerprint' => hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)),
                'assetGeneration' => $generation,
                'componentRegistry' => env('CMS_COMPONENT_REGISTRY_SHA256'),
                'maintenance' => false,
                'backup' => false,
                'recoveryProfile' => 'single_transaction',
            ] + $this->participation('theme', $target['id'], $target['version'], $target['digest'], $blockers, 'activate'),
            $blockers,
        );
    }

    /** @return array<string,mixed> */
    public function status(AuthenticatedUser $actor, string $operationId, bool $includeHistory = false): array
    {
        if (!$actor->superadministrator || preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1) {
            throw new HttpException(404);
        }
        $row = $this->journal->find($this->installation()['id'], $operationId);
        if ($row === null || (string) $row['actor_id'] !== (string) $actor->id) {
            throw new HttpException(404);
        }

        $outcome = self::outcome($row, $includeHistory);
        if ($outcome['checkpoint'] === 'theme_reconciled' && $outcome['phase'] === 'applying'
            && $this->modules->writersClosedFor() === $operationId
        ) {
            $transition = $this->modules->boundTransition($operationId, $row['fingerprint']);
            $pins = $transition?->description()['target'] ?? [];
            $outcome['can_enable_target'] = ($pins['owner']['enabled'] ?? false)
                && ($pins['release'] ?? null) === env('CMS_EXTENSION_RELEASE_SHA256');
        }

        return $outcome;
    }

    /** @return array<string,mixed>|null */
    public function activeSummary(AuthenticatedUser $actor): ?array
    {
        if (!$actor->superadministrator || !self::configured()) {
            return null;
        }
        $row = $this->journal->active($this->installation()['id']);

        if ($row === null) {
            return null;
        }

        return (string) $row['actor_id'] === (string) $actor->id ? $this->status($actor, $row['operation_id']) : self::outcome($row);
    }

    private function modulePlan(
        AuthenticatedUser $actor,
        string $name,
        string $action,
        ?string $digest,
        ?DeploymentTransition $transition = null,
    ): OperationPlan {
        if (!ModuleManifest::validId($name) || $this->modules->isReleaseModule($name)
            || !in_array($action, ['install', 'update', ...self::SHORT], true)
        ) {
            throw new HttpException(422, 'Invalid extension operation.');
        }
        $grants = $this->access->previewModuleChange($actor, $name);
        $site = $this->installation();
        $records = $this->installations->snapshot(allowPending: true);
        $record = $records[$name] ?? null;
        $module = match ($action) {
            'install', 'update' => AssetRules::validDigest($digest) ? $this->modules->verified($name, $digest) : null,
            default => is_string($record['artifact_digest'] ?? null) ? $this->modules->verified($name, $record['artifact_digest']) : null,
        };
        $source = is_string($record['artifact_digest'] ?? null)
            ? ['version' => $record['installed_version'], 'digest' => $record['artifact_digest']] : null;
        $target = $action !== 'uninstall' && $module?->digest !== null
            ? ['version' => $module->version, 'digest' => $module->digest] : null;
        $supported = $module !== null && match ($action) {
            'install' => $this->installer->canInstall($module, $records),
            'update' => $this->updater->canUpdate($module, $records, $transition?->description()['target']['owner']['enabled'] ?? true),
            'enable' => $this->activation->canEnable($name, $records),
            'disable' => $this->activation->canDisable($name, $records),
            'uninstall' => $this->installer->canUninstall($name, $records),
        };
        $blockers = $supported ? [] : ['extension_transition_unavailable'];
        $short = in_array($action, self::SHORT, true);
        if ($short && $this->modules->writersClosedFor() !== null) {
            $blockers[] = 'extension_maintenance_required';
        }
        if ($this->journal->active($site['id']) !== null) {
            $blockers[] = 'extension_operation_busy';
        }
        $assets = app(AssetRuntime::class)->catalogue(AssetScope::Public);
        $componentDigest = env('CMS_COMPONENT_REGISTRY_SHA256');
        try {
            $registry = ComponentRegistry::active($this->modules, $assets->generation);
        } catch (ComponentFailure $error) {
            throw new PublicHttpException(503, 'The component registry is unavailable.', [
                'Cache-Control' => 'private, no-store',
                'X-Annabel-Error-Code' => 'component_registry_unavailable',
            ], $error);
        }
        $references = $this->references($registry, $name);
        $schema = null;
        if (!$short && $module !== null) {
            if ($transition === null && ($module->assets !== [] || $registry->ownedTypes($name) !== [] || is_dir($module->path . '/components')
                || ($action === 'update' && $this->modules->hasInstalledDependent($name, $records, enabledOnly: true)))
            ) {
                $blockers[] = 'extension_cross_resource_preparation_required';
            }
            if ($supported) {
                try {
                    $schema = app(ModuleSchemaTransition::class)->preview($module);
                } catch (\RuntimeException) {
                    $blockers[] = 'extension_schema_not_prepared';
                }
            }
        }
        if (in_array($action, ['disable', 'uninstall'], true) && $references['count'] !== 0) {
            $blockers[] = 'module_component_references';
        }
        if ($action === 'enable' && $module !== null) {
            if ($module->assets !== [] && !in_array([$module->version, $module->digest], array_map(
                static fn ($entry): array => [$entry->version, $entry->artifact],
                array_filter($assets->entries, static fn ($entry): bool => $entry->owner === 'module/' . $name),
            ), true)) {
                $blockers[] = 'extension_assets_not_prepared';
            }
            $candidateRegistry = $registry->withAdmittedOwners([$module->digest => $module]);
            foreach (array_keys($registry->ownedTypes($name)) as $type) {
                try {
                    $candidateRegistry->root($candidateRegistry->get($type));
                } catch (\RuntimeException) {
                    $blockers[] = 'extension_registry_not_prepared';
                    break;
                }
            }
        }
        $selection = (new ThemeState())->active();
        if ($selection['asset_generation'] !== $assets->generation) {
            $blockers[] = 'extension_theme_not_prepared';
        }
        $transitionObservation = [];
        if ($transition !== null) {
            $description = $transition->description();
            $expectedOwner = $source === null ? null : $source + ['enabled' => $record['is_enabled']];
            $nextOwner = $description['target']['owner'];
            if ($short || $description['installation'] !== $site['id'] || $description['database'] !== $site['database']
                || $description['module'] !== $name || $description['action'] !== $action
                || $description['source']['release'] !== $site['release']
                || $description['source']['assets'] !== $assets->generation
                || $description['source']['registry'] !== $componentDigest
                || $description['source']['owner'] != $expectedOwner
                || $description['source']['theme'] != DeploymentSnapshot::theme($selection)
                || $description['source']['pages'] !== DeploymentSnapshot::pages()
                || $target === null || $nextOwner['digest'] !== $target['digest'] || $nextOwner['version'] !== $target['version']
                || $schema === null || $description['schema'] !== hash('sha256', AssetRules::encode($schema))
            ) {
                $blockers[] = 'extension_transition_preconditions_changed';
            }
            $transitionObservation = ['manifest' => $transition->digest, 'deployment' => $description];
        }
        $dependencies = [];
        foreach ($module->constraints ?? [] as $dependency => $range) {
            $dependencies[$dependency] = [
                'range' => $range,
                'version' => $records[$dependency]['installed_version'] ?? null,
                'digest' => $records[$dependency]['artifact_digest'] ?? null,
                'enabled' => $records[$dependency]['is_enabled'] ?? null,
            ];
        }

        $participation = $target !== null && in_array($action, ['install', 'update', 'enable'], true)
            ? $this->participation('module', $name, $target['version'], $target['digest'], $blockers, $action === 'enable' ? 'activate' : 'install') : [];

        return new OperationPlan($site['id'], $site['database'], $site['release'], 'module', $name, $action, $source, $target, [
            'enabled' => $record['is_enabled'] ?? null,
            'pending' => $record['pending_operation'] ?? null,
            'revision' => $this->journal->observedRevision($site['id'], 'module', $name),
            'manifestSchema' => $module?->schemaVersion,
            'settingsSchema' => $module?->metadata['settings_schema']->version ?? null,
            'schema' => $schema,
            'dependencies' => $dependencies,
            'reverseDependencies' => $this->modules->installedDependents($name, $records),
            'references' => $references,
            'assetGeneration' => $assets->generation,
            'componentRegistry' => $componentDigest,
            'themeRevision' => (int) $selection['activation_revision'],
            'themeSettingsRevision' => (int) $selection['settings_revision'],
            'grants' => $grants,
            'maintenance' => !$short,
            'backup' => !$short,
            'recoveryProfile' => $short ? 'single_transaction' : 'maintenance',
        ] + $transitionObservation + $participation, $blockers);
    }

    /** @param list<string> $blockers
     * @return array<string,mixed>
     */
    private function participation(string $kind, string $id, string $version, string $digest, array &$blockers, string $right): array
    {
        try {
            return ParticipationContext::observe(base_path(), $kind, $id, $version, $digest, right: $right);
        } catch (ModuleBootFailure $error) {
            $blockers[] = $error->getMessage();

            return [];
        }
    }

    private function requireParticipation(OperationPlan $plan): void
    {
        if ($plan->target === null || !in_array($plan->action, ['install', 'update', 'enable', 'activate'], true)) {
            return;
        }
        $observed = ParticipationContext::observe(
            base_path(),
            $plan->kind,
            $plan->extension,
            $plan->target['version'],
            $plan->target['digest'],
            right: in_array($plan->action, ['enable', 'activate'], true) ? 'activate' : 'install',
        );
        if (array_intersect_key($plan->observations, $observed) != $observed) {
            $this->conflict('participation_stale');
        }
    }

    /** @return array{count:int,fingerprint:string} */
    private function references(ComponentRegistry $registry, string $owner): array
    {
        $types = $registry->ownedTypes($owner);
        $count = 0;
        $hash = hash_init('sha256');
        foreach ([ComponentRows::structured(), ComponentRows::structuredDrafts()] as $draft => $rows) {
            foreach ($rows as $row) {
                foreach (ComponentDocument::decode($row['content_document'])->blocks as $block) {
                    if (!is_object($block) || !is_string($block->type ?? null)) {
                        throw new PublicHttpException(503, 'The component reference inventory is unavailable.');
                    }
                    if (isset($types[$block->type])) {
                        ++$count;
                        $reference = [$row['id'], $row['revision'], $block->type];
                        hash_update($hash, json_encode($draft ? ['draft', ...$reference] : $reference, JSON_THROW_ON_ERROR));
                    }
                }
            }
        }

        return ['count' => $count, 'fingerprint' => hash_final($hash)];
    }

    /** @return array{id:string,database:string,release:string} */
    private function installation(): array
    {
        $state = (new InstallationState(base_path('storage/app/setup/installed.json')))->data();
        $release = env('CMS_EXTENSION_RELEASE_SHA256');
        if (!self::configured() || !AssetRules::validDigest($release)
            || ($state['phase'] ?? null) !== 'installed' || ($state['legacy'] ?? false)
        ) {
            throw new PublicHttpException(503, 'Extension lifecycle is unavailable.');
        }

        return [
            'id' => $state['id'],
            'database' => DeploymentSnapshot::database($state),
            'release' => $release,
        ];
    }

    private function confirmation(): PlanConfirmation
    {
        $key = config('session.encryption.key');
        if (!is_string($key) || $key === '') {
            throw new PublicHttpException(503, 'Extension confirmation is unavailable.');
        }

        return new PlanConfirmation($this->clock, $key);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function outcome(array $row, bool $includeHistory = false): array
    {
        $steps = $row['receipts'] === null ? [] : json_decode($row['receipts'], true, 8, JSON_THROW_ON_ERROR);

        $outcome = ['id' => $row['operation_id'], 'correlation' => $row['correlation_id'],
            'revision' => (int) $row['revision'], 'phase' => $row['phase'], 'failure' => $row['failure_category'],
            'kind' => $row['extension_kind'], 'extension' => $row['extension_id'],
            'checkpoint' => (end($steps)['step'] ?? null)];

        if ($includeHistory) {
            $recent = array_slice($steps, -self::STATUS_HISTORY_LIMIT);
            $checkpoints = [];
            foreach ($recent as $receipt) {
                $step = $receipt['step'] ?? null;
                $phase = $receipt['phase'] ?? null;
                $at = $receipt['at'] ?? null;
                if (!is_string($step) || preg_match('/\A[a-z][a-z0-9_]{0,47}\z/D', $step) !== 1
                    || !is_string($phase) || OperationPhase::tryFrom($phase) === null
                    || !is_string($at) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D', $at) !== 1
                ) {
                    continue;
                }
                $checkpoints[] = ['step' => $step, 'phase' => $phase, 'at' => str_replace(' ', 'T', $at) . 'Z'];
            }
            $outcome['history'] = ['checkpoints' => $checkpoints, 'omitted' => count($steps) - count($checkpoints)];
        }

        return $outcome;
    }

    private function conflict(string $code): never
    {
        throw new HttpException(409, 'Reload the operation preview before continuing.', ['X-Annabel-Error-Code' => $code, 'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
