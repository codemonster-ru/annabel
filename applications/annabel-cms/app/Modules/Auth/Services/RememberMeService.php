<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Models\User;
use Psr\Clock\ClockInterface;

class RememberMeService
{
    /** @var array{value: string, expires: int}|null */
    private ?array $replacement = null;

    public function __construct(
        private ClockInterface $clock,
        private AccessTransaction $transaction,
        private AccessState $access,
        private AccessPolicy $policy,
    ) {
    }

    public function issue(AuthenticatedUser $user, int $authUntil, int $lifetime): ?string
    {
        return $this->transaction->run(function () use ($user, $authUntil, $lifetime): ?string {
            $model = User::find($user->id);
            if (!$model instanceof User || $model->auth_version !== $user->authVersion || $this->eligible($model) === null) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $written = db()->table('users')->where('id', $user->id)->where('auth_version', $user->authVersion)
                ->update([
                    'remember_token' => self::tokenHash($token, $user->authVersion),
                    'remember_expires_at' => $this->clock->now()->getTimestamp() + $lifetime,
                    'remember_auth_until' => $authUntil,
                ]);

            return $written === 1 ? $user->id . '|' . $token : null;
        });
    }

    /** @return array{user: AuthenticatedUser, auth_until: int, value: string, expires: int}|null */
    public function consume(#[\SensitiveParameter] ?string $cookie, ?string $expectedAccount = null): ?array
    {
        if ($cookie === null || !preg_match('/\A([1-9][0-9]{0,18})\|([a-f0-9]{64})\z/D', $cookie, $parts)) {
            return null;
        }
        [, $id, $token] = $parts;
        if ($expectedAccount !== null && $expectedAccount !== $id) {
            return null;
        }

        return $this->transaction->run(function () use ($id, $token): ?array {
            $user = User::find($id);
            $now = $this->clock->now()->getTimestamp();
            if (!$user instanceof User || !is_string($user->remember_token)
                || $user->remember_expires_at === null || $user->remember_expires_at <= $now
                || $user->remember_auth_until === null || $user->remember_auth_until <= $now
                || !hash_equals($user->remember_token, $hash = self::tokenHash($token, $user->auth_version))
                || ($identity = $this->eligible($user)) === null
            ) {
                return null;
            }

            $newToken = bin2hex(random_bytes(32));
            $count = db()->table('users')->where('id', $user->id)->where('auth_version', $identity->authVersion)
                ->where('remember_token', $hash)->where('remember_expires_at', '>', $now)->where('remember_auth_until', '>', $now)
                ->update(['remember_token' => self::tokenHash($newToken, $identity->authVersion)]);
            if ($count !== 1) {
                return null;
            }

            return ['user' => $identity, 'auth_until' => $user->remember_auth_until,
                'value' => $user->id . '|' . $newToken, 'expires' => $user->remember_expires_at];
        });
    }

    public function queueReplacement(#[\SensitiveParameter] string $value, int $expires): void
    {
        $this->replacement = ['value' => $value, 'expires' => $expires];
    }

    /** @return array{value: string, expires: int}|null */
    public function takeReplacement(): ?array
    {
        $replacement = $this->replacement;
        $this->replacement = null;

        return $replacement;
    }

    public function forget(int|string $userId): void
    {
        db()->table('users')->where('id', $userId)
            ->update(['remember_token' => null, 'remember_expires_at' => null, 'remember_auth_until' => null]);
    }

    private function eligible(User $user): ?AuthenticatedUser
    {
        $identity = $this->access->identity($user);

        return $identity !== null && !$identity->temporaryPassword && !$this->policy->isPrivileged($user->id)
            && $identity->hasPermission(AccessState::PANEL) ? $identity : null;
    }

    private static function tokenHash(#[\SensitiveParameter] string $token, int $version): string
    {
        return hash('sha256', $version . ':' . $token);
    }
}
