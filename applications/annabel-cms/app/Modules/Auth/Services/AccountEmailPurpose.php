<?php

namespace Codemonster\Cms\Modules\Auth\Services;

enum AccountEmailPurpose: string
{
    case Invitation = 'invitation';
    case Verification = 'verification';

    public function lifetime(): int
    {
        return match ($this) {
            self::Invitation => 86400,
            self::Verification => 3600,
        };
    }
}
