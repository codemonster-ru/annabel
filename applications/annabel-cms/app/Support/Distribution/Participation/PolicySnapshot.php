<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Participation;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use JsonException;
use stdClass;

final readonly class PolicySnapshot
{
    public const MAX_BYTES = 8_388_608;

    /** @param array<string,string> $aliases
     * @param array<string,stdClass> $pins
     */
    private function __construct(
        public string $bytes,
        public stdClass $body,
        private array $aliases,
        private array $pins,
    ) {
    }

    /** @param list<stdClass> $aliases
     * @param array{catalogue: Envelope, freshness: Envelope, root: Envelope, deadline: int, clockFloor: int}|null $current
     */
    public static function issue(
        string $installation,
        string $profile,
        int $generation,
        stdClass $scope,
        array $aliases,
        ?array $current,
    ): self {
        $codec = new EnvelopeCodec();
        $targets = [];
        foreach ($current['catalogue']->signed->releases ?? [] as $release) {
            $target = $release->target;
            $targetRef = hash('sha256', $codec->encode($target));
            $receipt = (object) [
                'format' => 1, 'installationId' => $installation, 'profileId' => $profile, 'targetRef' => $targetRef,
                'rootRef' => $current['root']->sha256, 'catalogueRef' => $current['catalogue']->sha256,
                'freshnessRef' => $current['freshness']->sha256, 'deadline' => $current['deadline'],
            ];
            $targets[] = (object) [
                'kind' => $target->extension->kind, 'id' => $target->extension->id, 'version' => $target->extension->version,
                'treeSha256' => $target->package->treeSha256, 'ownerPin' => $target->owner,
                'subtreeSha256' => $target->owner->subtreeSha256 ?? null, 'productId' => $target->productId,
                'targetRef' => $targetRef, 'access' => $target->access, 'withdrawnAt' => $release->withdrawnAt,
                'receipt' => $receipt,
                ...($target->access === 'entitlement' ? ['publishedAt' => $target->publishedAt] : []),
            ];
        }

        return self::read($codec->encode((object) [
            'format' => 1, 'installationId' => $installation, 'profileId' => $profile, 'generation' => $generation,
            'scope' => (object) [...get_object_vars($scope), 'clockFloor' => $current['clockFloor'] ?? 0,
                'freshnessRef' => $current['freshness']->sha256 ?? null],
            'coverage' => (object) ['reservedNamespaces' => ['codemonster'], 'aliases' => $aliases],
            'targets' => $targets,
        ]));
    }

    public static function read(string $bytes): self
    {
        try {
            BoundedJson::validate($bytes, self::MAX_BYTES, 32, 262_144);
            $body = Wire::object(json_decode($bytes, false, 33, JSON_THROW_ON_ERROR), [
                'format', 'installationId', 'profileId', 'generation', 'scope', 'coverage', 'targets',
            ]);
            if ((new EnvelopeCodec())->encode($body) !== $bytes) {
                throw new ProtocolError('invalid_policy_bytes');
            }
            Wire::includes($body->format, [1]);
            Wire::pattern($body->installationId, '[a-f0-9]{32}');
            Wire::segment($body->profileId);
            Wire::integer($body->generation);
            $scope = Wire::object($body->scope, ['publisherId', 'repositoryId', 'deploymentAuthority', 'clockFloor', 'freshnessRef', 'qualification']);
            Wire::segment($scope->publisherId);
            Wire::segment($scope->repositoryId);
            Wire::digest($scope->deploymentAuthority);
            Wire::integer($scope->clockFloor, 0);
            if ($scope->freshnessRef !== null) {
                Wire::digest($scope->freshnessRef);
            }
            Wire::object($scope->qualification, [
                'cmsVersion', 'releaseSha256', 'composerLockSha256', 'packageLockSha256', 'protocolCapabilities', 'siteProfileId',
            ]);

            $coverage = Wire::object($body->coverage, ['reservedNamespaces', 'aliases']);
            $namespaces = Wire::list($coverage->reservedNamespaces, 1, 16);
            Wire::ordered($namespaces);
            if (!in_array('codemonster', $namespaces, true)) {
                throw new ProtocolError('invalid_reserved_namespaces');
            }
            foreach ($namespaces as $namespace) {
                Wire::segment($namespace);
            }

            $aliases = [];
            foreach (Wire::list($coverage->aliases, 0, 3_000) as $entry) {
                $entry = Wire::object($entry, ['kind', 'id', 'productId']);
                Wire::includes($entry->kind, ['module', 'theme', 'component']);
                Wire::product($entry->id);
                if (!str_starts_with(Wire::product($entry->productId), $scope->publisherId . '/')) {
                    throw new ProtocolError('document_scope_mismatch');
                }
                $key = $entry->kind . '/' . $entry->id;
                if (isset($aliases[$key])) {
                    throw new ProtocolError('invalid_policy_alias');
                }
                $aliases[$key] = $entry->productId;
            }

            $pins = [];
            $refs = [];
            foreach (Wire::list($body->targets, 0, 1_000) as $row) {
                $hasPublishedAt = $row instanceof stdClass && property_exists($row, 'publishedAt');
                $target = Wire::object($row, [
                    'kind', 'id', 'version', 'treeSha256', 'ownerPin', 'subtreeSha256', 'productId',
                    'targetRef', 'access', 'withdrawnAt', 'receipt', ...($hasPublishedAt ? ['publishedAt'] : []),
                ]);
                Wire::includes($target->kind, ['module', 'theme', 'component']);
                Wire::includes($target->access, ['free', 'entitlement']);
                if ($hasPublishedAt) {
                    Wire::includes($target->access, ['entitlement']);
                    Wire::utc($target->publishedAt);
                }
                Wire::digest($target->targetRef);
                $identity = $target->kind . '/' . Wire::product($target->id);
                if (($aliases[$identity] ?? null) !== Wire::product($target->productId) || isset($refs[$target->targetRef])) {
                    throw new ProtocolError('invalid_policy_target');
                }
                $refs[$target->targetRef] = true;
                if ($target->withdrawnAt !== null) {
                    Wire::utc($target->withdrawnAt);
                }
                $pin = $identity . '@' . Wire::pattern($target->version, Wire::VERSION) . '/' . Wire::digest($target->treeSha256);
                self::addPin($pins, $pin, $target);
                self::checkReceipt($target, $body);
                if ($target->kind !== 'component') {
                    Wire::includes($target->ownerPin, [null]);
                    Wire::includes($target->subtreeSha256, [null]);
                    continue;
                }

                $owner = Wire::object($target->ownerPin, ['id', 'version', 'manifestSchema', 'treeSha256', 'subtreePath', 'subtreeSha256']);
                $carrier = 'module/' . Wire::product($owner->id);
                if (($aliases[$carrier] ?? null) !== $target->productId || Wire::digest($owner->treeSha256) !== $target->treeSha256
                    || Wire::digest($owner->subtreeSha256) !== $target->subtreeSha256
                ) {
                    throw new ProtocolError('invalid_policy_carrier');
                }
                Wire::includes($owner->manifestSchema, [1, 2]);
                Wire::pattern($owner->subtreePath, '[A-Za-z0-9][A-Za-z0-9_.-]*(?:/[A-Za-z0-9][A-Za-z0-9_.-]*)*', 240);
                self::addPin($pins, $carrier . '@' . Wire::pattern($owner->version, Wire::VERSION) . '/' . $owner->treeSha256, $target);
            }

            return new self($bytes, $body, $aliases, $pins);
        } catch (ProtocolError | JsonException) {
            throw new ModuleBootFailure('participation_unavailable');
        }
    }

    public function target(string $kind, string $id, string $version, string $digest, int $now, ?string $subtree): ?stdClass
    {
        $identity = $kind . '/' . strtolower($id);
        if (!isset($this->aliases[$identity])) {
            if (in_array(explode('/', strtolower($id), 2)[0], $this->body->coverage->reservedNamespaces, true)) {
                throw new ModuleBootFailure('participation_unknown');
            }

            return null;
        }

        $target = $this->pins[$identity . '@' . $version . '/' . $digest] ?? null;
        if ($target === null || ($kind === 'component' && $target->subtreeSha256 !== $subtree)) {
            throw new ModuleBootFailure('participation_target_unknown');
        }
        if ($target->withdrawnAt !== null) {
            throw new ModuleBootFailure('distribution_withdrawn');
        }
        $deadline = $target->receipt->deadline;
        if ($now < $this->body->scope->clockFloor - 300 || max($now, $this->body->scope->clockFloor) >= $deadline) {
            throw new ModuleBootFailure('participation_stale');
        }

        return $target;
    }

    public function withdrawn(string $kind, string $id, string $version, string $digest): bool
    {
        $pin = $kind . '/' . strtolower($id) . '@' . $version . '/' . $digest;

        return ($this->pins[$pin]->withdrawnAt ?? null) !== null;
    }

    private static function checkReceipt(stdClass $target, stdClass $body): void
    {
        $receipt = Wire::object($target->receipt, ['format', 'installationId', 'profileId', 'targetRef', 'rootRef', 'catalogueRef', 'freshnessRef', 'deadline']);
        if ($receipt->format !== 1 || $receipt->installationId !== $body->installationId || $receipt->profileId !== $body->profileId
            || $receipt->targetRef !== $target->targetRef || $receipt->freshnessRef !== $body->scope->freshnessRef
        ) {
            throw new ProtocolError('invalid_policy_receipt');
        }
        Wire::digest($receipt->rootRef);
        Wire::digest($receipt->catalogueRef);
        Wire::digest($receipt->freshnessRef);
        Wire::integer($receipt->deadline);
    }

    /** @param array<string,stdClass> $pins */
    private static function addPin(array &$pins, string $key, stdClass $target): void
    {
        if (isset($pins[$key])) {
            throw new ProtocolError('invalid_policy_target');
        }
        $pins[$key] = $target;
    }
}
