<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;

final class AccessPolicy
{
    public function __construct(
        private AuthorizationInterface $authorization,
        private PermissionRegistry $permissions,
    ) {
    }

    public function requireAbility(AuthenticatedUser $actor, string $ability): void
    {
        if ($this->authorization->denies($actor, $ability)) {
            throw new HttpException(403);
        }
    }

    public function requireOther(AuthenticatedUser $actor, int|string $target): void
    {
        if ((string) $actor->id === (string) $target) {
            throw new HttpException(403, 'You cannot change your own administrative access.');
        }
    }

    public function requireTarget(AuthenticatedUser $actor, int|string $target): void
    {
        if (!$this->canManageTarget($actor, $target)) {
            throw new HttpException(403);
        }
    }

    public function canManageTarget(AuthenticatedUser $actor, int|string $target): bool
    {
        if ((string) $actor->id === (string) $target) {
            return false;
        }
        if ($actor->superadministrator) {
            return true;
        }
        if ($this->isPrivileged($target)) {
            return false;
        }
        foreach ($this->potentialCodes($target) as $code) {
            if ($code !== AccessState::PANEL && !$actor->hasPermission($code)) {
                return false;
            }
        }

        return true;
    }

    public function isPrivileged(int|string $target): bool
    {
        if ($this->hasSystemMembership($target)) {
            return true;
        }

        foreach ($this->potentialCodes($target) as $code) {
            if ($code !== AccessState::PANEL && !$this->permissions->isDelegable($code)) {
                return true;
            }
        }

        return false;
    }

    public function hasSystemMembership(int|string $target): bool
    {
        return db()->selectOne(
            'SELECT roles.id FROM role_user JOIN roles ON roles.id = role_user.role_id
             WHERE role_user.user_id = ? AND roles.code = ?',
            [$target, AccessState::SYSTEM_ROLE],
        ) !== null;
    }

    /** @return list<string> */
    public function potentialCodes(int|string $target): array
    {
        return $this->codes(db()->select(
            'SELECT DISTINCT role_permission.permission FROM role_user
             JOIN role_permission ON role_permission.role_id = role_user.role_id WHERE role_user.user_id = ?',
            [$target],
        ));
    }

    /** @return list<string> */
    public function roleCodes(int|string $role): array
    {
        return $this->codes(db()->table('role_permission')->where('role_id', $role)->get());
    }

    /** @param list<string> $codes */
    public function requireGrant(AuthenticatedUser $actor, array $codes): void
    {
        if (!$this->canGrant($actor, $codes)) {
            throw new HttpException(403, 'The permission is outside your delegation authority.');
        }
    }

    /** @param list<string> $codes */
    public function canGrant(AuthenticatedUser $actor, array $codes): bool
    {
        if ($actor->superadministrator) {
            return true;
        }
        foreach ($codes as $code) {
            if (!$this->permissions->isDelegable($code) || !$actor->hasPermission($code)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function codes(array $rows): array
    {
        $codes = [];
        foreach ($rows as $row) {
            if (is_string($row['permission'])) {
                $codes[] = $row['permission'];
            }
        }
        sort($codes);

        return $codes;
    }
}
