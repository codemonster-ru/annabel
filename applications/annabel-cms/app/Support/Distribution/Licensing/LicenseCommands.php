<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Licensing;

use Closure;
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
use Codemonster\Cms\Support\Distribution\Transport\FixedPeerTransport;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Lifecycle\OperationJournal;
use Codemonster\Env\Env;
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
        $trust = $this->trust();
        $session = $this->session($lock, $trust);
        if ($command === 'license-trust-provision') {
            $protocol = new ProtocolFoundation($this->profile->licensingScope(), new DecisionClock($this->clock), $trust);
            $distribution = CliProfile::reference($this->profile->body->bootstrap->distribution);
            $licensing = CliProfile::reference($this->profile->body->bootstrap->licensing);
            $protocol->provision(
                Bundle::wire($arguments[0], DocumentType::DistributionRoot->bytes()),
                $distribution,
                Bundle::wire($arguments[1], DocumentType::LicensingRoot->bytes()),
                $licensing,
                true,
            );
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

    /**
     * @param list<string> $arguments
     * @param Closure(array<string,mixed>): void $bootstrap
     * @return array{activationId:string,activationGeneration:int,grantSerial:int,statusSequence:int,state:string}
     */
    public static function statusOnline(string $root, string $profilePath, array $arguments, ClockInterface $clock, Closure $bootstrap): array
    {
        $environment = self::environmentDigest($root);
        if ($environment !== null) {
            Env::load($root . '/.env');
        }
        [$transport, $request, $payload, $expected] = self::prepareStatus($root, $profilePath, $arguments, $clock, $bootstrap, $environment);

        // The prepare scope releases its lock before waiting for input or HTTPS.
        $credential = self::credential();
        try {
            $response = $transport->licensePost('status', $payload, $credential);
        } finally {
            sodium_memzero($credential);
        }

        $lock = new ModuleOperationLock($root, exclusive: true);
        $commands = self::statusContext($root, $profilePath, $clock, $environment);
        $session = $commands->session($lock, $commands->trust());
        if ($commands->statusCheckpoint($session, $lock, $request->productId) !== $expected) {
            throw new ProtocolError('license_status_context_changed');
        }

        return $session->acceptStatus($request->productId, $request->licenseId, $response, [
            'activationId' => $request->activationId, 'activationGeneration' => $request->activationGeneration,
        ]);
    }

    /**
     * @param list<string> $arguments
     * @param Closure(array<string,mixed>): void $bootstrap
     * @return array{FixedPeerTransport,stdClass,string,array<string,mixed>}
     */
    private static function prepareStatus(
        string $root,
        string $profilePath,
        array $arguments,
        ClockInterface $clock,
        Closure $bootstrap,
        ?string $environment,
    ): array {
        $lock = new ModuleOperationLock($root, exclusive: true);
        $commands = self::statusContext($root, $profilePath, $clock, $environment);
        // Do not register this lock in the application container.
        $bootstrap($commands->context->site);
        if (self::environmentDigest($root) !== $environment) {
            throw new ProtocolError('license_status_context_changed');
        }
        $request = $commands->operation($arguments[0], $arguments[1], $arguments[2], self::generation($arguments[3]), []);
        if (!in_array($request->productId, $commands->profile->licensingScope()->licensedProducts, true)) {
            throw new ProtocolError('document_scope_mismatch');
        }
        $session = $commands->session($lock, $commands->trust());

        return [$commands->profile->licensingTransport(), $request, $commands->codec->encode($request),
            $commands->statusCheckpoint($session, $lock, $request->productId)];
    }

    private static function statusContext(string $root, string $profilePath, ClockInterface $clock, ?string $environment): self
    {
        if (self::environmentDigest($root) !== $environment) {
            throw new ProtocolError('license_status_context_changed');
        }
        $profile = CliProfile::read($profilePath, $root);
        $profile->operator();
        $context = ParticipationContext::read($root);
        if ($context->site['id'] !== $profile->body->installationId || $context->profile !== $profile->body->siteProfileId) {
            throw new ProtocolError('participation_installation_unconfirmed');
        }

        return new self($profile, $context, $clock);
    }

    /** @return array<string,mixed> */
    private function statusCheckpoint(LicenseSession $session, ModuleOperationLock $lock, string $product): array
    {
        app(OperationJournal::class)->requireNoInitialParticipation($this->context->site['id'], $lock);

        return [
            'profile' => hash('sha256', $this->codec->encode($this->profile->body)),
            'operator' => $this->profile->operator,
            'site' => $this->context->site,
            'qualification' => $this->codec->encode($this->context->scope($this->profile->scope->publisherId, $this->profile->scope->repositoryId)),
            'writers' => $lock->writersClosedFor(),
            'policy' => $this->context->authority->publicationMarker(),
            'license' => $session->statusCheckpoint($product),
        ];
    }

    private static function environmentDigest(string $root): ?string
    {
        $path = $root . '/.env';
        clearstatcache(true, $path);
        if (!is_file($path)) {
            if (!file_exists($path) && !is_link($path)) {
                return null;
            }
            throw new ProtocolError('license_status_context_changed');
        }
        $digest = @hash_file('sha256', $path);
        if ($digest === false) {
            throw new ProtocolError('license_status_context_changed');
        }

        return $digest;
    }

    private function trust(): ProtectedTrustStore
    {
        return new ProtectedTrustStore($this->settings->trust->state, $this->settings->trust->anchor);
    }

    private function session(ModuleOperationLock $lock, ProtectedTrustStore $trust): LicenseSession
    {
        return new LicenseSession(
            $this->profile->licensingScope(),
            new DecisionClock($this->clock),
            $trust,
            new MetadataFiles($this->settings->trust->metadata),
            new AuthorityFiles($this->settings->pending, $this->profile->operator),
            $this->context->licensing(),
            $this->context->site,
            $lock,
        );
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
        if (!in_array($command, ['license-online', 'license-deactivate-online'], true)) {
            throw new ProtocolError('distribution_unavailable');
        }
        $transport = $this->profile->licensingTransport();
        $credential = self::credential();
        try {
            if ($command === 'license-online') {
                $request = $session->pending($arguments[0]);

                return $session->accept($request->sha256, $transport->licensePost($request->signed->action, $request->bytes, $credential));
            }
            $body = $this->operation($arguments[0], $arguments[1], $arguments[2], self::generation($arguments[3]), [
                'expectedGrantSerial' => self::generation($arguments[4]),
            ]);

            return $session->acceptStatus($arguments[0], $arguments[1], $transport->licensePost('deactivate', $this->codec->encode($body), $credential));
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
