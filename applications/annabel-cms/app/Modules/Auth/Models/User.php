<?php

namespace Codemonster\Cms\Modules\Auth\Models;

use Codemonster\Cms\Modules\Auth\Services\AccessState;
use Codemonster\Database\ORM\Model;
use Codemonster\Database\Relations\BelongsToMany;

/**
 * @property int|string $id
 * @property string $username
 * @property string $email
 * @property bool $is_active
 * @property \DateTimeImmutable|null $active_from
 * @property \DateTimeImmutable|null $active_until
 * @property string $password
 * @property int $auth_version
 * @property int $access_revision
 * @property bool $temporary_password
 * @property string|null $remember_token
 * @property int|null $remember_expires_at
 * @property int|null $remember_auth_until
 * @property \DateTimeImmutable|null $email_verified_at
 * @property string|null $admin_locale
 * @property \DateTimeImmutable|null $created_at
 * @property \DateTimeImmutable|null $updated_at
 */
class User extends Model
{
    protected string $table = 'users';

    /** @var list<string> */
    protected array $fillable = [
        'id',
        'username',
        'email',
        'is_active',
        'active_from',
        'active_until',
        'password',
        'remember_token',
    ];

    /** @var list<string> */
    protected array $hidden = [
        'password',
        'remember_token',
        'auth_version',
        'remember_expires_at',
        'remember_auth_until',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'email_verified_at' => 'datetime',
        'auth_version' => 'integer',
        'access_revision' => 'integer',
        'temporary_password' => 'boolean',
        'remember_expires_at' => 'integer',
        'remember_auth_until' => 'integer',
        'is_active' => 'boolean',
        'active_from' => 'datetime',
        'active_until' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public static function findByEmail(string $email): ?self
    {
        $user = static::query()
            ->where('email', $email)
            ->first();

        return $user instanceof self ? $user : null;
    }

    public static function findByUsername(string $username): ?self
    {
        $user = static::query()
            ->where('username', $username)
            ->first();

        return $user instanceof self ? $user : null;
    }

    public static function findByLogin(string $login): ?self
    {
        return str_contains($login, '@')
            ? static::findByEmail($login)
            : static::findByUsername($login);
    }

    public static function validUsername(string $username): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{2,59}$/', $username) === 1;
    }

    protected function setIsActiveAttribute(bool|int $value): int
    {
        return (int) $value;
    }

    protected function setTemporaryPasswordAttribute(bool|int $value): int
    {
        return (int) $value;
    }

    public function isActiveAt(?\DateTimeInterface $at = null): bool
    {
        if (!$this->is_active) {
            return false;
        }

        $timestamp = ($at ?? new \DateTimeImmutable())->getTimestamp();

        return ($this->active_from === null || $this->active_from->getTimestamp() <= $timestamp)
            && ($this->active_until === null || $this->active_until->getTimestamp() >= $timestamp);
    }

    /**
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id');
    }

    /** @return list<string> */
    public function roleCodes(): array
    {
        $identity = app(AccessState::class)->identity($this);

        return $identity === null || $identity->temporaryPassword ? [] : array_values($identity->roles);
    }

    public function hasRole(string $code): bool
    {
        return in_array($code, $this->roleCodes(), true);
    }

    /** @return list<string> */
    public function permissionCodes(): array
    {
        $identity = app(AccessState::class)->identity($this);

        return $identity === null || $identity->temporaryPassword ? [] : array_values($identity->permissions);
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissionCodes(), true);
    }
}
