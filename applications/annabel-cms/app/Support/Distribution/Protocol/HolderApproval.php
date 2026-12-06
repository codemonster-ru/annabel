<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

/** A decision from a trusted holder authentication channel, never inferred from request signature. */
final readonly class HolderApproval
{
    public int $issued;

    public int $deadline;

    public function __construct(
        public string $holderId,
        public string $issuerId,
        public LicenseBinding $binding,
        public string $action,
        public string $requestDigest,
        string $issuedAt,
        string $expiresAt,
    ) {
        Wire::segment($issuerId);
        Wire::includes($action, LicensingSchema::ACTIONS);
        Wire::digest($requestDigest);
        $this->issued = Wire::utc($issuedAt);
        $this->deadline = Wire::utc($expiresAt);
        if ($holderId === '' || $this->deadline <= $this->issued
            || $this->deadline - $this->issued > ReferenceProfile::ACTIVATION_AUTHORIZATION_SECONDS
        ) {
            throw new ProtocolError('invalid_holder_approval');
        }
    }

    public function check(Envelope $request, string $holderId, int $now): void
    {
        $this->binding->check($request);
        if ($this->holderId !== $holderId || $this->issuerId !== $request->signed->issuerId || $this->action !== $request->signed->action
            || !hash_equals($this->requestDigest, $request->sha256) || $now < $this->issued || $now >= $this->deadline
        ) {
            throw new ProtocolError('invalid_holder_approval');
        }
    }
}
