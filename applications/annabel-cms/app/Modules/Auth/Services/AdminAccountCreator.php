<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Models\User;

class AdminAccountCreator
{
    public function __construct(private AccessTransaction $transaction, private AccountCredentials $credentials)
    {
    }

    /**
     * @param array{username:string,email:string,password:string} $data
     * @param callable(int): void $receipt
     */
    public function create(#[\SensitiveParameter] array $data, string $installationId, callable $receipt): User
    {
        if (!User::validUsername($data['username'])) {
            throw new \InvalidArgumentException('Invalid administrator username.');
        }

        return $this->transaction->run(function (int $systemRole) use ($data, $installationId, $receipt): User {
            if (db()->table('users')->exists()) {
                throw new HttpException(409, 'Initial setup requires an empty user table. Use administrator recovery for an existing database.');
            }

            $user = User::create([
                'username' => $data['username'],
                'email' => $data['email'],
                'password' => $this->credentials->hash($data['password']),
                'is_active' => true,
            ]);
            if (!db()->table('role_user')->insert(['user_id' => $user->id, 'role_id' => $systemRole])) {
                throw new \RuntimeException('Unable to assign the system role.');
            }
            $this->transaction->audit('setup', 'user.bootstrap', "user:{$user->id}", ['role_id' => $systemRole, 'installation_id' => $installationId]);
            $receipt((int) $user->id);

            return $user;
        }, false);
    }
}
