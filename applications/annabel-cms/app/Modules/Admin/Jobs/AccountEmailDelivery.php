<?php

namespace Codemonster\Cms\Modules\Admin\Jobs;

use Codemonster\Cms\Modules\Admin\Services\AdminPasswordResetMailer;
use Codemonster\Cms\Modules\Auth\Services\AccountEmail;
use Codemonster\Cms\Modules\Auth\Services\AccountEmailPurpose;
use Codemonster\Queue\Contracts\JobInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class AccountEmailDelivery implements JobInterface
{
    public function __construct(
        public readonly int $userId,
        public readonly AccountEmailPurpose $purpose,
        public readonly string $requestId,
        public readonly int $requestedAt,
    ) {
    }

    public function handle(): void
    {
        $now = app(ClockInterface::class)->now()->getTimestamp();
        $mailer = app(AdminPasswordResetMailer::class);
        if ($now - $this->requestedAt >= AccountEmail::DELIVERY_WINDOW || $this->requestedAt > $now
            || !$mailer->accountEmailAvailable()
        ) {
            return;
        }

        try {
            $issued = app(AccountEmail::class)->issue($this->userId, $this->purpose, $this->requestId);
            if ($issued !== null) {
                $mailer->sendAccountEmail($issued['user'], $this->purpose, $issued['token']);
            }
        } catch (\Throwable) {
            app(LoggerInterface::class)->warning('CMS account email delivery failed.', ['purpose' => $this->purpose->value]);
        }
    }
}
