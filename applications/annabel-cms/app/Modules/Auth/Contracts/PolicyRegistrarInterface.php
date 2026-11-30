<?php

namespace Codemonster\Cms\Modules\Auth\Contracts;

interface PolicyRegistrarInterface
{
    /** @param class-string $subject @param class-string<AuthorizationPolicyInterface> $policy */
    public function registerPolicy(string $subject, string $policy): void;
}
