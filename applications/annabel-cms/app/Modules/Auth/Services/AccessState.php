<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Models\User;
use Psr\Clock\ClockInterface;

final class AccessState
{
    public const SYSTEM_ROLE = 'admin';
    public const PANEL = 'admin.access';

    public function __construct(private PermissionRegistry $permissions, private ClockInterface $clock)
    {
    }

    public function identity(User $user): ?AuthenticatedUser
    {
        $now = $this->clock->now();
        if (!$user->isActiveAt($now) || $user->auth_version < 1) {
            return null;
        }

        $assignments = db()->select(
            'SELECT users.auth_version, roles.code, roles.is_active, roles.active_from, roles.active_until,
                    role_user.active_from AS membership_from, role_user.active_until AS membership_until,
                    role_permission.permission
             FROM users LEFT JOIN role_user ON users.id = role_user.user_id
             LEFT JOIN roles ON roles.id = role_user.role_id
             LEFT JOIN role_permission ON role_permission.role_id = roles.id
             WHERE users.id = ?',
            [$user->id],
        );
        if ($assignments === [] || (int) $assignments[0]['auth_version'] !== $user->auth_version) {
            return null;
        }

        $date = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $roles = [];
        $permissions = [];
        $system = false;
        foreach ($assignments as $row) {
            if (!(bool) $row['is_active']
                || ($row['active_from'] !== null && $row['active_from'] > $date)
                || ($row['active_until'] !== null && $row['active_until'] < $date)
                || ($row['membership_from'] !== null && $row['membership_from'] > $date)
                || ($row['membership_until'] !== null && $row['membership_until'] < $date)
            ) {
                continue;
            }

            $role = $row['code'];
            if ($role === self::SYSTEM_ROLE) {
                $system = !$user->temporary_password
                    && $user->active_from === null && $user->active_until === null
                    && $row['active_from'] === null && $row['active_until'] === null
                    && $row['membership_from'] === null && $row['membership_until'] === null;
                if (!$system) {
                    continue;
                }
            }
            if (is_string($role)) {
                $roles[$role] = true;
            }
            $code = $row['permission'];
            if ($role !== self::SYSTEM_ROLE && is_string($code) && $code !== 'modules.manage' && $this->permissions->has($code)) {
                $permissions[$code] = true;
            }
        }

        return new AuthenticatedUser(
            $user->id,
            (string) $user->username,
            (string) $user->email,
            array_keys($roles),
            $system ? array_column($this->permissions->all(), 'code') : array_keys($permissions),
            $user->auth_version,
            $system,
            $user->temporary_password,
            $user->admin_locale,
            $user->email_verified_at !== null,
        );
    }
}
