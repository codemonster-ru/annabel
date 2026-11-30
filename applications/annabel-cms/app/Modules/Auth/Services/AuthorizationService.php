<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationPolicyInterface;
use Codemonster\Cms\Modules\Auth\Contracts\PolicyRegistrarInterface;
use Codemonster\Cms\Modules\Auth\Models\User;

final class AuthorizationService implements AuthorizationInterface, PolicyRegistrarInterface
{
    /** @var array<class-string, class-string<AuthorizationPolicyInterface>> */
    private array $policies = [];

    public function __construct(private PermissionRegistry $permissions, private AccessState $access)
    {
    }

    /** @param class-string $subject @param class-string<AuthorizationPolicyInterface> $policy */
    public function registerPolicy(string $subject, string $policy): void
    {
        if (isset($this->policies[$subject]) || !is_a($policy, AuthorizationPolicyInterface::class, true)) {
            throw new \LogicException("Invalid or duplicate policy for {$subject}.");
        }
        $this->policies[$subject] = $policy;
    }

    public function allows(AuthenticatedUser|User $user, string $ability, ?object $subject = null): bool
    {
        $identity = $user instanceof User ? $this->access->identity($user) : $user;
        if ($identity === null || $identity->temporaryPassword || !$this->permissions->has($ability)) {
            return false;
        }

        if (in_array($ability, ['modules.manage', 'themes.preview', 'themes.activate'], true) && !$identity->superadministrator) {
            return false;
        }

        if ($subject === null) {
            return $identity->superadministrator || $identity->hasPermission($ability);
        }

        $policyClass = $this->policies[$subject::class] ?? null;

        return $policyClass !== null && app($policyClass)->allows($identity, $ability, $subject);
    }

    public function denies(AuthenticatedUser|User $user, string $ability, ?object $subject = null): bool
    {
        return !$this->allows($user, $ability, $subject);
    }
}
