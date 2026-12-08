<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Closure;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\TrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use PDO;
use Psr\Clock\ClockInterface;
use stdClass;
use Throwable;

/** One connection and one InnoDB commit across the two owned schemas. */
final readonly class Journal
{
    private const MAPS = ['roots', 'metadata', 'targets', 'licenses', 'approvals', 'downloads', 'operations', 'time', 'holders'];
    private const MAX_BYTES = 16_000_000;

    private EnvelopeCodec $codec;

    public function __construct(private PDO $db, private TrustStore $witness, private ClockInterface $clock, private string $serviceId)
    {
        Wire::segment($serviceId);
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || $db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new ProtocolError('continuity_unavailable');
        }
        $this->codec = new EnvelopeCodec();
    }

    /** Explicit operator provisioning of empty schemas and an empty independent authority. */
    public function provision(): void
    {
        $state = self::emptyState();
        $checkpoint = $this->genesis($state);
        $this->transaction(function () use ($state, $checkpoint): void {
            if ($this->row() !== false || $this->tail() !== 0) {
                throw new ProtocolError('continuity_already_provisioned');
            }
            $sql = $this->db->prepare('INSERT INTO distribution_state.projection (slot, checkpoint, projection) VALUES (1, ?, ?)');
            $sql->execute([$this->codec->encode((object) $checkpoint), $this->codec->encode($state)]);
        });
        $this->witness->provision($checkpoint);
    }

    /**
     * @template T
     * @param Closure(stdClass): T $reader
     * @return T
     */
    public function inspect(Closure $reader): mixed
    {
        return $this->transaction(function () use ($reader): mixed {
            [, $state] = $this->confirmed(write: false);

            return $reader($state);
        });
    }

    /**
     * Witness-side read of a committed checkpoint. A plain SELECT deliberately
     * takes no row lock while clients may hold the global lock and load the witness.
     * @param array<string,mixed> $point
     */
    public function committed(array $point, ?string $previous = null): bool
    {
        $row = $this->db->query('SELECT checkpoint, projection FROM distribution_state.projection WHERE slot = 1')->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['checkpoint'] !== $this->codec->encode((object) $point)
            || ($point['serviceId'] ?? null) !== $this->serviceId || ($point['format'] ?? null) !== 1
            || ($point['projectionSha256'] ?? null) !== hash('sha256', $row['projection'])
        ) {
            return false;
        }
        $sequence = $this->tail();
        if ($sequence !== ($point['journalSeq'] ?? null)) {
            return false;
        }
        if ($sequence === 0) {
            return $this->codec->encode((object) $point) === $this->codec->encode((object) $this->genesis(self::emptyState()));
        }
        $select = $this->db->prepare('SELECT event_bytes FROM distribution_continuity.events WHERE sequence = ?');
        $select->execute([$sequence]);
        $event = $select->fetchColumn();

        return is_string($event) && hash('sha256', $event) === ($point['eventSha256'] ?? null)
            && ($previous === null || ($this->object($event)->previousSha256 ?? null) === $previous);
    }

    /** @param Closure(stdClass): Publication $operation */
    public function change(
        string $stream,
        string $operationId,
        ?string $requestDigest,
        Closure $operation,
        ?DecisionAudit $audit = null,
    ): mixed {
        Wire::includes($stream, ['metadata', 'release', 'license', 'activation', 'authorization']);
        Wire::digest($operationId);
        if ($requestDigest !== null) {
            Wire::digest($requestDigest);
        }
        $audit?->operation($operationId, $requestDigest);
        try {
            [$publication, $witness, $next] = $this->transaction(function () use ($stream, $operationId, $requestDigest, $operation, $audit): array {
                [$witness, $state, $checkpoint, $confirmedBytes] = $this->confirmed();
                $publication = $operation($state);
                $terminal = $publication->terminal;
                $projection = $this->codec->encode($state);
                if ($projection === $confirmedBytes) {
                    if ($terminal !== null) {
                        throw new ProtocolError('continuity_unavailable');
                    }

                    return [$publication, $witness, null];
                }

                $projectionSha256 = hash('sha256', $projection);
                $delta = $this->delta($this->state($confirmedBytes), $state, $checkpoint->projectionSha256, $projectionSha256);
                $eventAudit = $terminal?->audit ?? $audit;
                $decisionTime = $terminal?->decidedAt ?? $this->clock->now()->getTimestamp();
                $deltaBytes = $this->bounded($this->codec->encode($delta));
                $event = (object) [
                    'format' => $eventAudit === null ? 1 : 2, 'serviceId' => $this->serviceId, 'journalSeq' => $checkpoint->journalSeq + 1,
                    'previousSha256' => $checkpoint->eventSha256, 'stream' => $terminal === null ? $stream : 'authorization',
                    'operationId' => $terminal?->operationId ?? $operationId,
                    'requestSha256' => $requestDigest, 'committedAt' => gmdate('Y-m-d\TH:i:s\Z', $decisionTime),
                    'deltaRef' => self::ref($deltaBytes), 'resultRef' => $publication->durable === null ? null : self::ref($publication->durable),
                ];
                if ($eventAudit !== null) {
                    $event->audit = $eventAudit->committed();
                    DecisionAudit::checkCommitted($event->audit);
                }
                $bytes = $this->codec->encode($event);
                $new = $this->checkpoint($checkpoint, $event, $bytes, $state, $projectionSha256);
                $insert = $this->db->prepare('INSERT INTO distribution_continuity.events (sequence, event_bytes, delta_bytes, result_bytes) VALUES (?, ?, ?, ?)');
                $insert->execute([$event->journalSeq, $bytes, $deltaBytes, $publication->durable]);
                $this->save($new, $projection);

                return [$publication, $witness, $new];
            });

            if ($next !== null) {
                $this->witness->advance($witness, $next);
            } else {
                $audit?->replay();
            }
            if ($publication->terminal?->deny === true) {
                throw new WitnessedDenial($publication->terminal->operationId);
            }
        } catch (Throwable $failure) {
            $audit?->refused($failure);
            throw $failure;
        }

        return $publication->reply;
    }

    /** Replay exact immutable deltas under the existing global write fence. No signing occurs during replay. */
    public function reconcile(bool $restoreProjection): int
    {
        [$witness, $checkpoint] = $this->transaction(function () use ($restoreProjection): array {
            $projection = $this->row();
            $witness = $this->witness->load();
            $target = $this->witnessPoint($witness);
            $state = self::emptyState();
            $point = (object) $this->genesis($state);
            $witnessFound = $target->journalSeq === 0 && $this->codec->encode($target) === $this->codec->encode($point);
            $rows = $this->db->query('SELECT sequence, event_bytes, delta_bytes, result_bytes FROM distribution_continuity.events ORDER BY sequence');
            foreach ($rows as $row) {
                $event = $this->object($row['event_bytes']);
                $fields = ['format', 'serviceId', 'journalSeq', 'previousSha256', 'stream', 'operationId', 'requestSha256',
                    'committedAt', 'deltaRef', 'resultRef'];
                if (($event->format ?? null) === 2) {
                    $fields[] = 'audit';
                    DecisionAudit::checkCommitted($event->audit ?? null);
                }
                Wire::object($event, $fields);
                if (!in_array($event->format, [1, 2], true) || $event->serviceId !== $this->serviceId
                    || $event->journalSeq !== $point->journalSeq + 1 || (int) $row['sequence'] !== $event->journalSeq
                    || $event->previousSha256 !== $point->eventSha256
                    || $this->codec->encode($event->deltaRef) !== $this->codec->encode(self::ref($row['delta_bytes']))
                    || $this->codec->encode($event->resultRef) !== $this->codec->encode($row['result_bytes'] === null ? null : self::ref($row['result_bytes']))
                ) {
                    throw new ProtocolError('continuity_unavailable');
                }
                $delta = Wire::object($this->object($row['delta_bytes']), ['before', 'after', 'changes']);
                $projectionSha256 = $this->fold($state, $delta);
                $point = (object) $this->checkpoint($point, $event, $row['event_bytes'], $state, $projectionSha256);
                if ($point->journalSeq === $target->journalSeq) {
                    $witnessFound = $this->codec->encode($point) === $this->codec->encode($target);
                }
            }
            if (!$witnessFound || $point->journalSeq > $target->journalSeq + 1 || $projection === false) {
                throw new ProtocolError('continuity_unavailable');
            }
            $projectionBytes = $this->codec->encode($state);
            if ($projection['checkpoint'] !== $this->codec->encode($point) || $projection['projection'] !== $projectionBytes) {
                if (!$restoreProjection || $point->journalSeq !== $target->journalSeq) {
                    throw new ProtocolError('continuity_unavailable');
                }
                $this->save((array) $point, $projectionBytes);
            }

            return [$witness, (array) $point];
        });
        $this->witness->advance($witness, $checkpoint);

        return $checkpoint['journalSeq'];
    }

    /** @return array{TrustSnapshot,stdClass,stdClass,string} */
    private function confirmed(bool $write = true): array
    {
        $row = $this->row($write);
        $witness = $this->witness->load();
        $point = $this->witnessPoint($witness);
        if ($row === false || $row['checkpoint'] !== $this->codec->encode($point)
            || $point->projectionSha256 !== hash('sha256', $row['projection']) || $this->tail() !== $point->journalSeq
        ) {
            throw new ProtocolError('continuity_unavailable');
        }
        if ($point->journalSeq > 0) {
            $read = $this->db->prepare('SELECT event_bytes FROM distribution_continuity.events WHERE sequence = ?');
            $read->execute([$point->journalSeq]);
            $event = $read->fetchColumn();
            if (!is_string($event) || hash('sha256', $event) !== $point->eventSha256) {
                throw new ProtocolError('continuity_unavailable');
            }
        }

        return [$witness, $this->state($row['projection']), $point, $row['projection']];
    }

    private function witnessPoint(TrustSnapshot $witness): stdClass
    {
        $point = (object) $witness->state;
        if (($point->format ?? null) !== 1 || ($point->serviceId ?? null) !== $this->serviceId) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $point;
    }

    /** @return array{checkpoint:string,projection:string}|false */
    private function row(bool $write = true): array|false
    {
        $lock = $write ? 'FOR UPDATE' : 'FOR SHARE';

        return $this->db->query('SELECT checkpoint, projection FROM distribution_state.projection WHERE slot = 1 ' . $lock)->fetch(PDO::FETCH_ASSOC);
    }

    private function tail(): int
    {
        $row = $this->db->query('SELECT COUNT(*) AS count, COALESCE(MAX(sequence), 0) AS tail FROM distribution_continuity.events')->fetch(PDO::FETCH_ASSOC);
        if ((int) $row['count'] !== (int) $row['tail']) {
            throw new ProtocolError('continuity_unavailable');
        }

        return (int) $row['tail'];
    }

    /** @param array<string,mixed> $point */
    private function save(array $point, string $projection): void
    {
        $sql = $this->db->prepare('UPDATE distribution_state.projection SET checkpoint = ?, projection = ? WHERE slot = 1');
        $sql->execute([$this->codec->encode((object) $point), $this->bounded($projection)]);
    }

    private function delta(stdClass $before, stdClass $after, string $beforeSha256, string $afterSha256): stdClass
    {
        $changes = [];
        foreach (self::MAPS as $map) {
            foreach ($after->$map as $key => $value) {
                $previous = $before->$map->$key ?? null;
                // Exact PHP equality is sufficient. JCS also equates reordered objects and normalized numbers.
                if ($previous === $value || (
                    $previous instanceof stdClass && $value instanceof stdClass
                    && get_object_vars($previous) === get_object_vars($value)
                )) {
                    continue;
                }
                if ($this->codec->encode($previous) !== $this->codec->encode($value)) {
                    $changes[] = (object) ['map' => $map, 'key' => $key, 'before' => $this->hash($previous), 'after' => $value];
                }
            }
        }
        $delta = (object) ['before' => $beforeSha256, 'after' => $afterSha256, 'changes' => $changes];
        $this->fold($before, $delta);

        return $delta;
    }

    private function fold(stdClass $state, stdClass $delta): string
    {
        if ($this->hash($state) !== $delta->before) {
            throw new ProtocolError('continuity_unavailable');
        }
        foreach (Wire::list($delta->changes, 0, 100_000) as $entry) {
            $change = Wire::object($entry, ['map', 'key', 'before', 'after']);
            Wire::includes($change->map, self::MAPS);
            if ($this->hash($state->{$change->map}->{$change->key} ?? null) !== $change->before) {
                throw new ProtocolError('continuity_unavailable');
            }
            $state->{$change->map}->{$change->key} = $change->after;
        }
        $projectionSha256 = $this->hash($state);
        if ($projectionSha256 !== $delta->after) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $projectionSha256;
    }

    /** @return array<string,mixed> */
    private function checkpoint(stdClass $point, stdClass $event, string $bytes, stdClass $state, string $projectionSha256): array
    {
        return [
            'format' => 1, 'serviceId' => $this->serviceId, 'journalSeq' => $event->journalSeq,
            'eventSha256' => hash('sha256', $bytes), 'projectionSha256' => $projectionSha256,
            'rootFloors' => $state->roots->floors ?? [], 'metadataFloors' => $state->metadata->floors ?? [],
            'blobSetSha256' => $this->hash([$point->blobSetSha256, $event->deltaRef, $event->resultRef]),
        ];
    }

    /** @return array<string,mixed> */
    private function genesis(stdClass $state): array
    {
        return [
            'format' => 1, 'serviceId' => $this->serviceId, 'journalSeq' => 0, 'eventSha256' => str_repeat('0', 64),
            'projectionSha256' => $this->hash($state), 'rootFloors' => [], 'metadataFloors' => [], 'blobSetSha256' => $this->hash([]),
        ];
    }

    private static function emptyState(): stdClass
    {
        $state = new stdClass();
        foreach (self::MAPS as $map) {
            $state->$map = new stdClass();
        }

        return $state;
    }

    private function state(string $bytes): stdClass
    {
        return Wire::object($this->object($bytes), self::MAPS);
    }

    private function object(string $bytes): stdClass
    {
        $value = json_decode($this->bounded($bytes), false, 33, JSON_THROW_ON_ERROR);
        if (!$value instanceof stdClass || $this->codec->encode($value) !== $bytes) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $value;
    }

    private function bounded(string $bytes): string
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ProtocolError('continuity_capacity');
        }

        return $bytes;
    }

    private function hash(mixed $value): string
    {
        return hash('sha256', $this->codec->encode($value));
    }

    private static function ref(string $bytes): stdClass
    {
        return (object) ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function transaction(Closure $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();

            return $result;
        } catch (Throwable $failure) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $failure;
        }
    }
}
