<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Http\Request;
use Codemonster\Security\Csrf\CsrfTokenManager;

class SessionUserService implements UserSessionInterface
{
    private const REMEMBER_COOKIE = 'annabel_remember';
    private const REMEMBER_TTL_SECONDS = 2592000;

    public function __construct(
        private CsrfTokenManager $csrf,
        private RememberMeService $remember,
        private AccessState $access,
        private AccessConfirmation $confirmation,
    ) {
    }

    public function current(bool $forceRefresh = false): ?AuthenticatedUser
    {
        $session = session()->get('user');
        if (!is_array($session)) {
            return $this->restoreFromRememberCookie();
        }

        $id = $session['id'] ?? null;
        $version = $session['auth_version'] ?? null;
        $user = is_int($id) || is_string($id) ? User::find($id) : null;
        $identity = $user instanceof User ? $this->access->identity($user) : null;
        if ($identity === null || $identity->authVersion !== $version) {
            $this->logout();

            return null;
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

        $this->store($identity);

        return $remember && !$identity->temporaryPassword ? $this->remember->issue($identity) : null;
    }

    public function logout(): void
    {
        session()->forgetMany(['user', 'user_checked_at', 'intended_url']);
        $this->confirmation->forget();
        session()->regenerateId();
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
        return self::REMEMBER_TTL_SECONDS;
    }

    private function store(AuthenticatedUser $user): void
    {
        session()->regenerateId();
        $this->confirmation->forget();
        session()->put('user', ['id' => $user->id, 'auth_version' => $user->authVersion]);
        $this->csrf->regenerateToken();
    }

    private function restoreFromRememberCookie(): ?AuthenticatedUser
    {
        $request = app(Request::class);
        if (!$request instanceof Request) {
            return null;
        }

        $user = $this->remember->consume($request->getCookieParams()[self::REMEMBER_COOKIE] ?? null);
        $identity = $user instanceof User ? $this->access->identity($user) : null;
        if ($identity === null || $identity->temporaryPassword || !$identity->hasPermission(AccessState::PANEL)) {
            return null;
        }

        $this->store($identity);

        return $identity;
    }
}
