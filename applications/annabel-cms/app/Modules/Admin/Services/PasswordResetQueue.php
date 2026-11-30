<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Cms\Modules\Admin\Jobs\AccountEmailDelivery;
use Codemonster\Cms\Modules\Admin\Jobs\PasswordResetDelivery;
use Codemonster\Cms\Modules\Admin\Jobs\PasswordResetJobSerializer;
use Codemonster\Cms\Modules\Auth\Services\AccountEmailPurpose;
use Codemonster\Queue\DatabaseQueue;
use Codemonster\Queue\Worker;
use Psr\Clock\ClockInterface;

final class PasswordResetQueue
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function submit(string $email): void
    {
        $this->queue()->push(new PasswordResetDelivery($email, $this->clock->now()->getTimestamp()));
    }

    public function submitAccountEmail(int $userId, AccountEmailPurpose $purpose, string $requestId, int $requestedAt): void
    {
        $this->queue()->push(new AccountEmailDelivery($userId, $purpose, $requestId, $requestedAt));
    }

    public function worker(): Worker
    {
        return new Worker($this->queue());
    }

    private function queue(): DatabaseQueue
    {
        return new DatabaseQueue(
            db(),
            connectionName: 'cms-password-reset',
            table: 'cms_password_reset_jobs',
            failedTable: 'cms_password_reset_failed',
            retryAfter: 300,
            maxAttempts: 1,
            serializer: new PasswordResetJobSerializer(),
            clock: $this->clock,
        );
    }
}
