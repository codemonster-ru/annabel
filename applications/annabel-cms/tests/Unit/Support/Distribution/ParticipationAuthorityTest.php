<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationAuthority;
use Codemonster\Cms\Support\Distribution\Participation\PolicySnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class ParticipationAuthorityTest extends TestCase
{
    private const INSTALLATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OPERATION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const PROFILE = 'participation-fixture';

    private string $area;
    private AuthorityFiles $local;
    private AuthorityFiles $independent;
    private ProtectedTrustStore $trust;
    private ModuleOperationLock $lock;
    private ParticipationAuthority $authority;
    private PolicySnapshot $committed;

    protected function setUp(): void
    {
        $temporary = realpath(sys_get_temp_dir());
        self::assertIsString($temporary);
        for ($path = $temporary; $path !== '/'; $path = dirname($path)) {
            if ((fileperms($path) & 0022) !== 0) {
                self::markTestSkipped('Requires a protected TMPDIR for the installation writer fence.');
            }
        }
        $this->area = $temporary . '/annabel-participation-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->area, 0700));
        foreach (['local', 'independent', 'state', 'anchor', 'fence'] as $directory) {
            self::assertTrue(mkdir($this->area . '/' . $directory, 0700));
        }
        $fence = $this->area . '/fence';
        self::assertSame(0, file_put_contents($fence . '/operation.lock', ''));
        self::assertSame(5, file_put_contents($fence . '/writers', "open\n"));
        $previous = $_ENV;
        $_ENV['CMS_EXTENSION_LIFECYCLE_DIR'] = $fence;
        try {
            $this->lock = new ModuleOperationLock($this->area, exclusive: true);
        } finally {
            $_ENV = $previous;
        }
        $this->lock->closeWriters(self::OPERATION);
        $this->local = new AuthorityFiles($this->area . '/local', posix_geteuid());
        $this->independent = new AuthorityFiles($this->area . '/independent', posix_geteuid());
        $this->trust = new ProtectedTrustStore($this->area . '/state', $this->area . '/anchor');
        $this->committed = $this->policy(1);
        $this->authority = $this->authorityFor($this->committed);
        $this->authority->provisionInitial($this->committed, $this->lock, $this->trust);
    }

    protected function tearDown(): void
    {
        unset($this->lock);
        if (!isset($this->area) || !is_dir($this->area)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->area, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->area);
    }

    public function testInitialPublicationResumesItsExactMode(): void
    {
        self::assertTrue(unlink($this->area . '/local/mode.json'));
        $this->authority->provisionInitial($this->committed, $this->lock, $this->trust);
        self::assertSame($this->committed->bytes, $this->authority->current()->bytes);
        self::assertSame(1, $this->trust->load()->revision);
    }

    public function testInitialConfirmationRequiresIndependentlyRetainedPolicy(): void
    {
        $file = $this->area . '/independent/' . hash('sha256', $this->committed->bytes) . '.json';
        self::assertTrue(unlink($file));

        $this->expectException(ModuleBootFailure::class);
        $this->expectExceptionMessage('participation_unavailable');
        $this->authority->confirmInitial($this->committed, $this->trust);
    }

    public function testInitialFenceCannotCloseAgainAfterAuthorizedOpening(): void
    {
        $digest = hash('sha256', 'fixture participation proof');
        $this->lock->bindRecovery(self::OPERATION, $digest, $digest, $digest);
        $this->lock->writeRestoreRecord(self::OPERATION, 'participation-authorized', ['proof' => $digest]);
        $this->lock->closeWriters(self::OPERATION);
        self::assertSame(self::OPERATION, $this->lock->writersClosedFor());
        $this->lock->reopenWriters(self::OPERATION);
        self::assertNull($this->lock->writersClosedFor());

        $this->expectException(ModuleBootFailure::class);
        $this->expectExceptionMessage('extension_writer_fence_conflict');
        $this->lock->closeWriters(self::OPERATION);
    }

    public function testReconcileRestoresOnlyTheMarkerAndRetryCommitsOnce(): void
    {
        $next = $this->policy(2);
        $anchor = $this->trust->load();
        $committedRecord = $this->independent->bytes('publication.json', 1_024);
        $publishedMarker = $this->authority->publicationMarker();
        $this->authority->beginMetadataAcceptance(hash('sha256', 'fixture metadata'), $this->lock);
        $metadataMarker = $this->authority->publicationMarker();
        self::assertNotSame($publishedMarker, $metadataMarker);
        $this->interruptPublication($next);
        self::assertNotSame($metadataMarker, $this->authority->publicationMarker());
        $pending = $this->independent->bytes('publication.json', 1_024);
        self::assertNotSame($committedRecord, $pending);
        self::assertSame($anchor->sha256, $this->trust->load()->sha256);
        $before = $this->inventory();

        self::assertSame($this->committed->bytes, $this->authority->reconcile($this->lock, $this->trust)->bytes);
        self::assertSame($committedRecord, $this->independent->bytes('publication.json', 1_024));
        self::assertSame($metadataMarker, $this->authority->publicationMarker());
        $after = $this->inventory();
        unset($before['independent/publication.json'], $after['independent/publication.json']);
        self::assertSame($before, $after);
        self::assertSame(self::OPERATION, $this->lock->writersClosedFor());
        self::assertSame($this->committed->bytes, $this->authority->current()->bytes);

        $this->authority->publish($next, 1, $this->lock, $this->trust);
        $recovered = $this->trust->load();
        self::assertSame($anchor->revision + 1, $recovered->revision);
        self::assertSame($pending, $this->local->bytes('mode.json', 1_024));
        self::assertSame($next->bytes, $this->authority->current()->bytes);
        $this->authority->publish($next, 2, $this->lock, $this->trust);
        self::assertSame($recovered->revision, $this->trust->load()->revision);
        self::assertSame($recovered->sha256, $this->trust->load()->sha256);
    }

    public function testCommittedPolicyStillRepairsLaggingProjections(): void
    {
        $next = $this->policy(2);
        $old = $this->independent->bytes('latest.json', 1_024);
        $this->interruptPublication($next, afterCommit: true);
        $anchor = $this->trust->load();
        $pending = $this->independent->bytes('publication.json', 1_024);
        self::assertNotSame($old, $pending);
        self::assertSame($old, $this->independent->bytes('latest.json', 1_024));
        self::assertSame($old, $this->local->bytes('mode.json', 1_024));

        self::assertSame($next->bytes, $this->authority->reconcile($this->lock, $this->trust)->bytes);
        self::assertSame($pending, $this->independent->bytes('latest.json', 1_024));
        self::assertSame($pending, $this->local->bytes('mode.json', 1_024));
        self::assertSame($next->bytes, $this->authority->current()->bytes);
        self::assertSame($anchor->sha256, $this->trust->load()->sha256);
        self::assertSame(self::OPERATION, $this->lock->writersClosedFor());
    }

    #[DataProvider('missingEvidence')]
    public function testMissingPublicationEvidenceLeavesPointersUntouched(string $directory, string $file): void
    {
        $next = $this->policy(2);
        $this->interruptPublication($next);
        $name = match ($file) {
            'committed' => hash('sha256', $this->committed->bytes) . '.json',
            'next' => hash('sha256', $next->bytes) . '.json',
            default => $file,
        };
        self::assertTrue(unlink($this->area . '/' . $directory . '/' . $name));

        $this->assertReconcileRefuses('participation_unavailable');
    }

    /** @return iterable<string,array{string,string}> */
    public static function missingEvidence(): iterable
    {
        yield 'publication marker' => ['independent', 'publication.json'];
        yield 'latest projection' => ['independent', 'latest.json'];
        yield 'local mode' => ['local', 'mode.json'];
        yield 'local committed snapshot' => ['local', 'committed'];
        yield 'independent committed snapshot' => ['independent', 'committed'];
        yield 'local next snapshot' => ['local', 'next'];
        yield 'independent next snapshot' => ['independent', 'next'];
    }

    #[DataProvider('invalidMarkers')]
    public function testInvalidMarkerLeavesPointersUntouched(string $bytes, string $reason): void
    {
        $this->interruptPublication($this->policy(2));
        $this->independent->publish('publication.json', $bytes);

        $this->assertReconcileRefuses($reason);
    }

    /** @return iterable<string,array{string,string}> */
    public static function invalidMarkers(): iterable
    {
        yield 'malformed' => ['{}', 'participation_unavailable'];
        $record = [
            'format' => 1,
            'installationId' => self::INSTALLATION,
            'profileId' => self::PROFILE,
            'policyGeneration' => 2,
            'policySha256' => hash('sha256', 'fixture pointer'),
        ];
        $codec = new EnvelopeCodec();
        yield 'another installation' => [$codec->encode((object) (['installationId' => str_repeat('c', 32)] + $record)), 'participation_unavailable'];
        yield 'another profile' => [$codec->encode((object) (['profileId' => 'different-fixture'] + $record)), 'participation_unavailable'];
        yield 'same generation' => [$codec->encode((object) (['policyGeneration' => 1] + $record)), 'participation_stale'];
        yield 'generation gap' => [$codec->encode((object) (['policyGeneration' => 3] + $record)), 'participation_stale'];
    }

    public function testNeitherReleaseCanUseMarkerRecoveryAcrossDeployments(): void
    {
        $qualification = get_object_vars($this->committed->body->scope->qualification);
        $source = $qualification['releaseSha256'];
        $qualification['releaseSha256'] = hash('sha256', 'another fixture release');
        $next = $this->policy(2, [
            'deploymentAuthority' => hash('sha256', 'another fixture deployment'),
            'qualification' => (object) $qualification,
        ]);
        $targetAuthority = $this->authorityFor($next);
        $this->interruptPublication($next, authority: $targetAuthority, previousRelease: $source);

        $this->assertReconcileRefuses('participation_release_mismatch');
        $this->assertReconcileRefuses('participation_release_mismatch', $targetAuthority);
    }

    public function testMismatchedTrustPendingCannotUseMarkerRecovery(): void
    {
        $this->interruptPublication($this->policy(2));
        $marker = $this->independent->bytes('publication.json', 1_024);
        self::assertIsString($marker);
        $revision = $this->trust->load()->revision + 1;
        $snapshot = json_encode(['revision' => $revision, 'state' => json_decode($marker, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $snapshot);
        foreach ([
            'state/' . $digest . '.json' => $snapshot,
            'anchor/pending' => json_encode(['revision' => $revision, 'sha256' => $digest], JSON_THROW_ON_ERROR),
        ] as $file => $bytes) {
            $path = $this->area . '/' . $file;
            self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
            self::assertTrue(chmod($path, 0600));
        }

        $this->assertReconcileRefuses('trust_state_interrupted', error: ProtocolError::class);
    }

    public function testRecoveryChecksExistingContinuityRules(): void
    {
        $next = $this->policy(2, ['repositoryId' => 'different-fixture']);
        $digest = hash('sha256', $next->bytes);
        $this->local->publish($digest . '.json', $next->bytes);
        $this->independent->publish($digest . '.json', $next->bytes);
        $this->independent->publish('publication.json', (new EnvelopeCodec())->encode((object) [
            'format' => 1,
            'installationId' => self::INSTALLATION,
            'profileId' => self::PROFILE,
            'policyGeneration' => 2,
            'policySha256' => $digest,
        ]));

        $this->assertReconcileRefuses('participation_stale');
    }

    /** @param array<string,mixed> $scope */
    private function policy(int $generation, array $scope = []): PolicySnapshot
    {
        return PolicySnapshot::issue(self::INSTALLATION, self::PROFILE, $generation, (object) ($scope + [
            'publisherId' => 'codemonster',
            'repositoryId' => 'fixture',
            'deploymentAuthority' => hash('sha256', 'fixture deployment'),
            'qualification' => (object) [
                'cmsVersion' => '1.1.0',
                'releaseSha256' => hash('sha256', 'fixture release'),
                'composerLockSha256' => hash('sha256', 'fixture composer lock'),
                'packageLockSha256' => hash('sha256', 'fixture package lock'),
                'protocolCapabilities' => ['ann-007', 'ann-008-free', 'participation-v1'],
                'siteProfileId' => self::PROFILE,
            ],
        ]), [], null);
    }

    private function authorityFor(PolicySnapshot $policy): ParticipationAuthority
    {
        return new ParticipationAuthority(
            $this->local,
            $this->independent,
            self::INSTALLATION,
            self::PROFILE,
            $policy->body->scope->deploymentAuthority,
            get_object_vars($policy->body->scope->qualification),
        );
    }

    private function interruptPublication(
        PolicySnapshot $next,
        bool $afterCommit = false,
        ?ParticipationAuthority $authority = null,
        ?string $previousRelease = null,
    ): void {
        $fault = $this->createMock(TrustStore::class);
        $fault->method('load')->willReturnCallback($this->trust->load(...));
        $fault->expects(self::once())->method('advance')->willReturnCallback(function (TrustSnapshot $expected, array $state) use ($afterCommit): never {
            if ($afterCommit) {
                $this->trust->advance($expected, $state);
            }
            throw new RuntimeException('fixture publication interrupted');
        });
        try {
            ($authority ?? $this->authority)->publish($next, 1, $this->lock, $fault, $previousRelease);
            self::fail('The fixture must stop at the trust advance boundary.');
        } catch (RuntimeException $error) {
            self::assertSame('fixture publication interrupted', $error->getMessage());
        }
    }

    /** @param class-string<RuntimeException> $error */
    private function assertReconcileRefuses(string $reason, ?ParticipationAuthority $authority = null, string $error = ModuleBootFailure::class): void
    {
        $before = $this->inventory();
        try {
            ($authority ?? $this->authority)->reconcile($this->lock, $this->trust);
            self::fail('Unproven publication recovery must stop.');
        } catch (RuntimeException $failure) {
            self::assertInstanceOf($error, $failure);
            self::assertSame($reason, $failure->getMessage());
        }
        self::assertSame($before, $this->inventory());
        self::assertSame(self::OPERATION, $this->lock->writersClosedFor());
    }

    /** @return array<string,array{int,int,string|false}> */
    private function inventory(): array
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->area, FilesystemIterator::SKIP_DOTS));
        $inventory = [];
        foreach ($files as $file) {
            $path = $file->getPathname();
            clearstatcache(true, $path);
            $inventory[substr($path, strlen($this->area) + 1)] = [$file->getInode(), $file->getPerms(), hash_file('sha256', $path)];
        }
        ksort($inventory);

        return $inventory;
    }
}
