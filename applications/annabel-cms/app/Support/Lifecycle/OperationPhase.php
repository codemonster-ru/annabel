<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

enum OperationPhase: string
{
    case Prepared = 'prepared';
    case Applying = 'applying';
    case Verified = 'verified';
    case Completed = 'completed';
    case Aborted = 'aborted';
    case RecoveryRequired = 'recovery_required';

    public function permits(self $next): bool
    {
        return match ($this) {
            self::Prepared => in_array($next, [self::Applying, self::Aborted, self::RecoveryRequired], true),
            self::Applying => in_array($next, [self::Applying, self::Verified, self::RecoveryRequired], true),
            self::Verified => in_array($next, [self::Verified, self::Completed, self::RecoveryRequired], true),
            self::RecoveryRequired => in_array($next, [self::RecoveryRequired, self::Applying, self::Verified, self::Aborted], true),
            self::Completed, self::Aborted => false,
        };
    }

    public function terminal(): bool
    {
        return $this === self::Completed || $this === self::Aborted;
    }
}
