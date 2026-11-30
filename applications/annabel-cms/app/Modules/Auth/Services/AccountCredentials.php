<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Models\User;

final class AccountCredentials
{
    public function __construct(
        private AccessTransaction $transaction,
        private AccessPolicy $policy,
        private AccessState $access,
        private PasswordResetTokenService $tokens,
    ) {
    }

    public function hash(#[\SensitiveParameter] string $password): string
    {
        if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new HttpException(422, 'Use a password between 8 and 72 bytes.');
        }

        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function revoke(User $user): void
    {
        $user->auth_version = max(1, $user->auth_version + 1);
        $user->remember_token = null;
        $user->remember_expires_at = null;
        $user->remember_auth_until = null;
        $this->tokens->deleteForUser((int) $user->id);
        db()->table('cms_account_email_tokens')->where('user_id', $user->id)->delete();
    }

    public function replace(User $user, #[\SensitiveParameter] string $password, bool $temporary = false): void
    {
        $user->password = $this->hash($password);
        $user->temporary_password = $temporary;
        ++$user->access_revision;
        $this->revoke($user);
        if (!$user->save()) {
            throw new \RuntimeException('Unable to persist credentials.');
        }
    }

    public function changeOwn(AuthenticatedUser $session, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $password): void
    {
        $this->transaction->run(function () use ($session, $currentPassword, $password): void {
            $user = User::find($session->id);
            $identity = $user instanceof User ? $this->access->identity($user) : null;
            if (!$user instanceof User || $identity === null || $session->authVersion !== $identity->authVersion) {
                throw new HttpException(401);
            }
            if (!$identity->temporaryPassword && !$identity->hasPermission(AccessState::PANEL)) {
                throw new HttpException(403);
            }
            if (!password_verify($currentPassword, $user->password) || password_verify($password, $user->password)) {
                throw new HttpException(422, 'Verify the current password and choose a different new password.');
            }
            $this->replace($user, $password);
            $this->transaction->audit($user->id, 'user.password_change', "user:{$user->id}", []);
        });
    }

    /** @return array{user:User, token:string}|null */
    public function issueReset(string $email, int $lifetime): ?array
    {
        return $this->transaction->run(function () use ($email, $lifetime): ?array {
            $user = User::findByEmail($email);
            if (!$user instanceof User || !$this->canReset($user)) {
                return null;
            }

            return ['user' => $user, 'token' => $this->tokens->issue($user, $lifetime)];
        });
    }

    public function recoverOrdinary(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): void
    {
        $this->transaction->run(function () use ($token, $password): void {
            $record = $this->tokens->validRecord($token);
            $user = $record === null ? null : User::find((string) $record['user_id']);
            if (!$user instanceof User || $user->auth_version !== (int) $record['auth_version']
                || !$this->canReset($user)
            ) {
                throw new HttpException(422, 'The password reset link is invalid or expired.');
            }
            $this->replace($user, $password);
            $this->transaction->audit('self-service', 'user.password_reset', "user:{$user->id}", []);
        });
    }

    private function canReset(User $user): bool
    {
        return $user->email_verified_at instanceof \DateTimeImmutable
            && !$user->temporary_password && !$this->policy->isPrivileged($user->id)
            && $this->access->identity($user)?->hasPermission(AccessState::PANEL) === true;
    }

    public function recoverPrivileged(int $id, #[\SensitiveParameter] string $password, bool $restoreSystem = false): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new HttpException(403);
        }

        $this->transaction->run(function (int $systemRole) use ($id, $password, $restoreSystem): void {
            $user = User::find($id);
            if (!$user instanceof User || ($restoreSystem && $this->transaction->hasPermanentAdministrator())) {
                throw new HttpException(409, 'System recovery requires a confirmed account and no working superadministrator.');
            }
            if ($this->policy->hasSystemMembership($id) || $restoreSystem) {
                $role = db()->table('roles')->where('id', $systemRole)->first();
                if (!(bool) $role['is_active'] || $role['active_from'] !== null || $role['active_until'] !== null) {
                    $otherMembers = db()->table('role_user')->where('role_id', $systemRole)->where('user_id', '!=', $id)->exists();
                    if ($otherMembers) {
                        throw new HttpException(409, 'Operator review of other system memberships is required before restoring the system role.');
                    }
                    db()->table('roles')->where('id', $systemRole)->update([
                        'is_active' => 1,
                        'active_from' => null,
                        'active_until' => null,
                    ]);
                }
                $membership = db()->table('role_user')->where('role_id', $systemRole)->where('user_id', $id);
                if ($membership->exists()) {
                    $membership->update(['active_from' => null, 'active_until' => null]);
                } elseif (!db()->table('role_user')->insert(['role_id' => $systemRole, 'user_id' => $id])) {
                    throw new \RuntimeException('Unable to restore system membership.');
                }
                $user->is_active = true;
                $user->active_from = null;
                $user->active_until = null;
            } elseif (!$this->policy->isPrivileged($id)) {
                throw new HttpException(403, 'Select an account with protected permissions.');
            }
            $this->replace($user, $password);
            $this->transaction->audit('local-operator', 'user.privileged_recovery', "user:{$id}", ['restore_system' => $restoreSystem]);
        }, false);
    }
}
