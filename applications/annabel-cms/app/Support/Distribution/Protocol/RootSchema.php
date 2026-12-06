<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use stdClass;

final class RootSchema
{
    public static function check(stdClass $root, DocumentType $type): void
    {
        $scope = $type === DocumentType::DistributionRoot ? ['repositoryId', 'publisherId'] : ['issuerId'];
        Wire::object($root, ['type', 'format', ...$scope, 'rootVersion', 'epoch', 'issuedAt', 'expiresAt', 'keys', 'roles']);
        foreach ($scope as $field) {
            Wire::segment($root->$field);
        }
        Wire::integer($root->rootVersion);
        Wire::integer($root->epoch);

        $keys = [];
        foreach (Wire::list($root->keys, 3, ReferenceProfile::ROOT_KEYS) as $key) {
            $key = Wire::object($key, ['kid', 'publicKey', 'notBefore', 'notAfter']);
            $kid = Wire::digest($key->kid);
            if (hash('sha256', Wire::base64($key->publicKey, 32)) !== $kid
                || Wire::utc($key->notBefore) >= Wire::utc($key->notAfter)
                || isset($keys[$kid])
            ) {
                throw new ProtocolError('invalid_root_key');
            }

            $keys[$kid] = true;
        }
        Wire::ordered(array_keys($keys));

        $roles = $type === DocumentType::DistributionRoot ? ['root', 'catalogue', 'freshness'] : ['root', 'issuer'];
        $assignments = Wire::object($root->roles, $roles);
        foreach ($roles as $role) {
            $assignment = Wire::object($assignments->$role, ['kids', 'threshold']);
            $rootRole = $role === 'root';
            Wire::includes($assignment->threshold, [$rootRole ? 2 : 1]);
            $assigned = Wire::list($assignment->kids, $rootRole ? 3 : 1, $rootRole ? 3 : 2);
            foreach ($assigned as $kid) {
                if (!isset($keys[Wire::digest($kid)])) {
                    throw new ProtocolError('invalid_root_role');
                }

                unset($keys[$kid]);
            }
            Wire::ordered($assigned);
        }

        if ($keys !== []) {
            throw new ProtocolError('invalid_root_role');
        }
    }
}
