<?php

namespace Codemonster\Cms\Modules\Admin\Jobs;

use Codemonster\Cms\Modules\Auth\Services\AccountEmailPurpose;
use Codemonster\Queue\Contracts\JobInterface;
use Codemonster\Queue\JobSerializer;
use Codemonster\Queue\QueueException;

final class PasswordResetJobSerializer extends JobSerializer
{
    public function serialize(JobInterface $job): string
    {
        if ($job instanceof AccountEmailDelivery) {
            return json_encode([
                'user_id' => $job->userId,
                'purpose' => $job->purpose->value,
                'request_id' => $job->requestId,
                'requested_at' => $job->requestedAt,
            ], JSON_THROW_ON_ERROR);
        }
        if (!$job instanceof PasswordResetDelivery) {
            throw new QueueException('Unsupported CMS password reset job.');
        }

        return json_encode(['email' => $job->email, 'requested_at' => $job->requestedAt], JSON_THROW_ON_ERROR);
    }

    public function deserialize(string $payload): JobInterface
    {
        $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (is_array($data) && array_key_exists('purpose', $data)) {
            $purpose = is_string($data['purpose']) ? AccountEmailPurpose::tryFrom($data['purpose']) : null;
            if ($purpose === null || !is_int($data['user_id'] ?? null) || $data['user_id'] < 1
                || !is_string($data['request_id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $data['request_id'])
                || !is_int($data['requested_at'] ?? null)
            ) {
                throw new QueueException('Invalid CMS account email job.');
            }

            return new AccountEmailDelivery($data['user_id'], $purpose, $data['request_id'], $data['requested_at']);
        }
        if (!is_array($data) || !is_string($data['email'] ?? null) || strlen($data['email']) > 254
            || !filter_var($data['email'], FILTER_VALIDATE_EMAIL) || !is_int($data['requested_at'] ?? null)
        ) {
            throw new QueueException('Invalid CMS password reset job.');
        }

        return new PasswordResetDelivery($data['email'], $data['requested_at']);
    }
}
