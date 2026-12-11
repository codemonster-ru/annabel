<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use DateInterval;
use DateTimeImmutable;

final class DistributionTrustTest extends ProtocolTestCase
{
    public function testBootstrapRequiresTrustedPinAndCompleteRootChain(): void
    {
        $root = $this->root(false);
        $license = $this->root(true);
        $foundation = $this->foundation();
        $this->refused('trust_anchor_missing', fn () => $foundation->acceptFreshness($this->freshness($this->catalogue([])), true));
        $bad = ['sha256' => str_repeat('0', 64), 'bytes' => strlen($root)];
        $this->refused('root_pin_mismatch', fn () => $foundation->provision($root, $bad, $license, self::ref($license), true));
        $changed = $this->codec->decode($root, DocumentType::DistributionRoot)->signed;
        $changed->repositoryId = 'other';
        $foreign = $this->envelope((array) $changed, ['dist/root/1', 'dist/root/2']);
        $this->refused('document_scope_mismatch', fn () => $foundation->provision($foreign, self::ref($foreign), $license, self::ref($license), true));

        $this->provision($root, $license, false);
        $this->refused('trust_chain_incomplete', fn () => $foundation->acceptFreshness($this->freshness($this->catalogue([])), true));
        $this->refused('root_head_mismatch', fn () => $foundation->rotate(DocumentType::DistributionRoot, [], $bad, true));
        self::assertTrue($foundation->rotate(DocumentType::DistributionRoot, [], self::ref($root), true)['complete']);
        $catalogue = $this->catalogue([$this->release()]);
        $fresh = $this->freshness($catalogue);
        self::assertSame(hash('sha256', $catalogue), $foundation->acceptFreshness($fresh, true)['sha256']);
        $result = $foundation->acceptCatalogue($catalogue, $fresh, true);
        self::assertSame($this->start->getTimestamp() + 1200, $result['expiresAt']);
        self::assertSame(hash('sha256', $catalogue), $result['sha256']);
    }

    public function testOverlapAndDisjointRootQuorums(): void
    {
        $foundation = $this->provision();
        $overlap = $this->root(false, 2, rootKeys: ['dist/root/1', 'dist/root/2', 'dist/next/1']);
        $nextCohort = $this->root(false, 3, cohort: 'final', signers: [
            'dist/root/1', 'dist/root/2', 'dist/next/1', 'dist/final/1', 'dist/final/2', 'dist/final/3',
        ]);

        self::assertSame(['accepted' => 2, 'rootVersion' => 3, 'complete' => true], $foundation->rotate(
            DocumentType::DistributionRoot,
            [$overlap, $nextCohort],
            self::ref($nextCohort),
            true,
        ));
        self::assertSame($nextCohort, $this->store->load()->state['roots']['distribution-root']['bytes']);
        self::assertSame($this->root(true), $this->store->load()->state['roots']['licensing-root']['bytes']);
    }

    public function testLeafOverlapAndRemovalFromTheCurrentRoot(): void
    {
        $foundation = $this->provision();
        $newKey = 'distribution/catalogue-next';
        $overlap = $this->root(false, 2, catalogueKeys: ['distribution/catalogue', $newKey]);
        $foundation->rotate(DocumentType::DistributionRoot, [$overlap], self::ref($overlap), true);

        foreach (['distribution/catalogue', $newKey] as $index => $key) {
            $sequence = $index + 1;
            $catalogue = $this->catalogue([], $sequence, key: $key);
            $freshness = $this->freshness($catalogue, $sequence, $sequence, 2);
            $foundation->acceptFreshness($freshness, true);
            self::assertSame(hash('sha256', $catalogue), $foundation->acceptCatalogue($catalogue, $freshness, true)['sha256']);
        }

        $retired = $this->root(false, 3, catalogueKeys: [$newKey]);
        $foundation->rotate(DocumentType::DistributionRoot, [$retired], self::ref($retired), true);
        $catalogue = $this->catalogue([], 3, key: $newKey);
        $freshness = $this->freshness($catalogue, 3, 3, 3);
        $foundation->acceptFreshness($freshness, true);
        $this->refused('untrusted_document_signature', fn () => $foundation->acceptCatalogue($this->catalogue([], 3), $freshness, true));
        self::assertSame(hash('sha256', $catalogue), $foundation->acceptCatalogue($catalogue, $freshness, true)['sha256']);
    }

    public function testRootRoleKeyQuorumScopeAndSequenceRefusals(): void
    {
        $foundation = $this->provision();
        $this->refused('root_quorum_not_met', fn () => $foundation->rotate(
            DocumentType::DistributionRoot,
            [$this->root(false, 2, cohort: 'next', signers: ['dist/next/1', 'dist/next/2'])],
            null,
            true,
        ));
        $this->refused('root_transition_invalid', fn () => $foundation->rotate(DocumentType::DistributionRoot, [$this->root(false, 3)], null, true));
        $this->refused('invalid_document_type', fn () => $foundation->rotate(DocumentType::DistributionRoot, [$this->root(true, 2)], null, true));
        $this->refused('key_role_reassignment', fn () => $foundation->rotate(DocumentType::DistributionRoot, [
            $this->root(false, 2, catalogueKeys: ['license/issuer']),
        ], null, true));
        $this->refused('untrusted_root_signature', fn () => $foundation->rotate(DocumentType::DistributionRoot, [
            $this->root(false, 2, signers: ['dist/root/1', 'distribution/catalogue']),
        ], null, true));

        $decoded = json_decode($this->root(false, 2), false, 32, JSON_THROW_ON_ERROR);
        $decoded->signatures[1] = $decoded->signatures[0];
        $this->refused('duplicate_signer', fn () => $foundation->rotate(
            DocumentType::DistributionRoot,
            [$this->codec->encode($decoded)],
            null,
            true,
        ));
        $catalogue = $this->catalogue([]);
        $this->refused('untrusted_document_signature', fn () => $foundation->acceptFreshness(
            $this->freshness($catalogue, key: 'distribution/catalogue'),
            true,
        ));
        $this->refused('untrusted_document_signature', fn () => $foundation->acceptFreshness(
            $this->freshness($catalogue, key: 'license/issuer'),
            true,
        ));
        self::assertNull($this->store->load()->state['freshness']);
    }

    public function testExpiredRootIsOnlyHistoricalAndLeafKeyIsCurrent(): void
    {
        $root = $this->root(false, end: -1);
        $foundation = $this->provision($root, complete: false);
        $this->refused('document_expired', fn () => $foundation->rotate(DocumentType::DistributionRoot, [], self::ref($root), true));
        $middle = $this->root(false, 2, end: -10);
        $next = $this->root(false, 3, keyEnds: ['distribution/freshness' => $this->time(50)]);

        self::assertTrue($foundation->rotate(DocumentType::DistributionRoot, [$middle, $next], self::ref($next), true)['complete']);

        $catalogue = $this->catalogue([]);
        $freshness = json_decode($this->freshness($catalogue, rootVersion: 3), false, 32, JSON_THROW_ON_ERROR);
        $freshness->signed->expiresAt = $this->time(51);
        $tooLate = $this->envelope((array) $freshness->signed, ['distribution/freshness']);
        $this->refused('freshness_authority_mismatch', fn () => $foundation->acceptFreshness($tooLate, true));
        $freshness->signed->expiresAt = $this->time(50);
        $valid = $this->envelope((array) $freshness->signed, ['distribution/freshness']);
        $foundation->acceptFreshness($valid, true);
        $this->refused('document_expired', fn () => $this->foundation(new DateTimeImmutable($this->time(50)))->acceptFreshness($valid, true));
    }

    public function testHistoricalRootKeyMustHaveBeenValidWhenSuccessorWasIssued(): void
    {
        $root = $this->root(false, keyEnds: ['dist/root/1' => $this->time(-1), 'dist/root/2' => $this->time(-1)], end: -1);
        $foundation = $this->provision($root, complete: false);
        $next = json_decode($this->root(false, 2), false, 32, JSON_THROW_ON_ERROR);
        $next->signed->issuedAt = self::START;
        $signed = $this->envelope((array) $next->signed, ['dist/root/1', 'dist/root/2']);
        $this->refused('root_quorum_not_met', fn () => $foundation->rotate(DocumentType::DistributionRoot, [$signed], null, true));
    }

    public function testRootBatchCapPersistsEveryStepAndRequiresNextAttempt(): void
    {
        $foundation = $this->provision();
        $successors = (function (): iterable {
            for ($version = 2; $version <= 33; ++$version) {
                yield $this->root(false, $version);
            }

            self::fail('Read past the root chain cap');
        })();
        self::assertSame(['accepted' => ReferenceProfile::ROOT_STEPS, 'rootVersion' => 33, 'complete' => false], $foundation->rotate(
            DocumentType::DistributionRoot,
            $successors,
            self::ref($this->root(false, 33)),
            true,
        ));
        $history = $this->store->load()->state['roots'][DocumentType::DistributionRoot->value]['history'];
        self::assertSame(range(1, 33), array_keys($history));
        self::assertSame(hash('sha256', $this->root(false, 33)), $history[33]['sha256']);
        $catalogue = $this->catalogue([]);
        $freshness = $this->freshness($catalogue, rootVersion: 33);
        $afterRestart = $this->foundation();
        $this->refused('trust_chain_incomplete', fn () => $afterRestart->acceptFreshness($freshness, true));
        $this->refused('root_head_mismatch', fn () => $afterRestart->rotate(DocumentType::DistributionRoot, [], self::ref($this->root(false, 32)), true));
        self::assertSame(['accepted' => 0, 'rootVersion' => 33, 'complete' => true], $afterRestart->rotate(
            DocumentType::DistributionRoot,
            [],
            self::ref($this->root(false, 33)),
            true,
        ));
        $afterRestart->acceptFreshness($freshness, true);
        self::assertSame(hash('sha256', $catalogue), $afterRestart->acceptCatalogue($catalogue, $freshness, true)['sha256']);
    }

    public function testInterruptedCatalogueCannotBringBackPreviousFreshness(): void
    {
        $foundation = $this->provision();
        $original = $this->catalogue([$this->release()]);
        $first = $this->freshness($original);
        $foundation->acceptFreshness($first, true);
        $foundation->acceptCatalogue($original, $first, true);

        $candidate = $this->catalogue([$this->release(), $this->release('1.1.0')], 2);
        $next = $this->freshness($candidate, 2, 2);
        $foundation->acceptFreshness($next, true);

        $restart = $this->foundation();
        self::assertSame(
            ['epoch' => 1, 'sequence' => 2, 'sha256' => hash('sha256', $candidate), 'bytes' => strlen($candidate)],
            $this->store->load()->state['freshness']['catalogue'],
        );
        $this->refused('metadata_floor_conflict', fn () => $restart->acceptFreshness($first, true));
        $this->refused('catalogue_reference_mismatch', fn () => $restart->acceptCatalogue($original, $first, true));
        $this->refused('catalogue_reference_mismatch', fn () => $restart->acceptCatalogue($original, $next, true));

        $olderPromise = $this->freshness($original, 3, 1);
        $this->refused('metadata_floor_conflict', fn () => $restart->acceptFreshness($olderPromise, true));
        $sameSequenceOtherBytes = $this->freshness($original, 2, 1);
        $this->refused('metadata_floor_conflict', fn () => $restart->acceptFreshness($sameSequenceOtherBytes, true));
        $changed = $this->codec->decode($this->freshness($candidate, 3, 2), DocumentType::Freshness)->signed;
        ++$changed->catalogue->bytes;
        $this->refused('metadata_floor_conflict', fn () => $restart->acceptFreshness($this->envelope((array) $changed, ['distribution/freshness']), true));

        $restart->acceptCatalogue($candidate, $next, true);
        self::assertCount(2, $this->store->load()->state['releases']);
    }

    public function testWithdrawalAndBindingsSurviveEpochChangeAndRestart(): void
    {
        $foundation = $this->provision();
        $withdrawn = $this->release(withdrawn: $this->time(-80));
        $catalogue = $this->catalogue([$withdrawn]);
        $freshness = $this->freshness($catalogue);
        $foundation->acceptFreshness($freshness, true);
        $foundation->acceptCatalogue($catalogue, $freshness, true);

        $newRoot = $this->root(false, 2, 2);
        $foundation->rotate(DocumentType::DistributionRoot, [$newRoot], self::ref($newRoot), true);
        $this->refused('trust_scope_mismatch', fn () => $foundation->acceptFreshness($freshness, true));
        $without = $this->catalogue([], 2, 2);
        $this->refused('metadata_floor_conflict', fn () => $foundation->acceptFreshness($this->freshness($without, 1, 2, 2, 2), true));
        $missing = $this->freshness($without, 2, 2, 2, 2);
        $foundation->acceptFreshness($missing, true);
        $this->refused('release_history_conflict', fn () => $foundation->acceptCatalogue($without, $missing, true));

        $reintroduced = $this->catalogue([$this->release()], 3, 2);
        $ref = $this->freshness($reintroduced, 3, 3, 2, 2);
        $foundation->acceptFreshness($ref, true);
        $this->refused('release_history_conflict', fn () => $foundation->acceptCatalogue($reintroduced, $ref, true));

        $withdrawn->target->package->archiveSha256 = hash('sha256', 'other');
        $modified = $this->catalogue([$withdrawn], 4, 2);
        $ref = $this->freshness($modified, 4, 4, 2, 2);
        $foundation->acceptFreshness($ref, true);
        $this->refused('release_history_conflict', fn () => $foundation->acceptCatalogue($modified, $ref, true));
        self::assertSame($this->time(-80), $this->store->load()->state['releases'][self::PRODUCT . '@1.0.0']['withdrawnAt']);
    }

    public function testCatalogueCapacityDoesNotDropHistoryAndSchemaChoiceRemainsClosed(): void
    {
        $entries = [];
        for ($i = 0; $i < ReferenceProfile::CATALOGUE_RECORDS; ++$i) {
            $entries[] = $this->release('1.0.' . $i, $this->time(-80));
        }
        $this->codec->decode($this->catalogue($entries), DocumentType::Catalogue);
        $entries[] = $this->release('1.0.1000', $this->time(-80));
        $this->refused('invalid_document_list', fn () => $this->codec->decode($this->catalogue($entries), DocumentType::Catalogue));

        $release = $this->release();
        foreach (['modules' => ReferenceProfile::MODULE_DEPENDENCIES, 'capabilities' => ReferenceProfile::CAPABILITIES, 'resources' => ReferenceProfile::RESOURCE_REFS] as $field => $cap) {
            $list = [];
            for ($i = 0; $i < $cap; ++$i) {
                $part = 'a' . sprintf('%02d', $i);
                $list[] = match ($field) {
                    'modules' => 'example/' . $part,
                    'resources' => 'module/example:' . $part,
                    default => $part,
                };
            }
            $release->target->requires->$field = $field === 'modules' ? (object) array_fill_keys($list, '*') : $list;
        }

        self::assertCount(1, $this->codec->decode($this->catalogue([$release]), DocumentType::Catalogue)->signed->releases);

        $release->target->requires->modules->{'example/over'} = '*';
        $this->refused('invalid_module_dependencies', fn () => $this->codec->decode($this->catalogue([$release]), DocumentType::Catalogue));
        unset($release->target->requires->modules->{'example/over'});
        $release->target->requires->capabilities[] = 'over';
        $this->refused('invalid_document_list', fn () => $this->codec->decode($this->catalogue([$release]), DocumentType::Catalogue));
        array_pop($release->target->requires->capabilities);
        $release->target->requires->resources[] = 'module/example:over';
        $this->refused('invalid_document_list', fn () => $this->codec->decode($this->catalogue([$release]), DocumentType::Catalogue));

        $release = $this->release();
        $release->target->compatibility->module->php = '>=8.1.0 <8.6.0';
        $this->refused('invalid_module_constraint', fn () => $this->codec->decode($this->catalogue([$release]), DocumentType::Catalogue));
        $release->target->compatibility->module->php = '>=8.2.0 <8.2.0';
        $this->refused('invalid_module_constraint', fn () => $this->codec->decode($this->catalogue([$release]), DocumentType::Catalogue));
    }

    public function testClockFloorSurvivesRestartAndFutureClockNeedsAuthority(): void
    {
        $foundation = $this->provision();
        $raw = $this->catalogue([]);
        $freshness = $this->freshness($raw);
        $foundation->acceptFreshness($freshness, true);

        $before = $this->store->load();
        $smallBackwards = $this->foundation($this->start->sub(new DateInterval('PT5M')));
        $smallBackwards->acceptFreshness($freshness, true);
        self::assertSame($before->state['clockFloor'], $this->store->load()->state['clockFloor']);
        $this->refused('clock_discrepancy', fn () => $this->foundation(new DateTimeImmutable($this->time(-301)))->acceptFreshness($freshness, true));
        $this->refused('clock_discrepancy', fn () => $this->foundation(new DateTimeImmutable($this->time(700)))->acceptFreshness($freshness, false));
        $fresh = json_decode($freshness, false, 32, JSON_THROW_ON_ERROR);
        $fresh->signed->issuedAt = $this->time(300);
        $this->refused('document_not_yet_valid', fn () => $foundation->acceptFreshness($this->envelope((array) $fresh->signed, ['distribution/freshness']), true));
        $fresh->signed->issuedAt = $this->time(301);
        $this->refused('clock_discrepancy', fn () => $foundation->acceptFreshness($this->envelope((array) $fresh->signed, ['distribution/freshness']), true));

        $this->refused('document_expired', fn () => $this->foundation(new DateTimeImmutable($this->time(1200)))->acceptFreshness($freshness, true));
        self::assertSame($this->start->getTimestamp() + 1200, $this->store->load()->state['clockFloor']);
        $this->refused('document_expired', fn () => $this->foundation(new DateTimeImmutable($this->time(1199)))->acceptFreshness($freshness, true));
    }
}
