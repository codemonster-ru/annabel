<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use stdClass;

final class LicenseTerms
{
    public static function read(stdClass $value): stdClass
    {
        $terms = Wire::object($value, ['productId', 'model', 'baseTargetRef', 'rights', 'updateWindow', 'supportWindow']);
        Wire::product($terms->productId);
        Wire::includes($terms->model, ['perpetual_with_updates']);
        Wire::digest($terms->baseTargetRef);
        $rights = Wire::object($terms->rights, ['download', 'install', 'activate', 'continueUse', 'updates', 'support']);
        foreach (get_object_vars($rights) as $right) {
            Wire::includes($right, [true, false]);
        }
        Wire::includes($rights->continueUse, [true]);
        self::window($terms->updateWindow, $rights->updates);
        self::window($terms->supportWindow, $rights->support);

        return $terms;
    }

    private static function window(mixed $value, bool $enabled): void
    {
        if (!$enabled) {
            Wire::includes($value, [null]);
            return;
        }
        $window = Wire::object($value, ['start', 'end']);
        if (Wire::utc($window->start) >= Wire::utc($window->end)) {
            throw new ProtocolError('invalid_document_interval');
        }
    }
}
