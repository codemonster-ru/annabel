<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Models\User;
use Psr\Clock\ClockInterface;

class RememberMeService
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function issue(AuthenticatedUser $user): ?string
    {
        $token = bin2hex(random_bytes(32));
        $written = db()->table('users')
            ->where('id', $user->id)
            ->where('auth_version', $user->authVersion)
            ->where('temporary_password', 0)
            ->update(['remember_token' => hash('sha256', $token)]);
        if ($written !== 1) {
            return null;
        }

        return $user->id . '|' . $token;
    }

    public function consume(?string $cookie): ?User
    {
        if (!is_string($cookie) || $cookie === '') {
            return null;
        }

        [$userId, $token] = array_pad(explode('|', $cookie, 2), 2, null);

        if (!is_string($userId) || !is_string($token) || $token === '') {
            return null;
        }

        $user = User::find($userId);

        if (
            !$user instanceof User
            || !$user->isActiveAt($this->clock->now())
            || $user->temporary_password
            || !is_string($user->remember_token)
            || $user->remember_token === ''
            || !hash_equals($user->remember_token, hash('sha256', $token))
        ) {
            return null;
        }

        return $user;
    }

    public function forget(int|string $userId): void
    {
        db()->table('users')->where('id', $userId)->update(['remember_token' => null]);
    }
}
