<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

/** The caller provides an independently confirmed installation identity. */
final readonly class LicenseBinding
{
    public function __construct(public string $productId, public string $licenseId, public string $installationId)
    {
        Wire::product($productId);
        Wire::identity($licenseId);
        Wire::identity($installationId);
    }

    public function check(Envelope $document): void
    {
        if ($this->productId !== $document->signed->productId || $this->licenseId !== $document->signed->licenseId
            || $this->installationId !== $document->signed->installationId
        ) {
            throw new ProtocolError('license_binding_mismatch');
        }
    }
}
