<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Participation;

use Closure;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Licensing\LicenseProjection;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use JsonException;
use stdClass;

final readonly class ParticipationAuthority
{
    /** @param array<string,mixed> $qualification
     *  @param (Closure(): LicenseProjection)|null $licenses
     */
    public function __construct(
        private AuthorityFiles $local,
        private AuthorityFiles $independent,
        private string $installationId,
        private string $profileId,
        private string $deploymentAuthority,
        private array $qualification,
        private ?Closure $licenses = null,
    ) {
    }

    public function current(): PolicySnapshot
    {
        $mode = $this->local->bytes('mode.json', 1_024);
        $latest = $this->independent->bytes('latest.json', 1_024);
        if ($mode === null || $latest === null) {
            throw new ModuleBootFailure('participation_unavailable');
        }
        $pending = $this->independent->bytes('publication.json', 1_024);
        if ($mode !== $latest || $pending !== $latest) {
            throw new ModuleBootFailure('participation_stale');
        }
        $record = $this->record($mode);

        return $this->policy($this->local, $record);
    }

    /** Compare publication pointers without requiring participation to have been provisioned. */
    public function publicationMarker(): string
    {
        return hash('sha256', serialize([
            $this->local->bytes('mode.json', 1_024), $this->independent->bytes('latest.json', 1_024),
            $this->independent->bytes('publication.json', 1_024), $this->independent->bytes('metadata.json', 1_024),
        ]));
    }

    public function adminEvidence(): AdminEvidence
    {
        return new AdminEvidence($this->local, $this->independent);
    }

    public function hasCurrentMetadata(PolicySnapshot $policy): bool
    {
        $ref = $policy->body->scope->freshnessRef;

        return $ref !== null && $this->independent->bytes('metadata.json', 1_024) === $this->metadata($ref);
    }

    /** @return array{policyGeneration:int,receiptSha256:?string,targetRef:?string,deadline:?int} */
    public function requireTarget(string $kind, string $id, string $version, string $digest, int $now, ?string $subtree = null, string $right = 'install'): array
    {
        $current = $this->current();
        $target = $current->target($kind, $id, $version, $digest, $now, $subtree);
        if ($target === null) {
            return ['policyGeneration' => $current->body->generation, 'receiptSha256' => null, 'targetRef' => null, 'deadline' => null];
        }
        if ($this->independent->bytes('metadata.json', 1_024) !== $this->metadata($current->body->scope->freshnessRef)) {
            throw new ModuleBootFailure('participation_stale');
        }
        $receipt = $target->receipt;
        $deadline = $receipt->deadline;
        if ($target->access === 'entitlement') {
            $license = $this->paidReceipt($target, $right, $deadline);
            $deadline = $license->deadline;
            $receipt = (object) ['distribution' => $receipt, 'license' => $license];
        }

        return [
            'policyGeneration' => $current->body->generation, 'receiptSha256' => hash('sha256', (new EnvelopeCodec())->encode($receipt)),
            'targetRef' => $target->targetRef, 'deadline' => $deadline,
        ];
    }

    /** Exact commercial identity for the authorized Paid download request. */
    public function requireDownload(stdClass $tuple, string $targetRef, int $now): stdClass
    {
        $policy = $this->current();
        $target = $policy->target(
            $tuple->extension->kind,
            $tuple->extension->id,
            $tuple->extension->version,
            $tuple->package->treeSha256,
            $now,
            $tuple->owner->subtreeSha256 ?? null,
        );
        if ($target === null || $target->access !== 'entitlement' || $target->targetRef !== $targetRef
            || $this->independent->bytes('metadata.json', 1_024) !== $this->metadata($policy->body->scope->freshnessRef)
        ) {
            throw new ModuleBootFailure('entitlement_required');
        }

        return $this->paidReceipt($target, 'download', $target->receipt->deadline);
    }

    private function paidReceipt(stdClass $target, string $right, int $deadline): stdClass
    {
        if ($this->licenses === null || !isset($target->publishedAt)) {
            throw new ModuleBootFailure('entitlement_required');
        }
        try {
            return ($this->licenses)()->requireTarget($target, $right, $deadline);
        } catch (ProtocolError | JsonException | ModuleBootFailure $failure) {
            throw new ModuleBootFailure(match ($failure->getMessage()) {
                'entitlement_release_ineligible', 'clock_discrepancy', 'document_expired', 'document_not_yet_valid',
                'license_installation_unconfirmed' => $failure->getMessage(),
                default => 'entitlement_required',
            });
        }
    }

    public function beginMetadataAcceptance(string $freshnessSha256, ModuleOperationLock $lock): void
    {
        $this->requireOperatorLock($lock);
        $bytes = $this->metadata($freshnessSha256);
        if ($this->independent->bytes('metadata.json', 1_024) !== $bytes) {
            $this->independent->publish('metadata.json', $bytes);
        }
    }

    private function metadata(string $freshnessSha256): string
    {
        return (new EnvelopeCodec())->encode((object) [
            'installationId' => $this->installationId, 'profileId' => $this->profileId, 'freshnessSha256' => Wire::digest($freshnessSha256),
        ]);
    }

    public function latestForRecovery(): PolicySnapshot
    {
        $latest = $this->independent->bytes('latest.json', 1_024);
        if ($latest === null || $latest !== $this->independent->bytes('publication.json', 1_024)) {
            throw new ModuleBootFailure('participation_unavailable');
        }

        return $this->policy($this->independent, $this->record($latest), forRecovery: true);
    }

    /** @internal Begin only from an empty authority under the lifecycle writer fence. */
    public function requireUnprovisioned(ProtectedTrustStore $trust): void
    {
        if ($this->independent->bytes('publication.json', 1_024) !== null
            || $this->independent->bytes('latest.json', 1_024) !== null
            || $this->independent->bytes('metadata.json', 1_024) !== null
            || $this->local->bytes('mode.json', 1_024) !== null
        ) {
            throw new ModuleBootFailure('participation_stale');
        }
        $trust->requireUnprovisioned();
    }

    /** @internal The lifecycle journal already commits the exact revision-one intent. */
    public function provisionInitial(PolicySnapshot $snapshot, ModuleOperationLock $lock, ProtectedTrustStore $trust): void
    {
        $this->requireOperatorLock($lock);
        $lock->requireWritersClosed();
        $this->checkBinding($snapshot);
        if ($snapshot->body->generation !== 1 || $snapshot->body->scope->freshnessRef !== null || $snapshot->body->targets !== []) {
            throw new ModuleBootFailure('participation_stale');
        }
        $record = $this->snapshotRecord($snapshot);
        $bytes = (new EnvelopeCodec())->encode((object) $record);
        $pending = $this->independent->bytes('publication.json', 1_024);
        $latest = $this->independent->bytes('latest.json', 1_024);
        $mode = $this->local->bytes('mode.json', 1_024);
        if ($pending === null) {
            $this->requireUnprovisioned($trust);
            $this->independent->publish('publication.json', $bytes);
        } elseif ($pending !== $bytes || ($latest !== null && $latest !== $bytes) || ($mode !== null && $mode !== $latest)) {
            throw new ModuleBootFailure('participation_stale');
        }
        if ($latest !== null) {
            // A visible authority cannot be provisioned again if its committed anchor was lost.
            $this->requireInitialAnchor($record, $trust);
            $this->policyWithLocalCopy($record);
        } else {
            $this->storeSnapshot($record['policySha256'] . '.json', $snapshot);
            $trust->provisionExact($record);
            $this->independent->publish('latest.json', $bytes);
        }
        if ($mode === null) {
            $this->local->publish('mode.json', $bytes);
        }
        $this->confirmInitial($snapshot, $trust);
    }

    /** @internal Verify both the runtime projection and the exact durable initial anchor. */
    public function confirmInitial(PolicySnapshot $snapshot, ProtectedTrustStore $trust): void
    {
        if ($this->current()->bytes !== $snapshot->bytes) {
            throw new ModuleBootFailure('participation_stale');
        }
        $record = $this->snapshotRecord($snapshot);
        $this->requireInitialAnchor($record, $trust);
        $this->policyWithLocalCopy($record);
    }

    /** @param array{format: int, installationId: string, profileId: string, policyGeneration: int, policySha256: string} $record */
    private function requireInitialAnchor(array $record, ProtectedTrustStore $trust): void
    {
        $anchored = $trust->load();
        if ($anchored->revision !== 1 || $anchored->state !== $record) {
            throw new ModuleBootFailure('participation_stale');
        }
    }

    public function publish(
        PolicySnapshot $snapshot,
        int $expectedGeneration,
        ModuleOperationLock $lock,
        TrustStore $trust,
        ?string $previousRelease = null,
    ): void {
        $this->requireOperatorLock($lock);
        $this->checkBinding($snapshot);
        if ($snapshot->body->scope->freshnessRef !== null
            && $this->independent->bytes('metadata.json', 1_024) !== $this->metadata($snapshot->body->scope->freshnessRef)
        ) {
            throw new ModuleBootFailure('participation_stale');
        }
        $record = $this->snapshotRecord($snapshot);
        $bytes = (new EnvelopeCodec())->encode((object) $record);
        $latest = $this->independent->bytes('latest.json', 1_024);
        if ($latest === null) {
            throw new ModuleBootFailure('participation_initial_lifecycle_required');
        }
        $current = $previousRelease === null ? $this->current() : $this->precedingDeployment($latest, $previousRelease, $lock);
        $anchored = $trust->load();
        if ($this->record($latest) !== $anchored->state || $current->body->generation !== $expectedGeneration) {
            throw new ModuleBootFailure('participation_stale');
        }
        if ($bytes === $latest) {
            return;
        }
        if ($snapshot->body->generation !== $expectedGeneration + 1) {
            throw new ModuleBootFailure('participation_stale');
        }

        self::requireContinuity($current, $snapshot);
        $this->storeSnapshot($record['policySha256'] . '.json', $snapshot);
        $this->independent->publish('publication.json', $bytes);
        $trust->advance($anchored, $record);

        $this->independent->publish('latest.json', $bytes);
        $this->local->publish('mode.json', $bytes);
    }

    /** @return array{format: int, installationId: string, profileId: string, policyGeneration: int, policySha256: string} */
    private function snapshotRecord(PolicySnapshot $snapshot): array
    {
        return [
            'format' => 1,
            'installationId' => $this->installationId,
            'profileId' => $this->profileId,
            'policyGeneration' => $snapshot->body->generation,
            'policySha256' => hash('sha256', $snapshot->bytes),
        ];
    }

    private function precedingDeployment(string $latest, string $release, ModuleOperationLock $lock): PolicySnapshot
    {
        $lock->requireWritersClosed();
        if ($latest !== $this->local->bytes('mode.json', 1_024) || $latest !== $this->independent->bytes('publication.json', 1_024)) {
            throw new ModuleBootFailure('participation_stale');
        }
        $previous = $this->policy($this->local, $this->record($latest), forRecovery: true);
        $qualification = $previous->body->scope->qualification;
        if ($qualification->releaseSha256 !== Wire::digest($release) || $release === $this->qualification['releaseSha256']
            || $qualification->cmsVersion !== $this->qualification['cmsVersion']
            || $qualification->composerLockSha256 !== $this->qualification['composerLockSha256']
            || $qualification->packageLockSha256 !== $this->qualification['packageLockSha256']
            || $qualification->siteProfileId !== $this->profileId
            || !in_array(
                $qualification->protocolCapabilities,
                [['ann-007', 'ann-008-free', 'participation-v1'], $this->qualification['protocolCapabilities']],
                true,
            )
        ) {
            throw new ModuleBootFailure('participation_release_mismatch');
        }

        return $previous;
    }

    public function reconcile(ModuleOperationLock $lock, TrustStore $trust): PolicySnapshot
    {
        $this->requireOperatorLock($lock);
        $lock->requireWritersClosed();
        $codec = new EnvelopeCodec();
        $anchored = $codec->encode((object) $trust->load()->state);
        $record = $this->record($anchored);
        $projection = $this->independent->bytes('latest.json', 1_024);
        $pending = $this->independent->bytes('publication.json', 1_024);
        if ($pending === null) {
            throw new ModuleBootFailure('participation_unavailable');
        }
        if ($anchored !== $pending) {
            if ($projection !== $anchored || $this->local->bytes('mode.json', 1_024) !== $anchored) {
                throw new ModuleBootFailure('participation_unavailable');
            }
            $next = $this->record($pending);
            if ($next['policyGeneration'] !== $record['policyGeneration'] + 1) {
                throw new ModuleBootFailure('participation_stale');
            }
            $snapshot = $this->policyWithLocalCopy($record);
            self::requireContinuity($snapshot, $this->policyWithLocalCopy($next));

            // The marker is ahead of the trust commit, which still selects the old policy.
            $this->independent->publish('publication.json', $anchored);

            return $snapshot;
        }
        if ($projection !== null && $projection !== $anchored && $this->record($projection)['policyGeneration'] >= $record['policyGeneration']) {
            throw new ModuleBootFailure('participation_stale');
        }

        $snapshot = $this->policy($this->independent, $record);
        $this->local->publish($record['policySha256'] . '.json', $snapshot->bytes);
        if ($projection !== $anchored) {
            $this->independent->publish('latest.json', $anchored);
        }
        $this->local->publish('mode.json', $anchored);

        return $snapshot;
    }

    /** @param array{format: int, installationId: string, profileId: string, policyGeneration: int, policySha256: string} $record */
    private function policyWithLocalCopy(array $record): PolicySnapshot
    {
        $snapshot = $this->policy($this->independent, $record);
        if ($this->local->bytes($record['policySha256'] . '.json', PolicySnapshot::MAX_BYTES) !== $snapshot->bytes) {
            throw new ModuleBootFailure('participation_unavailable');
        }

        return $snapshot;
    }

    /** @return array{format: int, installationId: string, profileId: string, policyGeneration: int, policySha256: string} */
    private function record(string $bytes): array
    {
        try {
            BoundedJson::validate($bytes, 1_024, 4, 32);
            $value = Wire::object(json_decode($bytes, false, 5, JSON_THROW_ON_ERROR), [
                'format', 'installationId', 'profileId', 'policyGeneration', 'policySha256',
            ]);
            if ($value->format !== 1 || $value->installationId !== $this->installationId || $value->profileId !== $this->profileId
                || (new EnvelopeCodec())->encode($value) !== $bytes
            ) {
                throw new ProtocolError('invalid_participation_binding');
            }

            return [
                'format' => 1, 'installationId' => $value->installationId, 'profileId' => $value->profileId,
                'policyGeneration' => Wire::integer($value->policyGeneration), 'policySha256' => Wire::digest($value->policySha256),
            ];
        } catch (ProtocolError | JsonException) {
            throw new ModuleBootFailure('participation_unavailable');
        }
    }

    /** @param array{format: int, installationId: string, profileId: string, policyGeneration: int, policySha256: string} $record */
    private function policy(AuthorityFiles $files, array $record, bool $forRecovery = false): PolicySnapshot
    {
        $bytes = $files->bytes($record['policySha256'] . '.json', PolicySnapshot::MAX_BYTES);
        if ($bytes === null || !hash_equals($record['policySha256'], hash('sha256', $bytes))) {
            throw new ModuleBootFailure('participation_unavailable');
        }
        $snapshot = PolicySnapshot::read($bytes);
        if ($snapshot->body->generation !== $record['policyGeneration'] || $snapshot->body->installationId !== $this->installationId
            || $snapshot->body->profileId !== $this->profileId
        ) {
            throw new ModuleBootFailure('participation_stale');
        }
        if (!$forRecovery) {
            $this->checkBinding($snapshot);
        }

        return $snapshot;
    }

    private function checkBinding(PolicySnapshot $snapshot): void
    {
        $data = $snapshot->body;
        if ($data->installationId !== $this->installationId || $data->profileId !== $this->profileId
            || $data->scope->deploymentAuthority !== $this->deploymentAuthority
            || (new EnvelopeCodec())->encode($data->scope->qualification) !== (new EnvelopeCodec())->encode((object) $this->qualification)
        ) {
            throw new ModuleBootFailure('participation_release_mismatch');
        }
    }

    private function storeSnapshot(string $name, PolicySnapshot $snapshot): void
    {
        foreach ([$this->local, $this->independent] as $location) {
            $existing = $location->bytes($name, PolicySnapshot::MAX_BYTES);
            if ($existing === null) {
                $location->publish($name, $snapshot->bytes);
            } elseif ($existing !== $snapshot->bytes) {
                throw new ModuleBootFailure('participation_stale');
            }
        }
    }

    private static function requireContinuity(PolicySnapshot $previous, PolicySnapshot $next): void
    {
        if ($next->body->scope->publisherId !== $previous->body->scope->publisherId
            || $next->body->scope->repositoryId !== $previous->body->scope->repositoryId
            || $next->body->scope->clockFloor < $previous->body->scope->clockFloor
            || array_diff($previous->body->coverage->reservedNamespaces, $next->body->coverage->reservedNamespaces)
        ) {
            throw new ModuleBootFailure('participation_stale');
        }
        $codec = new EnvelopeCodec();
        $aliases = [];
        foreach ($next->body->coverage->aliases as $alias) {
            $aliases[$codec->encode($alias)] = true;
        }
        foreach ($previous->body->coverage->aliases as $alias) {
            if (!isset($aliases[$codec->encode($alias)])) {
                throw new ModuleBootFailure('participation_stale');
            }
        }
        $targets = [];
        foreach ($next->body->targets as $target) {
            $targets[$target->targetRef] = $target;
        }
        foreach ($previous->body->targets as $target) {
            $other = $targets[$target->targetRef] ?? null;
            if ($other === null || ($target->withdrawnAt !== null && $target->withdrawnAt !== $other->withdrawnAt)) {
                throw new ModuleBootFailure('participation_stale');
            }
        }
    }

    private function requireOperatorLock(ModuleOperationLock $lock): void
    {
        if (PHP_SAPI !== 'cli' || !$lock->exclusive || !$lock->hasInstallationFence()) {
            throw new ModuleBootFailure('participation_operator_required');
        }
    }
}
