<?php

namespace Codemonster\Cms\Modules\Admin\Jobs;

use Codemonster\Queue\Contracts\JobInterface;
use Codemonster\Queue\JobSerializer;
use Codemonster\Queue\QueueException;

final class PasswordResetJobSerializer extends JobSerializer
{
    public function serialize(JobInterface $job): string
    {
        if (!$job instanceof PasswordResetDelivery) {
            throw new QueueException('Unsupported CMS password reset job.');
        }

        return json_encode(['email' => $job->email, 'requested_at' => $job->requestedAt], JSON_THROW_ON_ERROR);
    }

    public function deserialize(string $payload): JobInterface
    {
        $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['email'] ?? null) || strlen($data['email']) > 254
            || !filter_var($data['email'], FILTER_VALIDATE_EMAIL) || !is_int($data['requested_at'] ?? null)
        ) {
            throw new QueueException('Invalid CMS password reset job.');
        }

        return new PasswordResetDelivery($data['email'], $data['requested_at']);
    }
}
