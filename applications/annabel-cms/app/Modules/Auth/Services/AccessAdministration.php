<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Models\Role;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Database\Contracts\ConnectionInterface;

final class AccessAdministration
{
    public function __construct(
        private AccessTransaction $transaction,
        private AccessState $access,
        private AccessPolicy $policy,
        private AccessConfirmation $confirmation,
        private PermissionRegistry $permissions,
        private AccountCredentials $credentials,
    ) {
    }

    /**
     * @param array{username:string, email:string, is_active:bool, active_from:?string, active_until:?string} $fields
     * @param list<array{role_id:int, active_from:?string, active_until:?string}>|null $memberships
     */
    public function saveUser(AuthenticatedUser $session, ?string $id, array $fields, ?array $memberships, int $revision): User
    {
        return $this->transaction->run(function (int $systemRole) use ($session, $id, $fields, $memberships, $revision): User {
            $actor = $this->actor($session);
            if ($id === null) {
                $this->policy->requireAbility($actor, 'users.create');
                if ($memberships !== null && $memberships !== []) {
                    throw new HttpException(403, 'Set up the account before assigning roles.');
                }
                $this->requireUniqueUser($fields['username'], $fields['email']);
                $user = new User();
                $user->fill($fields);
                $user->password = $this->credentials->hash(bin2hex(random_bytes(32)));
                $user->temporary_password = true;
                $user->auth_version = 1;
                $user->access_revision = 1;
                $this->save($user);
                $this->transaction->audit($actor->id, 'user.create', "user:{$user->id}", $this->activity($user));

                return $user;
            }

            $user = $this->user($id, $revision);
            $this->policy->requireTarget($actor, $user->id);
            $before = $this->activity($user);
            $identityChanged = $fields['username'] !== $user->username || $fields['email'] !== $user->email;
            $statusChanged = $before !== array_intersect_key($fields, $before);
            $privileged = $this->policy->isPrivileged($id);
            $actual = $this->memberships($id);
            $desired = $memberships === null ? $actual : $this->indexMemberships($memberships);
            $changed = [];
            foreach ($actual + $desired as $roleId => $membership) {
                if (($actual[$roleId] ?? null) !== ($desired[$roleId] ?? null)) {
                    $changed[$roleId] = $membership;
                }
            }

            if (!$statusChanged && !$identityChanged && $changed === []) {
                return $user;
            }

            if ($statusChanged || $identityChanged) {
                $this->policy->requireAbility($actor, 'users.update');
            }
            if ($identityChanged) {
                if (!$actor->superadministrator || $privileged) {
                    throw new HttpException(403, 'This account identity cannot be changed here.');
                }
                $this->confirmation->requireRecent($actor);
                $this->requireUniqueUser($fields['username'], $fields['email'], $id);
                $user->setAttribute('email_verified_at', null);
            }

            if ($statusChanged && !$actor->superadministrator && in_array(AccessState::PANEL, $this->policy->potentialCodes($id), true)) {
                throw new HttpException(403, 'Only a superadministrator can change access to the administration panel.');
            }
            if ($statusChanged && $this->policy->hasSystemMembership($id)
                && ($fields['active_from'] !== null || $fields['active_until'] !== null)
            ) {
                throw new HttpException(403, 'System accounts require permanent activity settings.');
            }

            $sensitiveMembership = false;
            if ($changed !== [] || ($statusChanged && $actual !== [] && !$actor->superadministrator)) {
                $this->policy->requireAbility($actor, 'users.roles.manage');
                $review = $statusChanged && !$actor->superadministrator ? $actual + $desired : $changed;
                foreach (array_keys($review) as $roleId) {
                    if ($roleId === $systemRole) {
                        throw new HttpException(403, 'Use the superadministrator operation for system membership.');
                    }
                    if (Role::find($roleId) === null) {
                        throw new HttpException(422, 'A selected role does not exist.');
                    }
                    $codes = $this->policy->roleCodes($roleId);
                    $this->policy->requireGrant($actor, $codes);
                    if (isset($desired[$roleId]) && $user->temporary_password && $codes !== []) {
                        throw new HttpException(409, 'The user must complete password setup before receiving permissions.', [
                            'X-Annabel-Error-Code' => 'password_setup_required',
                        ]);
                    }
                    $sensitiveMembership = $sensitiveMembership || $this->hasRestricted($codes);
                }
            }

            $user->fill($fields);
            ++$user->access_revision;
            if ($identityChanged || $statusChanged || $sensitiveMembership) {
                $this->credentials->revoke($user);
            }
            if ($sensitiveMembership || ($privileged && ($statusChanged || $changed !== [])) || ($statusChanged && $actor->superadministrator)) {
                $this->confirmation->requireRecent($actor);
            }
            $this->save($user);
            foreach (array_keys($changed) as $roleId) {
                $this->writeMembership($id, $roleId, $desired[$roleId] ?? null);
            }
            $this->transaction->audit($actor->id, 'user.update', "user:{$id}", [
                'before' => $before,
                'after' => $this->activity($user),
                'identity_changed' => $identityChanged,
                'memberships_before' => array_intersect_key($actual, $changed),
                'memberships_after' => array_intersect_key($desired, $changed),
            ]);

            return $user;
        });
    }

    public function deleteUser(AuthenticatedUser $session, string $id, int $revision): void
    {
        $this->transaction->run(function () use ($session, $id, $revision): void {
            $actor = $this->actor($session);
            $this->policy->requireAbility($actor, 'users.delete');
            $user = $this->user($id, $revision);
            $this->policy->requireTarget($actor, $id);
            $memberships = $this->memberships($id);
            if ($memberships !== []) {
                $this->policy->requireAbility($actor, 'users.roles.manage');
                $codes = $this->policy->potentialCodes($id);
                $this->policy->requireGrant($actor, $codes);
            }
            if ($actor->superadministrator) {
                $this->confirmation->requireRecent($actor);
            }
            db()->table('cms_account_email_tokens')->where('user_id', $id)->delete();
            if (!$user->delete()) {
                throw new \RuntimeException('Unable to delete the account.');
            }
            $this->transaction->audit($actor->id, 'user.delete', "user:{$id}", [
                'activity' => $this->activity($user),
                'memberships' => $memberships,
            ]);
        });
    }

    /**
     * @param array{name:string, code:string, description:?string, sort_order:int, is_active:bool, active_from:?string, active_until:?string} $fields
     * @param list<string>|null $permissions
     */
    public function saveRole(AuthenticatedUser $session, ?string $id, array $fields, ?array $permissions, int $revision): Role
    {
        return $this->transaction->run(function (int $systemRole) use ($session, $id, $fields, $permissions, $revision): Role {
            $actor = $this->actor($session);
            if ($fields['code'] === AccessState::SYSTEM_ROLE || ($id !== null && (int) $id === $systemRole)) {
                throw new HttpException(403, 'The system role is immutable.');
            }
            $role = $id === null ? new Role() : $this->role($id, $revision);
            if ($id === null && $permissions !== null && $permissions !== []) {
                throw new HttpException(403, 'Create the role before assigning permissions.');
            }
            $oldCodes = $id === null ? [] : $this->policy->roleCodes($id);
            $this->policy->requireGrant($actor, $oldCodes);
            $newCodes = $permissions ?? $oldCodes;
            foreach ($oldCodes as $code) {
                if (!$this->permissions->has($code) && !in_array($code, $newCodes, true)) {
                    $newCodes[] = $code;
                }
            }
            sort($newCodes);
            $before = $id === null ? [] : $this->activity($role);
            $after = array_intersect_key($fields, $this->activity($role));
            $changed = $oldCodes !== $newCodes;
            $activityChanged = $id !== null && $before !== $after;
            $metadataChanged = $id !== null && ($activityChanged || $fields['code'] !== $role->code || $fields['name'] !== $role->name
                || $fields['description'] !== $role->description || $fields['sort_order'] !== $role->sort_order);
            if ($id === null || $metadataChanged) {
                $this->policy->requireAbility($actor, $id === null ? 'roles.create' : 'roles.update');
                $this->requireUniqueRole($fields['code'], $fields['name'], $id);
            }
            $affected = [];
            $sensitive = false;
            if ($changed || $activityChanged) {
                $this->policy->requireAbility($actor, 'roles.permissions.manage');
                $this->policy->requireGrant($actor, $newCodes);
                $affected = $id === null ? [] : db()->table('role_user')->where('role_id', $id)->get();
                $sensitive = $this->hasRestricted([...$oldCodes, ...$newCodes]);
                $protectedAffected = false;
                foreach ($affected as $row) {
                    $target = (string) $row['user_id'];
                    if (!$actor->superadministrator) {
                        $this->policy->requireTarget($actor, $target);
                    } else {
                        $protectedAffected = $protectedAffected || $this->policy->isPrivileged($target);
                        $user = User::find($target);
                        if (!$user instanceof User || ($sensitive && $user->temporary_password && array_diff($newCodes, $oldCodes) !== [])) {
                            throw new HttpException(409, 'An affected user has not completed password setup.', [
                                'X-Annabel-Error-Code' => 'password_setup_required',
                            ]);
                        }
                    }
                }
                if ($actor->superadministrator && ($sensitive || $protectedAffected)) {
                    $this->confirmation->requireRecent($actor);
                }
            }
            if ($id !== null && !$changed && !$metadataChanged) {
                return $role;
            }
            $role->fill($fields);
            $role->access_revision = $id === null ? 1 : $role->access_revision + 1;
            $this->save($role);
            if ($changed) {
                foreach (array_diff($oldCodes, $newCodes) as $code) {
                    db()->table('role_permission')->where('role_id', $role->id)->where('permission', $code)->delete();
                }
                foreach (array_diff($newCodes, $oldCodes) as $code) {
                    if (!$this->permissions->has($code)) {
                        throw new HttpException(422, 'A selected permission does not exist.');
                    }
                    if (!db()->table('role_permission')->insert(['role_id' => $role->id, 'permission' => $code])) {
                        throw new \RuntimeException('Unable to record the permission.');
                    }
                }
            }
            if (($changed || $activityChanged) && $sensitive) {
                foreach ($affected as $row) {
                    $user = User::find((string) $row['user_id']);
                    if ($user instanceof User && (string) $user->id !== (string) $actor->id) {
                        ++$user->access_revision;
                        $this->credentials->revoke($user);
                        $this->save($user);
                    }
                }
            }
            $this->transaction->audit($actor->id, $id === null ? 'role.create' : 'role.update', "role:{$role->id}", [
                'before' => $before,
                'after' => $after,
                'permissions_before' => $oldCodes,
                'permissions_after' => $newCodes,
            ]);

            return $role;
        });
    }

    public function deleteRole(AuthenticatedUser $session, string $id, int $revision): void
    {
        $this->transaction->run(function (int $systemRole) use ($session, $id, $revision): void {
            $actor = $this->actor($session);
            $this->policy->requireAbility($actor, 'roles.delete');
            if ((int) $id === $systemRole) {
                throw new HttpException(403, 'The system role is immutable.');
            }
            $role = $this->role($id, $revision);
            $codes = $this->policy->roleCodes($id);
            $this->policy->requireGrant($actor, $codes);
            if ($codes !== []) {
                $this->policy->requireAbility($actor, 'roles.permissions.manage');
            }
            if ($this->hasRestricted($codes)) {
                $this->confirmation->requireRecent($actor);
            }
            if (db()->table('role_user')->where('role_id', $id)->exists()) {
                throw new HttpException(409, 'Revoke all memberships before deleting the role.', [
                    'X-Annabel-Error-Code' => 'role_has_members',
                ]);
            }
            if (!$role->delete()) {
                throw new \RuntimeException('Unable to delete the role.');
            }
            $this->transaction->audit($actor->id, 'role.delete', "role:{$id}", ['permissions' => $codes]);
        });
    }

    public function setSuperadministrator(AuthenticatedUser $session, string $id, bool $grant, int $revision): void
    {
        $this->transaction->run(function (int $systemRole) use ($session, $id, $grant, $revision): void {
            $actor = $this->confirmedAdministrator($session);
            $user = $this->user($id, $revision);
            $this->policy->requireOther($actor, $id);
            if ($grant && (!$user->is_active || $user->temporary_password || $user->active_from !== null || $user->active_until !== null)) {
                throw new HttpException(409, 'An active account with a permanent password and no activity schedule is required.', [
                    'X-Annabel-Error-Code' => 'system_membership_ineligible',
                ]);
            }
            $old = $this->memberships($id)[$systemRole] ?? null;
            $new = $grant ? ['role_id' => $systemRole, 'active_from' => null, 'active_until' => null] : null;
            if ($old === $new) {
                return;
            }
            $this->writeMembership($id, $systemRole, $new);
            ++$user->access_revision;
            $this->credentials->revoke($user);
            $this->save($user);
            $this->transaction->audit($actor->id, 'user.superadministrator', "user:{$id}", ['before' => $old, 'after' => $new]);
        });
    }

    public function setTemporaryPassword(AuthenticatedUser $session, string $id, #[\SensitiveParameter] string $password, int $revision): void
    {
        $this->transaction->run(function () use ($session, $id, $password, $revision): void {
            $actor = $this->confirmedAdministrator($session);
            $user = $this->user($id, $revision);
            $this->policy->requireOther($actor, $id);
            if ($this->policy->isPrivileged($id)) {
                throw new HttpException(403, 'Privileged accounts use operator recovery.');
            }
            $this->credentials->replace($user, $password, true);
            $this->transaction->audit($actor->id, 'user.temporary_password', "user:{$id}", []);
        });
    }

    /** @param callable(int, AccountEmailPurpose, string, int): void $enqueue */
    public function invite(AuthenticatedUser $session, string $id, int $revision, AccountEmail $email, callable $enqueue): void
    {
        $this->transaction->run(function () use ($session, $id, $revision, $email, $enqueue): void {
            $actor = $this->confirmedAdministrator($session);
            $user = $this->user($id, $revision);
            $this->policy->requireTarget($actor, $id);
            $email->schedule($user, AccountEmailPurpose::Invitation, $actor->id, $enqueue);
        });
    }

    /** @param callable(): void $transition */
    public function changeModuleState(
        AuthenticatedUser $session,
        string $module,
        string $action,
        bool $restoreGrants,
        callable $transition,
        ?string $correlation = null,
    ): void {
        $this->transaction->run(function () use ($session, $module, $action, $restoreGrants, $transition, $correlation): void {
            $actor = $this->confirmedAdministrator($session);
            $codes = $action === 'enable' ? $this->permissions->declaredModuleCodes($module) : [];
            $grants = $action === 'disable' ? $this->moduleAssignments($module)
                : ($codes === [] ? [] : db()->table('role_permission')->whereIn('permission', $codes)->get());
            if ($action === 'enable') {
                if (!$this->permissions->hasAdmittedVersion($module)) {
                    throw new HttpException(409, 'Update the module to its admitted version before enabling it.', [
                        'X-Annabel-Error-Code' => 'module_version_mismatch',
                    ]);
                }
                if ($grants !== [] && !$restoreGrants) {
                    throw new HttpException(409, 'Confirm restoration of the module permissions to enable it.', [
                        'X-Annabel-Error-Code' => 'module_restore_confirmation_required',
                    ]);
                }
            }
            $transition();
            if ($action === 'uninstall') {
                $grants = $this->retireModuleAssignments($module);
            }
            $audit = ['assignments' => $grants];
            if ($correlation !== null) {
                $audit['correlation'] = $correlation;
            }
            $this->transaction->audit($actor->id, 'module.' . $action, 'module:' . $module, $audit);
            $this->permissions->refresh();
        });
    }

    /** @return array{count:int,fingerprint:string} */
    public function previewModuleChange(AuthenticatedUser $session, string $module): array
    {
        $this->confirmedAdministrator($session);
        $grants = array_map(static fn (array $row): string => $row['role_id'] . ':' . $row['permission'], $this->moduleAssignments($module));
        sort($grants, SORT_STRING);

        return ['count' => count($grants), 'fingerprint' => hash('sha256', json_encode($grants, JSON_THROW_ON_ERROR))];
    }

    /** @param \Closure():void $prepare */
    public function authorizeModuleSchemaChange(
        AuthenticatedUser $session,
        ModuleDefinition $target,
        string $action,
        ConnectionInterface $connection,
        \Closure $prepare,
        ?string $correlation = null,
    ): void {
        if (config('cms.module_schema_maintenance') !== true
            && ($correlation === null || app(ModuleManager::class)->writersClosedFor() !== $correlation)
        ) {
            throw new HttpException(409, 'Module schema changes require an operator maintenance window.', [
                'X-Annabel-Error-Code' => 'module_maintenance_required',
            ]);
        }
        if (db()->getPdo() !== $connection->getPdo()) {
            throw new \RuntimeException('module_schema_connection_mismatch');
        }
        $this->transaction->run(function () use ($session, $target, $action, $prepare, $correlation): void {
            $actor = $this->confirmedAdministrator($session);
            $module = $target->name;
            $this->permissions->declaredModuleCodes($module, installed: false, digest: $target->digest);
            $prepare();
            $grants = $this->retireModuleAssignments($module);
            $audit = ['revoked' => $grants];
            if ($correlation !== null) {
                $audit['correlation'] = $correlation;
            }
            $this->transaction->audit($actor->id, 'module.prepare_' . $action, 'module:' . $module, $audit);
        });
    }

    /** @return list<array<string, mixed>> */
    private function moduleAssignments(string $module): array
    {
        $namespace = ModuleDefinition::permissionNamespace($module);
        if ($this->permissions->hasReservedNamespace($namespace)) {
            return [];
        }
        $prefix = $namespace . '.';

        return db()->select(
            'SELECT role_id, permission FROM role_permission WHERE LEFT(permission, ?) = ?',
            [strlen($prefix), $prefix],
        );
    }

    /** @return list<array<string, mixed>> */
    private function retireModuleAssignments(string $module): array
    {
        $grants = $this->moduleAssignments($module);
        foreach ($grants as $grant) {
            db()->table('role_permission')->where('role_id', $grant['role_id'])->where('permission', $grant['permission'])->delete();
        }
        foreach (array_unique(array_column($grants, 'role_id')) as $roleId) {
            db()->update('UPDATE roles SET access_revision = access_revision + 1 WHERE id = ?', [$roleId]);
        }

        return $grants;
    }

    private function actor(AuthenticatedUser $session): AuthenticatedUser
    {
        $user = User::find($session->id);
        $actor = $user instanceof User ? $this->access->identity($user) : null;
        if ($actor === null || $session->authVersion !== $actor->authVersion) {
            throw new HttpException(401);
        }
        $this->policy->requireAbility($actor, AccessState::PANEL);

        return $actor;
    }

    private function confirmedAdministrator(AuthenticatedUser $session): AuthenticatedUser
    {
        $actor = $this->actor($session);
        if (!$actor->superadministrator) {
            throw new HttpException(403);
        }
        $this->confirmation->requireRecent($actor);

        return $actor;
    }

    private function user(string $id, int $revision): User
    {
        $user = User::find($id);
        if (!$user instanceof User) {
            throw new HttpException(404);
        }
        $this->requireRevision($user->access_revision, $revision);

        return $user;
    }

    private function role(string $id, int $revision): Role
    {
        $role = Role::find($id);
        if (!$role instanceof Role) {
            throw new HttpException(404);
        }
        $this->requireRevision($role->access_revision, $revision);

        return $role;
    }

    private function requireRevision(int $actual, int $expected): void
    {
        if ($actual !== $expected) {
            throw new HttpException(409, 'The record changed. Reload it before saving.', [
                'X-Annabel-Error-Code' => 'revision_conflict',
            ]);
        }
    }

    /** @return array<int, array{role_id:int, active_from:?string, active_until:?string}> */
    private function memberships(string $id): array
    {
        $memberships = [];
        foreach (db()->table('role_user')->where('user_id', $id)->get() as $row) {
            $role = (int) $row['role_id'];
            $memberships[$role] = [
                'role_id' => $role,
                'active_from' => $row['active_from'] === null ? null : (string) $row['active_from'],
                'active_until' => $row['active_until'] === null ? null : (string) $row['active_until'],
            ];
        }

        return $memberships;
    }

    /**
     * @param list<array{role_id:int, active_from:?string, active_until:?string}> $rows
     * @return array<int, array{role_id:int, active_from:?string, active_until:?string}>
     */
    private function indexMemberships(array $rows): array
    {
        $memberships = [];
        foreach ($rows as $row) {
            $memberships[$row['role_id']] = $row;
        }

        return $memberships;
    }

    /** @param array{role_id:int, active_from:?string, active_until:?string}|null $membership */
    private function writeMembership(string $user, int $role, ?array $membership): void
    {
        $row = db()->table('role_user')->where('user_id', $user)->where('role_id', $role);
        if ($membership === null) {
            $row->delete();
        } elseif ($row->exists()) {
            $row->update(['active_from' => $membership['active_from'], 'active_until' => $membership['active_until']]);
        } elseif (!db()->table('role_user')->insert(['user_id' => $user] + $membership)) {
            throw new \RuntimeException('Unable to record the membership.');
        }
    }

    /** @param list<string> $codes */
    private function hasRestricted(array $codes): bool
    {
        foreach ($codes as $code) {
            if (!$this->permissions->isDelegable($code)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{is_active:bool, active_from:?string, active_until:?string} */
    private function activity(User|Role $record): array
    {
        return [
            'is_active' => (bool) $record->is_active,
            'active_from' => $record->active_from?->format('Y-m-d H:i:s'),
            'active_until' => $record->active_until?->format('Y-m-d H:i:s'),
        ];
    }

    private function requireUniqueUser(string $username, string $email, ?string $id = null): void
    {
        foreach ([User::findByUsername($username), User::findByEmail($email)] as $existing) {
            if ($existing !== null && (string) $existing->id !== $id) {
                throw new HttpException(422, 'The username or email is already in use.');
            }
        }
    }

    private function requireUniqueRole(string $code, string $name, ?string $id): void
    {
        $codeOwner = Role::findByCode($code);
        $nameOwner = Role::query()->where('name', $name)->first();
        foreach ([$codeOwner, $nameOwner] as $existing) {
            if ($existing instanceof Role && (string) $existing->id !== $id) {
                throw new HttpException(422, 'The role name or code is already in use.');
            }
        }
    }

    private function save(User|Role $record): void
    {
        if (!$record->save()) {
            throw new \RuntimeException('Unable to persist the access change.');
        }
    }
}
