<?php

namespace Codemonster\Cms\Modules\Admin\Jobs;

use Codemonster\Cms\Modules\Admin\Services\AdminPasswordResetMailer;
use Codemonster\Cms\Modules\Auth\Services\AccountCredentials;
use Codemonster\Queue\Contracts\JobInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class PasswordResetDelivery implements JobInterface
{
    public const MAX_AGE = 300;

    public function __construct(public readonly string $email, public readonly int $requestedAt)
    {
    }

    public function handle(): void
    {
        $now = app(ClockInterface::class)->now()->getTimestamp();
        $mailer = app(AdminPasswordResetMailer::class);
        if ($now - $this->requestedAt >= self::MAX_AGE || $this->requestedAt > $now || !$mailer->available()) {
            return;
        }

        try {
            $reset = app(AccountCredentials::class)->issueReset($this->email, 3600);
            if ($reset !== null) {
                $mailer->send($reset['user'], $reset['token']);
            }
        } catch (\Throwable) {
            app(LoggerInterface::class)->warning('CMS password reset delivery failed.');
        }
    }
}
