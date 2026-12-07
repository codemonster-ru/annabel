<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Support\Distribution\Licensing\LicenseProjection;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\DateTime\FrozenClock;
use DateTimeImmutable;

final class AdminLicenseObservationTest extends ProtocolTestCase
{
    public function testOnlineStatusMarkerTracksItsPublicationAndIndependentRoot(): void
    {
        $projection = $this->view(0);
        $empty = $projection->publicationMarker(self::PRODUCT);
        $root = $this->codec->decode($this->root(true), DocumentType::LicensingRoot);
        $status = $this->statusEnvelope('transferred', null, 90);
        $floor = $this->start->getTimestamp();
        $projection->publish($root, null, $status, $floor);
        $published = $projection->publicationMarker(self::PRODUCT);
        self::assertNotSame($empty, $published);

        $projection->withhold('codemonster/another-product');
        self::assertSame($published, $projection->publicationMarker(self::PRODUCT));
        $projection->withhold(self::PRODUCT);
        self::assertNotSame($published, $projection->publicationMarker(self::PRODUCT));
        $projection->publish($root, null, $status, $floor);
        self::assertSame($published, $projection->publicationMarker(self::PRODUCT));

        $projection->withholdRoot();
        self::assertNotSame($published, $projection->publicationMarker(self::PRODUCT));
        $projection->publishRoot($root);
        self::assertSame($published, $projection->publicationMarker(self::PRODUCT));
    }

    public function testGrantAndStatusExpiryAreDistinguishedWithoutPublishingSensitiveFields(): void
    {
        $root = $this->codec->decode($this->root(true), DocumentType::LicensingRoot);
        $grant = $this->codec->decode($this->grant(), DocumentType::Grant);
        $this->view(0)->publish($root, $grant, $this->statusEnvelope('active', null, 90), $this->start->getTimestamp());

        $current = $this->view(12)->observe(self::PRODUCT);
        self::assertSame('valid', $current['state']);
        self::assertSame('perpetual_with_updates', $current['model']);
        self::assertTrue($current['rights']->continueUse);
        self::assertSame($this->time(0), $current['lastVerifiedAt']);
        self::assertArrayNotHasKey('licenseId', $current);
        self::assertArrayNotHasKey('activationId', $current);
        self::assertArrayNotHasKey('installationId', $current);
        self::assertSame('status_expired', $this->view(90)->observe(self::PRODUCT)['state']);

        $terms = (array) $grant->signed;
        $terms['expiresAt'] = $this->time(90);
        $short = $this->codec->decode($this->envelope($terms, ['license/issuer']), DocumentType::Grant);
        $this->view(0)->publish($root, $short, $this->statusEnvelope('active', null, 180), $this->start->getTimestamp());
        self::assertSame('grant_expired', $this->view(90)->observe(self::PRODUCT)['state']);
    }

    public function testHistoricalTerminalEvidenceRemainsDistinctAfterItsStatusExpires(): void
    {
        $root = $this->codec->decode($this->root(true), DocumentType::LicensingRoot);
        foreach ([
            ['transferred', null, 'transferred'],
            ['revoked', 'activation', 'activation_revoked'],
            ['revoked', 'license', 'license_revoked'],
        ] as [$state, $scope, $expected]) {
            $this->view(0)->publish($root, null, $this->statusEnvelope($state, $scope, 90), $this->start->getTimestamp());
            $observed = $this->view(110)->observe(self::PRODUCT);
            self::assertSame($expected, $observed['state']);
            self::assertNull($observed['rights']);
        }

        $this->view(110)->withholdRoot();
        $this->expectException(ProtocolError::class);
        $this->expectExceptionMessage('trust_scope_mismatch');
        $this->view(110)->observe(self::PRODUCT);
    }

    private function statusEnvelope(string $state, ?string $scope, int $expiry): Envelope
    {
        return $this->codec->decode($this->leaf(DocumentType::Status, [
            'grantSerial' => 1, 'state' => $state, 'revocationScope' => $scope, 'statusSequence' => 1,
            'expiresAt' => $this->time($expiry),
        ]), DocumentType::Status);
    }

    private function view(int $offset): LicenseProjection
    {
        return new LicenseProjection(
            new AuthorityFiles($this->area . '/state', posix_geteuid()),
            new AuthorityFiles($this->area . '/anchor', posix_geteuid()),
            self::SITE,
            'reference',
            new FrozenClock(new DateTimeImmutable($this->time($offset))),
        );
    }
}
