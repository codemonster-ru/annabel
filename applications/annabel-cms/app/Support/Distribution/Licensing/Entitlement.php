<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\LicenseBinding;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use stdClass;

final class Entitlement
{
    public static function requireRelease(
        stdClass $terms,
        string $product,
        string $targetRef,
        string $publishedAt,
        string $right,
    ): void {
        Wire::includes($right, ['download', 'install', 'activate']);
        if ($terms->productId !== $product || $terms->rights->$right !== true) {
            throw new ProtocolError('entitlement_required');
        }
        if ($terms->baseTargetRef === $targetRef) {
            return;
        }
        $published = Wire::utc($publishedAt);
        if ($terms->rights->updates !== true || $terms->updateWindow === null
            || $published < Wire::utc($terms->updateWindow->start) || $published >= Wire::utc($terms->updateWindow->end)
        ) {
            throw new ProtocolError('entitlement_release_ineligible');
        }
    }

    public static function requireActivePair(
        LicenseBinding $binding,
        Envelope $grant,
        Envelope $status,
    ): void {
        $binding->check($grant);
        $binding->check($status);
        if ($status->signed->state !== 'active' || $grant->signed->issuerId !== $status->signed->issuerId
            || $grant->signed->epoch !== $status->signed->epoch
            || $grant->signed->activationId !== $status->signed->activationId
            || $grant->signed->activationGeneration !== $status->signed->activationGeneration
            || $grant->signed->grantSerial !== $status->signed->grantSerial
        ) {
            throw new ProtocolError('entitlement_required');
        }
    }
}
