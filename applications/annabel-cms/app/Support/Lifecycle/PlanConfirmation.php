<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Lifecycle;

use LogicException;
use Psr\Clock\ClockInterface;

final class PlanConfirmation
{
    public const LIFETIME_SECONDS = 300;

    private readonly string $key;

    public function __construct(private readonly ClockInterface $clock, #[\SensitiveParameter] string $key)
    {
        if ($key === '') {
            throw new LogicException('extension_confirmation_unavailable');
        }

        $this->key = hash_hmac('sha256', 'annabel/extension-lifecycle/confirmation/v1', $key, true);
    }

    /** @return array{operationId:string,token:string,expiresAt:int} */
    public function issue(OperationPlan $plan, string $actor): array
    {
        if ($plan->blockers !== []) {
            throw new LogicException('extension_plan_blocked');
        }

        $operationId = bin2hex(random_bytes(16));
        $expiresAt = $this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS;
        $payload = $operationId . '.' . $expiresAt . '.' . $plan->fingerprint();

        return [
            'operationId' => $operationId,
            'token' => $payload . '.' . $this->signature($payload, $actor, $plan->installation),
            'expiresAt' => $expiresAt,
        ];
    }

    /** Returns the operation ID only if the confirmed plan still matches. */
    public function verify(
        OperationPlan $plan,
        string $actor,
        #[\SensitiveParameter] string $token,
    ): ?string {
        $claims = $this->authenticate($plan->installation, $actor, $token);
        $now = $this->clock->now()->getTimestamp();
        if ($claims === null || $claims['expiresAt'] <= $now || $claims['expiresAt'] - $now > self::LIFETIME_SECONDS
            || $plan->blockers !== [] || !hash_equals($plan->fingerprint(), $claims['fingerprint'])
        ) {
            return null;
        }

        return $claims['operationId'];
    }

    /** @return array{operationId:string,expiresAt:int,fingerprint:string}|null */
    public function authenticate(string $installation, string $actor, #[\SensitiveParameter] string $token): ?array
    {
        if (preg_match('/\A([a-f0-9]{32})\.([0-9]{1,12})\.([a-f0-9]{64})\.([a-f0-9]{64})\z/D', $token, $parts) !== 1) {
            return null;
        }
        [, $operationId, $expires, $fingerprint, $signature] = $parts;
        if (!hash_equals($this->signature("$operationId.$expires.$fingerprint", $actor, $installation), $signature)) {
            return null;
        }

        return ['operationId' => $operationId, 'expiresAt' => (int) $expires, 'fingerprint' => $fingerprint];
    }

    private function signature(string $payload, string $actor, string $installation): string
    {
        return hash_hmac('sha256', json_encode([$payload, $actor, $installation], JSON_THROW_ON_ERROR), $this->key);
    }
}
