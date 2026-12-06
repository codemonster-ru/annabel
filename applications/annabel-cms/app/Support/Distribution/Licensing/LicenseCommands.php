<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Licensing;

use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Discovery\ArchiveIntake;
use Codemonster\Cms\Support\Distribution\Discovery\Bundle;
use Codemonster\Cms\Support\Distribution\Discovery\CliProfile;
use Codemonster\Cms\Support\Distribution\Discovery\MetadataFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Participation\AuthorityFiles;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolFoundation;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Psr\Clock\ClockInterface;
use stdClass;

final readonly class LicenseCommands
{
    private EnvelopeCodec $codec;
    private stdClass $settings;

    public function __construct(private CliProfile $profile, private ParticipationContext $context, private ClockInterface $clock)
    {
        $this->codec = new EnvelopeCodec();
        $this->settings = $profile->licensing();
    }

    /**
     * @param list<string> $arguments
     * @return array<string,mixed>
     */
    public function execute(string $command, array $arguments, ModuleOperationLock $lock): array
    {
        $trust = new ProtectedTrustStore($this->settings->trust->state, $this->settings->trust->anchor);
        $clock = new DecisionClock($this->clock);
        $scope = $this->profile->licensingScope();
        $session = new LicenseSession($scope, $clock, $trust, new MetadataFiles($this->settings->trust->metadata),
            new AuthorityFiles($this->settings->pending, $this->profile->operator), $this->context->licensing(), $this->context->site, $lock);
        if ($command === 'license-trust-provision') {
            $protocol = new ProtocolFoundation($scope, $clock, $trust);
            $distribution = CliProfile::reference($this->profile->body->bootstrap->distribution);
            $licensing = CliProfile::reference($this->profile->body->bootstrap->licensing);
            $protocol->provision(Bundle::wire($arguments[0], DocumentType::DistributionRoot->bytes()), $distribution,
                Bundle::wire($arguments[1], DocumentType::LicensingRoot->bytes()), $licensing, true);
            $protocol->rotate(DocumentType::DistributionRoot, [], $distribution, true);

            return $session->rotate([], $licensing);
        }
        if ($command === 'license-root-rotate') {
            $bytes = Bundle::wire($arguments[0], DocumentType::LicensingRoot->bytes());

            return $session->rotate([$bytes], ['bytes' => strlen($bytes), 'sha256' => Wire::digest($arguments[1])]);
        }
        if ($command === 'license-request') {
            $previous = isset($arguments[3], $arguments[4])
                ? ['activationId' => Wire::identity($arguments[3]), 'activationGeneration' => self::generation($arguments[4])] : null;
            $request = $session->create($arguments[0], $arguments[1], $arguments[2], $previous);

            return ['requestDigest' => $request->sha256, 'expiresAt' => $request->signed->expiresAt];
        }
        if ($command === 'license-import') {
            return $session->accept($arguments[0], Bundle::wire($arguments[1], ReferenceProfile::RESPONSE_FRAME_BYTES));
        }
        if ($command === 'license-status-import') {
            return $session->acceptStatus($arguments[0], $arguments[1], Bundle::wire($arguments[2], DocumentType::Status->bytes()));
        }

        return $this->online($session, $command, $arguments);
    }

    /** @return array{archiveSha256:string,targetRef:string,archiveBytes:int,reused:bool} */
    public function download(PackageTarget $target, int $metadataDeadline): array
    {
        if (!InstallationJournal::matchesRuntime($this->context->site)) {
            throw new ProtocolError('license_installation_unconfirmed');
        }
        $tuple = json_decode($target->canonical, false, 33, JSON_THROW_ON_ERROR);
        if (!$tuple instanceof stdClass) {
            throw new ProtocolError('distribution_target_unknown');
        }
        $proof = $this->context->authority->requireDownload($tuple, $target->targetRef, $this->clock->now()->getTimestamp());
        $body = $this->codec->encode($this->operation($tuple->productId, $proof->licenseId, $proof->activationId, $proof->activationGeneration, [
            'targetRef' => $target->targetRef, 'archiveSha256' => $target->archiveSha256,
        ]));
        $transport = $this->profile->licensingTransport();
        $credential = self::credential();
        try {
            $response = $transport->licensePost('download-grants', $body, $credential);
        } finally {
            sodium_memzero($credential);
        }
        BoundedJson::validate($response, 16_384, 8, 24);
        $grant = Wire::object(json_decode($response, false, 9, JSON_THROW_ON_ERROR), ['targetRef', 'archiveSha256', 'expiresAt', 'token']);
        sodium_memzero($response);
        $expires = Wire::utc($grant->expiresAt);
        if ($grant->targetRef !== $target->targetRef || $grant->archiveSha256 !== $target->archiveSha256
            || $expires > $this->clock->now()->getTimestamp() + ReferenceProfile::DOWNLOAD_AUTHORIZATION_SECONDS
        ) {
            throw new ProtocolError('distribution_authorization_invalid');
        }
        $bearer = Wire::digest($grant->token);
        unset($grant->token);
        try {
            return (new ArchiveIntake($this->settings->intake->root, $this->settings->intake->lock, $this->profile->operator, $this->clock))
                ->download($target, min($metadataDeadline, $proof->deadline, $expires), $transport, $bearer);
        } finally {
            sodium_memzero($bearer);
        }
    }

    /**
     * @param list<string> $arguments
     * @return array<string,mixed>
     */
    private function online(LicenseSession $session, string $command, array $arguments): array
    {
        $transport = $this->profile->licensingTransport();
        $credential = self::credential();
        try {
            if ($command === 'license-online') {
                $request = $session->pending($arguments[0]);
                return $session->accept($request->sha256, $transport->licensePost($request->signed->action, $request->bytes, $credential));
            }
            $extra = $command === 'license-deactivate-online' ? ['expectedGrantSerial' => self::generation($arguments[4])] : [];
            $route = $command === 'license-deactivate-online' ? 'deactivate' : 'status';
            $body = $this->operation($arguments[0], $arguments[1], $arguments[2], self::generation($arguments[3]), $extra);

            return $session->acceptStatus($arguments[0], $arguments[1], $transport->licensePost($route, $this->codec->encode($body), $credential));
        } finally {
            sodium_memzero($credential);
        }
    }

    /** @param array<string,mixed> $fields */
    private function operation(string $product, string $license, string $activation, int $generation, array $fields): stdClass
    {
        return (object) [
            'format' => 1, 'issuerId' => $this->profile->scope->issuerId, 'productId' => Wire::product($product),
            'licenseId' => Wire::identity($license), 'installationId' => $this->context->site['id'],
            'activationId' => Wire::identity($activation), 'activationGeneration' => $generation,
            'requestId' => bin2hex(random_bytes(16)), ...$fields,
        ];
    }

    private static function generation(string $value): int
    {
        return Wire::integer((int) Wire::pattern($value, '[1-9][0-9]{0,15}', 16));
    }

    private static function credential(): string
    {
        $line = fgets(STDIN, 68);
        if (!is_string($line)) {
            throw new ProtocolError('distribution_authorization_invalid');
        }
        $token = rtrim($line, "\r\n");
        sodium_memzero($line);

        return Wire::digest($token);
    }
}
