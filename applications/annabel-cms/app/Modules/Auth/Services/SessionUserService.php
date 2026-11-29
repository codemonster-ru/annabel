<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Http\Request;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Psr\Clock\ClockInterface;

class SessionUserService implements UserSessionInterface
{
    private const REMEMBER_COOKIE = 'annabel_remember';
    private const REMEMBER_TTL_SECONDS = 2592000;

    public function __construct(
        private CsrfTokenManager $csrf,
        private RememberMeService $remember,
        private AccessState $access,
        private AccessConfirmation $confirmation,
        private ClockInterface $clock,
    ) {
    }

    public function current(bool $forceRefresh = false): ?AuthenticatedUser
    {
        $session = session()->get('user');
        if (!is_array($session)) {
            return $this->restoreFromRememberCookie();
        }

        $now = $this->clock->now()->getTimestamp();
        $authUntil = $session['auth_until'] ?? null;
        $lastActivity = $session['last_activity'] ?? null;
        if (!is_int($authUntil) || !is_int($lastActivity) || $now >= $authUntil || $lastActivity > $now) {
            $this->logout();

            return null;
        }
        $id = $session['id'] ?? null;
        $version = $session['auth_version'] ?? null;
        $user = is_int($id) || is_string($id) ? User::find($id) : null;
        $identity = $user instanceof User ? $this->access->identity($user) : null;
        if ($identity === null || $identity->authVersion !== $version) {
            $this->logout();

            return null;
        }
        $idle = self::duration('cms.session_idle_seconds', 1800);
        if ($now - $lastActivity >= $idle) {
            return $this->restoreFromRememberCookie($authUntil, (string) $identity->id);
        }

        if ($lastActivity !== $now) {
            $session['last_activity'] = $now;
            session()->put('user', $session);
        }

        return $identity;
    }

    public function login(AuthenticatedUser $user, bool $remember = false): ?string
    {
        $model = User::find($user->id);
        $identity = $model instanceof User ? $this->access->identity($model) : null;
        if ($identity === null || $identity->authVersion !== $user->authVersion) {
            throw new HttpException(401);
        }

        $authUntil = $this->clock->now()->getTimestamp() + self::duration('cms.session_absolute_seconds', 86400);
        $this->store($identity, $authUntil);

        return $remember && !$identity->temporaryPassword
            ? $this->remember->issue($identity, $authUntil, $this->rememberCookieLifetime()) : null;
    }

    public function logout(): void
    {
        $this->remember->takeReplacement();
        session()->invalidate();
        $this->csrf->regenerateToken();
    }

    public function hasRole(string $role, bool $strict = false): bool
    {
        $user = $this->current($strict);

        return $user !== null && !$user->temporaryPassword && $user->hasRole($role);
    }

    public function forgetRememberToken(int|string $userId): void
    {
        $this->remember->forget($userId);
    }

    public function rememberCookieName(): string
    {
        return self::REMEMBER_COOKIE;
    }

    public function rememberCookieLifetime(): int
    {
        return self::duration('cms.remember_seconds', self::REMEMBER_TTL_SECONDS);
    }

    private function store(AuthenticatedUser $user, int $authUntil): void
    {
        session()->regenerateId();
        $this->confirmation->forget();
        session()->put('user', [
            'id' => $user->id,
            'auth_version' => $user->authVersion,
            'auth_until' => $authUntil,
            'last_activity' => $this->clock->now()->getTimestamp(),
        ]);
        $this->csrf->regenerateToken();
    }

    private function restoreFromRememberCookie(?int $sessionDeadline = null, ?string $expectedAccount = null): ?AuthenticatedUser
    {
        $request = app(Request::class);
        $cookie = $request instanceof Request ? ($request->getCookieParams()[self::REMEMBER_COOKIE] ?? null) : null;
        $restored = $this->remember->consume(is_string($cookie) ? $cookie : null, $expectedAccount);
        if ($restored === null) {
            if ($sessionDeadline !== null) {
                $this->logout();
            }

            return null;
        }

        $deadline = min($sessionDeadline ?? PHP_INT_MAX, $restored['auth_until']);
        $this->store($restored['user'], $deadline);
        $this->remember->queueReplacement($restored['value'], $restored['expires']);

        return $restored['user'];
    }

    private static function duration(string $key, int $maximum): int
    {
        return max(60, min($maximum, (int) config($key, $maximum)));
    }
}
