<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessConfirmation;
use Codemonster\Cms\Modules\Auth\Services\AccessPolicy;
use Codemonster\Cms\Modules\Auth\Services\AccessState;

final readonly class ThemeAuthority
{
    public function __construct(private UserSessionInterface $session, private AccessPolicy $policy, private AccessConfirmation $confirmation)
    {
    }

    public function actor(string $permission, bool $confirm = false): AuthenticatedUser
    {
        $actor = $this->session->current(true);
        if ($actor === null) {
            throw new HttpException(401);
        }
        $this->policy->requireAbility($actor, AccessState::PANEL);
        $this->policy->requireAbility($actor, $permission);
        if ($confirm) {
            $this->confirmation->requireRecent($actor);
        }

        return $actor;
    }
}
