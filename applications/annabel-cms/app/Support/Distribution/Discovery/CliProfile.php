<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Discovery;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Cms\Support\Distribution\Transport\FixedPeerTransport;
use stdClass;

final readonly class CliProfile
{
    /** @param array{bytes: int, sha256: string} $confirmedHead */
    private function __construct(
        public Scope $scope,
        public stdClass $body,
        public int $operator,
        public array $confirmedHead,
    ) {
    }

    public static function read(string $path, string $release): self
    {
        $launcher = PackageFiles::file($release . '/bin/distribution');
        if (($launcher['mode'] & 0022) !== 0) {
            throw new ProtocolError('distribution_profile_unavailable');
        }
        $operator = $launcher['uid'];
        $bytes = (new AuthorityFiles(dirname($path), $operator))->bytes(basename($path), 1_048_576)
            ?? throw new ProtocolError('distribution_profile_unavailable');
        BoundedJson::validate($bytes, 1_048_576, 12, 65_536);
        $decoded = json_decode($bytes, false, 13, JSON_THROW_ON_ERROR);
        $hasLicensing = $decoded instanceof stdClass && property_exists($decoded, 'licensing');
        $body = Wire::object($decoded, [
            'format', 'siteProfileId', 'installationId', 'confirmedClock', 'scope', 'bootstrap', 'confirmedHead',
            'trust', 'peer', 'intake', 'participation', ...($hasLicensing ? ['licensing'] : []),
        ]);
        if ($body->format !== 1 || $body->confirmedClock !== true) {
            throw new ProtocolError('distribution_profile_invalid');
        }
        Wire::segment($body->siteProfileId);
        Wire::pattern($body->installationId, '[a-f0-9]{32}');
        $scope = Wire::object($body->scope, ['repositoryId', 'publisherId', 'issuerId', 'referenceCarriers']);
        Wire::includes($scope->referenceCarriers, [false, true]);
        $trust = Wire::object($body->trust, ['state', 'anchor', 'metadata']);
        foreach (get_object_vars($trust) as $directory) {
            self::path($directory);
        }
        $bootstrap = Wire::object($body->bootstrap, ['distribution', 'licensing']);
        self::reference($bootstrap->distribution);
        self::reference($bootstrap->licensing);

        return new self(
            new Scope(Wire::segment($scope->repositoryId), Wire::segment($scope->publisherId), Wire::segment($scope->issuerId), [], $scope->referenceCarriers),
            $body,
            $operator,
            self::reference($body->confirmedHead),
        );
    }

    public function trust(): ProtectedTrustStore
    {
        return new ProtectedTrustStore($this->body->trust->state, $this->body->trust->anchor);
    }

    public function transport(): FixedPeerTransport
    {
        return $this->fixedPeer($this->body->peer, false);
    }

    public function licensingTransport(): FixedPeerTransport
    {
        return $this->fixedPeer($this->licensing()->peer, true);
    }

    public function licensing(): stdClass
    {
        $this->operator();
        $settings = Wire::object($this->body->licensing ?? null, ['products', 'trust', 'pending', 'peer', 'intake']);
        $trust = Wire::object($settings->trust, ['state', 'anchor', 'metadata']);
        foreach (get_object_vars($trust) as $directory) {
            if (in_array(self::path($directory), get_object_vars($this->body->trust), true)) {
                throw new ProtocolError('trust_state_paths_overlap');
            }
        }
        self::path($settings->pending);
        $intake = Wire::object($settings->intake, ['root', 'lock']);
        self::path($intake->root);
        self::path($intake->lock);
        Wire::list($settings->products, 1, 1_000);

        return $settings;
    }

    public function licensingScope(): Scope
    {
        $products = array_map(Wire::product(...), $this->licensing()->products);

        return new Scope($this->scope->repositoryId, $this->scope->publisherId, $this->scope->issuerId, $products, $this->scope->allowReferenceCarriers);
    }

    private function fixedPeer(mixed $configuration, bool $licensing): FixedPeerTransport
    {
        $peer = Wire::object($configuration, ['hostname', 'port', 'address', 'approvedAddresses', 'caFile', 'referenceFixture']);
        Wire::includes($peer->referenceFixture, [false, true]);
        $addresses = Wire::list($peer->approvedAddresses, 1, 16);
        $ca = self::path($peer->caFile);
        $anchor = PackageFiles::file($ca);
        if (($anchor['uid'] !== 0 && $anchor['uid'] !== $this->operator) || ($anchor['mode'] & 0022) !== 0) {
            throw new ProtocolError('distribution_peer_configuration');
        }
        new AuthorityFiles(dirname($ca), $this->operator);

        return new FixedPeerTransport(
            Wire::pattern($peer->hostname, '[a-z0-9.-]+', 253),
            Wire::integer($peer->port, 1, 65_535),
            Wire::pattern($peer->address, '[0-9a-fA-F.:]+', 45),
            array_map(static fn (mixed $address): string => Wire::pattern($address, '[0-9a-fA-F.:]+', 45), $addresses),
            $ca,
            $peer->referenceFixture,
            $licensing,
        );
    }

    public function operator(): stdClass
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== $this->operator) {
            throw new ProtocolError('distribution_operator_required');
        }
        $settings = Wire::object($this->body->participation, ['state', 'anchor', 'aliases']);
        self::path($settings->state);
        self::path($settings->anchor);
        Wire::list($settings->aliases, 0, 3_000);

        return $settings;
    }

    public function intake(): stdClass
    {
        $intake = Wire::object($this->body->intake, ['root', 'lock']);
        self::path($intake->root);
        self::path($intake->lock);

        return $intake;
    }

    /** @return array{bytes: int, sha256: string} */
    public static function reference(mixed $value): array
    {
        $ref = Wire::object($value, ['bytes', 'sha256']);

        return ['bytes' => Wire::integer($ref->bytes, 1, 65_536), 'sha256' => Wire::digest($ref->sha256)];
    }

    private static function path(mixed $value): string
    {
        if (!is_string($value) || !str_starts_with($value, '/') || strlen($value) > 1024 || str_contains($value, "\0")
            || realpath($value) !== $value
        ) {
            throw new ProtocolError('distribution_profile_path_invalid');
        }

        return $value;
    }
}
