<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Tests;

use Closure;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use Codemonster\Distribution\Config;
use Codemonster\Distribution\Continuity\AuditDirectories;
use Codemonster\Distribution\Continuity\DecisionAudit;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\OperationAuditLog;
use Codemonster\Distribution\Continuity\Publication;
use Codemonster\Distribution\Continuity\Retention;
use Codemonster\Distribution\Continuity\TerminalDecision;
use Codemonster\Distribution\Continuity\WitnessPublisher;
use Codemonster\Distribution\Continuity\WitnessedDenial;
use Codemonster\Distribution\Licensing\HolderDirectory;
use Codemonster\Distribution\Licensing\HolderPrincipal;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use stdClass;

final class HolderDirectoryTest extends TestCase
{
    /** Run against an empty, disposable MySQL instance. The test only provisions new schemas. */
    public function testCredentialLifecycleAndAuditThroughIndependentWitness(): void
    {
        $dsn = getenv('ANNABEL_DISTRIBUTION_TEST_DSN');
        $passwordFile = getenv('ANNABEL_DISTRIBUTION_TEST_PASSWORD_FILE');
        if ($dsn === false || $passwordFile === false) {
            self::markTestSkipped('Requires a disposable MySQL instance.');
        }
        $password = trim(file_get_contents($passwordFile));
        $db = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $witnessDb = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        sodium_memzero($password);
        $db->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/001_initial.sql'));

        $temporary = realpath(sys_get_temp_dir()) . '/distribution-holder-test-' . bin2hex(random_bytes(16));
        mkdir($temporary, 0700);
        mkdir($temporary . '/state', 0700);
        mkdir($temporary . '/anchor', 0700);
        $previousLog = ini_set('error_log', $temporary . '/audit.log');
        try {
            $this->exerciseLifecycle($db, $witnessDb, $temporary);
        } finally {
            ini_set('error_log', $previousLog);
            foreach (glob($temporary . '/*/*') as $path) {
                unlink($path);
            }
            if (is_file($temporary . '/audit.log')) {
                unlink($temporary . '/audit.log');
            }
            rmdir($temporary . '/state');
            rmdir($temporary . '/anchor');
            rmdir($temporary);
        }
    }

    public function testOperatorAuditAppendsRedactedRecordsInItsOwnStream(): void
    {
        $temporary = realpath(sys_get_temp_dir()) . '/distribution-audit-test-' . bin2hex(random_bytes(16));
        mkdir($temporary, 0700);
        try {
            $log = new OperationAuditLog($temporary);
            $secret = bin2hex(random_bytes(32));
            $denied = new DecisionAudit('commercial', 'approve', $log->append(...));
            $denied->refused(new ProtocolError($secret));
            $denied->refused(new ProtocolError('not_allowed'));
            $replayed = new DecisionAudit('commercial', 'holder_revoke', $log->append(...));
            $replayed->replay();

            $paths = glob($temporary . '/operation-*.log');
            $bytes = implode('', array_map(file_get_contents(...), $paths));
            self::assertSame(2, substr_count($bytes, "distribution_decision "));
            self::assertStringContainsString('"reason":"unavailable"', $bytes);
            self::assertStringContainsString('"result":"unchanged"', $bytes);
            self::assertStringNotContainsString($secret, $bytes);
            foreach ($paths as $path) {
                self::assertSame(0600, fileperms($path) & 0777);
            }
        } finally {
            foreach (glob($temporary . '/*') as $path) {
                unlink($path);
            }
            rmdir($temporary);
        }
    }

    public function testAuditDirectoriesResolveToSeparateProtectedSiblings(): void
    {
        $temporary = realpath(sys_get_temp_dir()) . '/distribution-audit-paths-' . bin2hex(random_bytes(16));
        mkdir($temporary, 0700);
        $access = $temporary . '/audit';
        $operations = $temporary . '/operation-audit';
        mkdir($access, 0700);
        mkdir($operations, 0700);
        mkdir($access . '/nested', 0700);
        file_put_contents($temporary . '/commercial.json', json_encode(['auditDirectory' => $access], JSON_THROW_ON_ERROR));
        try {
            $paths = (new Config($temporary . '/commercial.json'))->auditDirectories();
            self::assertSame($access, $paths->access);
            self::assertSame($operations, $paths->operations);
            $this->reject('audit_unavailable', static fn () => new AuditDirectories($access, $access));
            $this->reject('audit_unavailable', static fn () => new AuditDirectories($access, $access . '/nested'));
            $this->reject('audit_unavailable', static fn () => new AuditDirectories($access . '/nested', $access));
            chmod($operations, 0770);
            $this->reject('audit_unavailable', static fn () => (new OperationAuditLog($operations))->append('fixture'));
            self::assertSame([], glob($operations . '/*'));
        } finally {
            unlink($temporary . '/commercial.json');
            rmdir($access . '/nested');
            rmdir($access);
            rmdir($operations);
            rmdir($temporary);
        }
    }

    private function exerciseLifecycle(PDO $db, PDO $witnessDb, string $temporary): void
    {
        $clock = new class implements ClockInterface {
            public int $timestamp = 1_900_000_000;
            public ?int $stepAfterSample = null;

            public function now(): DateTimeImmutable
            {
                $sample = $this->timestamp;
                if ($this->stepAfterSample !== null) {
                    $this->timestamp = $this->stepAfterSample;
                    $this->stepAfterSample = null;
                }

                return new DateTimeImmutable('@' . $sample);
            }
        };
        $local = new ProtectedTrustStore($temporary . '/state', $temporary . '/anchor');
        $publisher = new WitnessPublisher($local, new Journal($witnessDb, $local, $clock, 'test-service'));
        $witness = new class ($publisher) implements TrustStore {
            public bool $failAdvance = false;

            public function __construct(private readonly WitnessPublisher $publisher)
            {
            }

            public function load(): TrustSnapshot
            {
                return $this->publisher->publish(['action' => 'load']);
            }

            public function provision(array $state): TrustSnapshot
            {
                return $this->publisher->publish(['action' => 'provision', 'point' => $state]);
            }

            public function advance(TrustSnapshot $expected, array $state): TrustSnapshot
            {
                if ($this->failAdvance) {
                    throw new ProtocolError('continuity_unavailable');
                }

                return $this->publisher->publish(['action' => 'advance', 'point' => $state, 'revision' => $expected->revision,
                    'sha256' => $expected->sha256]);
            }
        };
        $journal = new Journal($db, $witness, $clock, 'test-service');
        $directory = new HolderDirectory($journal, $clock, true);
        $journal->provision();
        $holder = bin2hex(random_bytes(16));
        $other = bin2hex(random_bytes(16));
        $legacy = bin2hex(random_bytes(32));
        $active = bin2hex(random_bytes(32));
        $recovered = bin2hex(random_bytes(32));
        $oldVerifier = hash('sha256', $legacy);

        $journal->change('authorization', hash('sha256', 'holder:' . $holder), null,
            static function (stdClass $state) use ($holder, $oldVerifier): Publication {
                $state->holders->$holder = $oldVerifier;
                $state->approvals->test = (object) ['holder' => $holder, 'state' => 'pending'];
                $state->licenses->test = (object) ['holder' => $holder];
                $state->downloads->test = (object) ['licenseId' => 'test', 'state' => 'open'];
                return new Publication();
            });
        self::assertSame(['generation' => 0, 'issuedAt' => null, 'expiresAt' => null, 'state' => 'legacy'], $directory->inspect($holder));
        $this->reject('not_allowed', static fn () => $directory->identify($legacy));
        $this->reject('conflict', static fn () => $directory->rotate($holder, 0, $legacy));

        $directory->rotate($holder, 0, $active, 60);
        self::assertSame(1, $directory->identify($active)->generation);
        self::assertSame(['closed', 'closed'], $journal->inspect(static fn (stdClass $state): array => [
            $state->approvals->test->state, $state->downloads->test->state,
        ]));
        $credential = $directory->inspect($holder);
        $head = $witness->load();
        $clock->timestamp += 30;
        $directory->rotate($holder, 0, $active, 60);
        self::assertSame($head->sha256, $witness->load()->sha256);
        self::assertSame($credential, $directory->inspect($holder));
        $terminalRef = (new HolderPrincipal($holder, 1))->expiryRef();
        $terminalAudit = new DecisionAudit('credential_verifier', 'holder_expire');
        $terminalAudit->credential($holder, 1);
        $terminal = new TerminalDecision($terminalRef, $terminalAudit, $clock->timestamp, true);
        $this->reject('continuity_unavailable', static fn () => $journal->change(
            'authorization',
            $terminalRef,
            null,
            static fn () => new Publication(terminal: $terminal),
        ));
        self::assertSame($head->sha256, $witness->load()->sha256);
        $this->reject('conflict', static fn () => $directory->register($other, $legacy));
        $this->reject('invalid_document_integer', static fn () => $directory->register($other, $recovered, HolderDirectory::MAX_VALIDITY + 1));
        $this->reject('clock_discrepancy', static fn () => (new HolderDirectory($journal, $clock, false))->identify($active));

        $clock->timestamp += 29;
        $oldPrincipal = $directory->identify($active);
        self::assertSame($holder, $oldPrincipal->id);
        $clock->timestamp++;
        $cutoff = $clock->timestamp;
        $clock->stepAfterSample = $cutoff - 29;
        $beforeExpiry = $witness->load();
        $attempt = new DecisionAudit('holder', 'status');
        $attempt->authenticate($holder, $oldPrincipal->generation);
        $expiry = $this->witnessed(static fn () => $journal->change('activation', hash('sha256', 'cutoff'), hash('sha256', 'exact-request'),
            static function (stdClass $state) use ($oldPrincipal, $clock): Publication {
                $decision = $oldPrincipal->authorize($state, $clock->now()->getTimestamp());
                self::assertInstanceOf(TerminalDecision::class, $decision);

                return new Publication(terminal: $decision);
            }, $attempt));
        self::assertSame($oldPrincipal->expiryRef(), $expiry->decisionRef);
        self::assertSame($cutoff - 29, $clock->timestamp);
        self::assertSame($beforeExpiry->state['journalSeq'] + 1, $witness->load()->state['journalSeq']);
        self::assertSame('expired', $directory->inspect($holder)['state']);
        $deniedAgain = $this->witnessed(static fn () => $directory->identify($active));
        self::assertSame($expiry->decisionRef, $deniedAgain->decisionRef);
        $unidentified = new DecisionAudit('unidentified', 'status');
        $unidentified->refused($deniedAgain);
        $oldProjection = $db->query('SELECT checkpoint, projection FROM distribution_state.projection')->fetch(PDO::FETCH_ASSOC);

        $witness->failAdvance = true;
        $this->reject('continuity_unavailable', static fn () => $directory->rotate($holder, 1, $recovered));
        $this->reject('continuity_unavailable', static fn () => $directory->identify($recovered));
        $witness->failAdvance = false;
        $journal->reconcile(false);
        self::assertSame(2, $directory->identify($recovered)->generation);
        $this->reject('not_allowed', static fn () => $journal->change('authorization', hash('sha256', 'stale-principal'), null,
            static fn (stdClass $state) => new Publication($oldPrincipal->authorize($state, $clock->timestamp))));
        $this->reject('conflict', static fn () => $directory->revoke($holder, 1));
        $directory->revoke($holder, 2);
        $head = $witness->load();
        $directory->revoke($holder, 2);
        self::assertSame($head->sha256, $witness->load()->sha256);
        self::assertSame('revoked', $directory->inspect($holder)['state']);
        $this->reject('not_allowed', static fn () => $directory->identify($recovered));

        $db->prepare('UPDATE distribution_state.projection SET checkpoint = ?, projection = ? WHERE slot = 1')
            ->execute([$oldProjection['checkpoint'], $oldProjection['projection']]);
        $this->reject('continuity_unavailable', static fn () => $directory->identify($recovered));
        self::assertSame($head->state['journalSeq'], $journal->reconcile(true));
        self::assertSame('revoked', $directory->inspect($holder)['state']);
        $this->reject('not_allowed', static fn () => $directory->identify($recovered));
        self::assertSame($head->sha256, $witness->load()->sha256);

        $events = $db->query('SELECT event_bytes, delta_bytes FROM distribution_continuity.events ORDER BY sequence')->fetchAll(PDO::FETCH_ASSOC);
        $decoded = array_map(static fn (array $row): array => json_decode($row['event_bytes'], true, flags: JSON_THROW_ON_ERROR), $events);
        self::assertSame(1, $decoded[0]['format']);
        self::assertSame(['holder_rotate', 'holder_expire', 'holder_rotate', 'holder_revoke'],
            array_column(array_column(array_slice($decoded, 1), 'audit'), 'action'));
        foreach (array_slice($decoded, 1) as $event) {
            self::assertSame(2, $event['format']);
            self::assertSame('committed', $event['audit']['result']);
            self::assertSame(hash('sha256', 'holder:' . $holder), $event['audit']['scopeRef']);
        }
        $expiryEvent = $decoded[2];
        self::assertSame($expiry->decisionRef, $expiryEvent['operationId']);
        self::assertSame('authorization', $expiryEvent['stream']);
        self::assertSame(hash('sha256', 'exact-request'), $expiryEvent['requestSha256']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $cutoff), $expiryEvent['committedAt']);
        $log = file_get_contents($temporary . '/audit.log');
        self::assertStringContainsString('"decisionRef":"' . $expiry->decisionRef . '"', $log);
        self::assertStringContainsString('"actorRole":"unidentified","action":"status","actorRef":null', $log);
        self::assertStringContainsString('"action":"holder_rotate"', $log);
        self::assertStringContainsString('"result":"unavailable"', $log);
        self::assertStringContainsString('"reason":"conflict"', $log);
        foreach ([$legacy, $active, $recovered] as $credential) {
            self::assertStringNotContainsString($credential, $log . json_encode($events, JSON_THROW_ON_ERROR));
        }

        $short = bin2hex(random_bytes(32));
        $directory->register($other, $short, 5);
        $head = $witness->load();
        $directory->register($other, $short, 5);
        self::assertSame($head->sha256, $witness->load()->sha256);
        self::assertSame(1, $directory->identify($short)->generation);
        $clock->timestamp += 34;
        $clock->stepAfterSample = $clock->timestamp - 10;
        $witness->failAdvance = true;
        $before = $witness->load();
        $this->reject('continuity_unavailable', static fn () => $directory->identify($short));
        self::assertSame($before->sha256, $witness->load()->sha256);
        $this->reject('continuity_unavailable', static fn () => $directory->identify($short));
        $witness->failAdvance = false;
        self::assertSame($before->state['journalSeq'] + 1, $journal->reconcile(false));
        $shortExpiry = $this->witnessed(static fn () => $directory->identify($short));
        self::assertSame((new HolderPrincipal($other, 1))->expiryRef(), $shortExpiry->decisionRef);
        self::assertSame('expired', $directory->inspect($other)['state']);

        $clock->timestamp += 60;
        $head = $witness->load();
        $this->exerciseRetention($journal, $clock, $temporary);
        self::assertSame($head->sha256, $witness->load()->sha256);
        $this->exerciseProjectionBytes($db, $journal, $witness, $clock);
    }

    private function exerciseProjectionBytes(PDO $db, Journal $journal, TrustStore $witness, ClockInterface $clock): void
    {
        $codec = new EnvelopeCodec();
        $journal->change('authorization', hash('sha256', 'projection-fixture'), null, static function (stdClass $state): Publication {
            $state->operations->{'projection-deep'} = (object) ['value' => (object) ['serial' => 1]];
            $state->operations->{'projection-empty'} = new stdClass();
            $state->operations->{'projection-null'} = (object) ['value' => null];
            $state->operations->{'projection-reordered'} = (object) ['last' => 1, 'first' => null];
            $state->operations->{'projection-stable'} = (object) ['nullable' => null, 'serial' => 1];

            return new Publication();
        });
        $before = $db->query('SELECT projection FROM distribution_state.projection')->fetchColumn();
        $head = $witness->load()->state;

        $mutation = static function (stdClass $state): Publication {
            $state->operations->{'projection-deep'}->value->serial = 2;
            $state->operations->{'projection-empty'} = [];
            $state->operations->{'projection-null'} = false;
            $state->operations->{'projection-reordered'} = (object) ['last' => 1.0, 'first' => null];

            return new Publication('accepted', 'durable fixture response');
        };
        $expectedState = json_decode($before, false, 33, JSON_THROW_ON_ERROR);
        $mutation($expectedState);
        $after = $codec->encode($expectedState);
        $afterSha256 = hash('sha256', $after);
        $delta = $codec->encode((object) [
            'before' => hash('sha256', $before), 'after' => $afterSha256,
            'changes' => [
                (object) ['map' => 'operations', 'key' => 'projection-deep',
                    'before' => hash('sha256', '{"value":{"serial":1}}'), 'after' => (object) ['value' => (object) ['serial' => 2]]],
                (object) ['map' => 'operations', 'key' => 'projection-empty', 'before' => hash('sha256', '{}'), 'after' => []],
                (object) ['map' => 'operations', 'key' => 'projection-null', 'before' => hash('sha256', '{"value":null}'), 'after' => false],
            ],
        ]);
        $operationId = hash('sha256', 'projection-change');
        $digest = hash('sha256', 'projection-request');
        $result = 'durable fixture response';
        $seq = $head['journalSeq'] + 1;
        $event = (object) [
            'format' => 1, 'serviceId' => 'test-service', 'journalSeq' => $seq,
            'previousSha256' => $head['eventSha256'], 'stream' => 'authorization',
            'operationId' => $operationId, 'requestSha256' => $digest, 'committedAt' => $clock->now()->format('Y-m-d\TH:i:s\Z'),
            'deltaRef' => (object) ['sha256' => hash('sha256', $delta), 'bytes' => strlen($delta)],
            'resultRef' => (object) ['sha256' => hash('sha256', $result), 'bytes' => strlen($result)],
        ];
        $eventBytes = $codec->encode($event);
        $expected = array_replace($head, [
            'journalSeq' => $seq, 'eventSha256' => hash('sha256', $eventBytes), 'projectionSha256' => $afterSha256,
            'blobSetSha256' => hash('sha256', $codec->encode([$head['blobSetSha256'], $event->deltaRef, $event->resultRef])),
        ]);

        self::assertSame('accepted', $journal->change('authorization', $operationId, $digest, $mutation));
        $stored = $db->query('SELECT event_bytes, delta_bytes, result_bytes FROM distribution_continuity.events ORDER BY sequence DESC LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['event_bytes' => $eventBytes, 'delta_bytes' => $delta, 'result_bytes' => $result], $stored);
        self::assertSame(
            ['checkpoint' => $codec->encode((object) $expected), 'projection' => $after],
            $db->query('SELECT checkpoint, projection FROM distribution_state.projection')->fetch(PDO::FETCH_ASSOC),
        );
        self::assertSame('accepted', $journal->change('authorization', $operationId, $digest, $mutation));
        $this->reject('continuity_unavailable', static fn () => $journal->change(
            'authorization',
            hash('sha256', 'invalid-deletion'),
            null,
            static function (stdClass $state): Publication {
                unset($state->operations->{'projection-deep'});

                return new Publication();
            },
        ));
        self::assertSame($seq, $journal->reconcile(false));
        self::assertSame($codec->encode((object) $expected), $codec->encode((object) $witness->load()->state));
    }

    private function exerciseRetention(Journal $journal, ClockInterface $clock, string $temporary): void
    {
        $access = $temporary . '/audit';
        $operations = $temporary . '/operation-audit';
        mkdir($access, 0700);
        mkdir($operations, 0700);
        $now = $clock->now()->getTimestamp();
        $oldAccess = 'access-' . gmdate('Y-m-d', $now - 15 * 86_400) . '.log';
        $keepAccess = 'access-' . gmdate('Y-m-d', $now - 14 * 86_400) . '.log';
        $oldOperation = 'operation-' . gmdate('Y-m-d', $now - 91 * 86_400) . '.log';
        $keepOperation = 'operation-' . gmdate('Y-m-d', $now - 90 * 86_400) . '.log';
        $contents = [
            "$access/$oldAccess", "$access/$keepAccess", "$access/$oldOperation",
            "$operations/$oldOperation", "$operations/$keepOperation", "$operations/$oldAccess",
        ];
        try {
            foreach ($contents as $file) {
                file_put_contents($file, 'synthetic dated record');
            }
            $result = (new Retention($journal, $clock))->prune(new AuditDirectories($access, $operations));
            self::assertSame(['approvals' => 0, 'receipts' => 0, 'logs' => 2], $result);
            foreach (["$access/$oldAccess", "$operations/$oldOperation"] as $file) {
                self::assertFileDoesNotExist($file);
            }
            foreach (["$access/$keepAccess", "$access/$oldOperation", "$operations/$keepOperation", "$operations/$oldAccess"] as $file) {
                self::assertFileExists($file);
            }
        } finally {
            foreach ($contents as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($access);
            rmdir($operations);
        }
    }

    private function witnessed(Closure $call): WitnessedDenial
    {
        try {
            $call();
            self::fail('The expired credential was accepted.');
        } catch (WitnessedDenial $denial) {
            self::assertSame('not_allowed', $denial->getMessage());

            return $denial;
        }
    }

    private function reject(string $expected, Closure $call): void
    {
        try {
            $call();
            self::fail('The unauthorized operation completed.');
        } catch (ProtocolError $failure) {
            self::assertSame($expected, $failure->getMessage());
        }
    }
}
