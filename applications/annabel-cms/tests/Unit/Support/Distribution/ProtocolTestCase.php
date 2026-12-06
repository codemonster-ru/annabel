<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\LicenseBinding;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolFoundation;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\DateTime\FrozenClock;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

abstract class ProtocolTestCase extends TestCase
{
    protected const START = '2030-01-02T03:04:05Z';

    protected const PRODUCT = 'codemonster/noticeboard';

    protected const SITE = '11111111111111111111111111111111';

    protected const LICENCE = '00112233445566778899aabbccddeeff';

    protected const SLOT = '44444444444444444444444444444444';

    protected string $area;

    protected ProtectedTrustStore $store;

    protected EnvelopeCodec $codec;

    protected Scope $scope;

    protected LicenseBinding $binding;

    protected DateTimeImmutable $start;

    protected function setUp(): void
    {
        $this->codec = new EnvelopeCodec();
        $this->start = new DateTimeImmutable(self::START);
        $this->scope = new Scope('reference', 'codemonster', 'codemonster-test', ['codemonster/noticeboard']);
        $this->binding = new LicenseBinding(self::PRODUCT, self::LICENCE, self::SITE);
        $this->area = realpath(sys_get_temp_dir()) . '/annabel-stage-10-test-' . bin2hex(random_bytes(8));
        mkdir($this->area, 0700);
        mkdir($this->area . '/state', 0700);
        mkdir($this->area . '/anchor', 0700);
        $this->store = new ProtectedTrustStore($this->area . '/state', $this->area . '/anchor');
    }

    protected function tearDown(): void
    {
        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->area, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($walker as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->area);
    }

    protected function foundation(?DateTimeImmutable $now = null): ProtocolFoundation
    {
        return new ProtocolFoundation($this->scope, new DecisionClock(new FrozenClock($now ?? $this->start)), $this->store);
    }

    protected function provision(?string $distribution = null, ?string $license = null, bool $complete = true): ProtocolFoundation
    {
        $distribution ??= $this->root(false);
        $license ??= $this->root(true);
        $foundation = $this->foundation();
        $foundation->provision($distribution, self::ref($distribution), $license, self::ref($license), true);
        if ($complete) {
            $foundation->rotate(DocumentType::DistributionRoot, [], self::ref($distribution), true);
            $foundation->rotate(DocumentType::LicensingRoot, [], self::ref($license), true);
        }

        return $foundation;
    }

    /**
     * @param list<string>|null $signers
     * @param array<string, string> $keyEnds
     * @param list<string> $catalogueKeys
     * @param list<string>|null $rootKeys
     */
    protected function root(
        bool $license,
        int $version = 1,
        int $epoch = 1,
        string $cohort = 'root',
        ?array $signers = null,
        array $keyEnds = [],
        int $end = 86_400,
        array $catalogueKeys = ['distribution/catalogue'],
        ?array $rootKeys = null,
    ): string {
        $scope = $license ? 'lic' : 'dist';
        $roles = ['root' => $rootKeys ?? [$scope . '/' . $cohort . '/1', $scope . '/' . $cohort . '/2', $scope . '/' . $cohort . '/3']];
        $roles += $license
            ? ['issuer' => ['license/issuer']]
            : ['catalogue' => $catalogueKeys, 'freshness' => ['distribution/freshness']];

        $keys = [];
        $assignments = [];
        foreach ($roles as $role => $names) {
            $kids = [];
            foreach ($names as $name) {
                $public = $this->publicKey($name);
                $kid = hash('sha256', $public);
                $kids[] = $kid;
                $keys[$kid] = (object) [
                    'kid' => $kid, 'publicKey' => Wire::encode64($public),
                    'notBefore' => $this->time(-86_400),
                    'notAfter' => $keyEnds[$name] ?? $this->time(300_000),
                ];
            }
            sort($kids, SORT_STRING);
            $assignments[$role] = (object) ['kids' => $kids, 'threshold' => $role === 'root' ? 2 : 1];
        }
        ksort($keys, SORT_STRING);

        return $this->envelope([
            'type' => $license ? 'licensing-root' : 'distribution-root', 'format' => 1,
            ...($license ? ['issuerId' => 'codemonster-test'] : self::distributionScope()),
            'rootVersion' => $version, 'epoch' => $epoch, 'keys' => array_values($keys), 'roles' => (object) $assignments,
            'issuedAt' => $this->time(-3600), 'expiresAt' => $this->time($end),
        ], $signers ?? array_slice($roles['root'], 0, 2));
    }

    /** @param list<object> $releases */
    protected function catalogue(array $releases, int $sequence = 1, int $epoch = 1, string $key = 'distribution/catalogue'): string
    {
        return $this->envelope([
            'type' => 'distribution-catalogue', 'format' => 1, ...self::distributionScope(),
            'epoch' => $epoch, 'sequence' => $sequence, 'releases' => $releases,
            'issuedAt' => $this->time(-40), 'expiresAt' => $this->time(3600),
        ], [$key]);
    }

    protected function freshness(string $catalogue, int $sequence = 1, int $targetSequence = 1, int $rootVersion = 1, int $epoch = 1, string $key = 'distribution/freshness'): string
    {
        return $this->envelope([
            'type' => 'distribution-freshness', 'format' => 1, ...self::distributionScope(),
            'epoch' => $epoch, 'rootVersion' => $rootVersion, 'sequence' => $sequence,
            'catalogue' => (object) [...self::ref($catalogue), 'sequence' => $targetSequence],
            'issuedAt' => $this->time(-30), 'expiresAt' => $this->time(1200),
        ], [$key]);
    }

    protected function release(string $version = '1.0.0', ?string $withdrawn = null): object
    {
        return (object) [
            'status' => $withdrawn === null ? 'published' : 'withdrawn',
            'withdrawnAt' => $withdrawn,
            'target' => (object) [
                ...self::distributionScope(), 'productId' => self::PRODUCT,
                'extension' => (object) ['kind' => 'module', 'id' => 'northstar/noticeboard', 'version' => $version,
                    'authorApi' => 1, 'manifestSchema' => 2, 'dataSchema' => null],
                'owner' => null,
                'package' => (object) ['format' => 'annabel-extension-ustar/1', 'archiveBytes' => 4608,
                    'archiveSha256' => hash('sha256', 'archive ' . $version), 'treeSha256' => hash('sha256', 'tree ' . $version)],
                'compatibility' => (object) [
                    'module' => (object) ['cms' => '>=1.1.0 <2.0.0', 'framework' => '>=1.17.1 <1.18.0', 'php' => '>=8.2.0 <8.6.0'],
                    'theme' => null, 'component' => null,
                ],
                'requires' => (object) ['modules' => (object) [], 'capabilities' => [], 'resources' => []],
                'publishedAt' => $this->time(-1000), 'access' => 'entitlement',
            ],
        ];
    }

    /** @param array<string, mixed> $more */
    protected function leaf(DocumentType $type, array $more, int $generation = 1, int $epoch = 1, string $site = self::SITE): string
    {
        return $this->envelope([
            'type' => $type->value, 'format' => 1, 'issuerId' => 'codemonster-test', 'productId' => self::PRODUCT,
            'licenseId' => self::LICENCE, 'installationId' => $site, 'activationId' => self::SLOT,
            'activationGeneration' => $generation, 'epoch' => $epoch, 'issuedAt' => $this->time(0),
            'notBefore' => $this->time(0), 'expiresAt' => $this->time(3600), ...$more,
        ], ['license/issuer']);
    }

    protected function grant(int $generation = 1, string $site = self::SITE, int $serial = 1): string
    {
        return $this->leaf(DocumentType::Grant, [
            'grantSerial' => $serial, 'model' => 'perpetual_with_updates', 'baseTargetRef' => hash('sha256', 'base'),
            'rights' => (object) ['download' => true, 'install' => true, 'activate' => true, 'continueUse' => true,
                'updates' => true, 'support' => false],
            'updateWindow' => (object) ['start' => $this->time(-3000), 'end' => $this->time(5000)], 'supportWindow' => null,
        ], $generation, site: $site);
    }

    /**
     * @param array<string, mixed> $signed
     * @param list<string> $signers
     */
    protected function envelope(array $signed, array $signers): string
    {
        $signed = (object) $signed;
        $input = Envelope::CONTEXT . $this->codec->encode($signed);
        $signatures = [];
        foreach ($signers as $name) {
            $keypair = sodium_crypto_sign_seed_keypair(hash('sha256', 'synthetic G1 / ' . $name, true));
            $kid = hash('sha256', sodium_crypto_sign_publickey($keypair));
            $secret = sodium_crypto_sign_secretkey($keypair);
            $signatures[$kid] = (object) ['kid' => $kid, 'sig' => Wire::encode64(sodium_crypto_sign_detached($input, $secret))];
            sodium_memzero($secret);
            sodium_memzero($keypair);
        }
        ksort($signatures, SORT_STRING);

        return $this->codec->encode((object) ['signed' => $signed, 'signatures' => array_values($signatures)]);
    }

    protected function time(int $offset): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->start->getTimestamp() + $offset);
    }

    /** @return array{repositoryId: string, publisherId: string} */
    protected static function distributionScope(): array
    {
        return ['repositoryId' => 'reference', 'publisherId' => 'codemonster'];
    }

    /** @return array{sha256: string, bytes: int} */
    protected static function ref(string $bytes): array
    {
        return ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
    }

    protected function refused(string $reason, callable $action): void
    {
        try {
            $action();
        } catch (ProtocolError $e) {
            self::assertSame($reason, $e->getMessage());

            return;
        }

        self::fail('Expected protocol refusal: ' . $reason);
    }

    protected function publicKey(string $name): string
    {
        $pair = sodium_crypto_sign_seed_keypair(hash('sha256', 'synthetic G1 / ' . $name, true));
        $public = sodium_crypto_sign_publickey($pair);
        sodium_memzero($pair);

        return $public;
    }
}
