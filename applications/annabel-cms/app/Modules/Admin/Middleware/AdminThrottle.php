<?php

namespace Codemonster\Cms\Modules\Admin\Middleware;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Http\Request;
use Codemonster\Security\RateLimiting\RateLimiter;
use Codemonster\Security\RateLimiting\Storage\DatabaseThrottleStorage;
use Psr\Clock\ClockInterface;

class AdminThrottle
{
    /** @var array<string, array{int, int, int}> */
    private const LIMITS = [
        'login' => [30, 5, 300],
        'reset-request' => [20, 3, 3600],
        'reset-consume' => [30, 0, 300],
        'reset-view' => [60, 0, 300],
        'confirm' => [20, 5, 300],
        'change' => [20, 5, 300],
        'account-email-request' => [30, 5, 300],
        'account-email-view' => [60, 0, 300],
        'account-email-consume' => [30, 0, 300],
    ];

    public function __construct(private ClockInterface $clock, private UserSessionInterface $users)
    {
    }

    public function handle(Request $request, callable $next, string $operation): mixed
    {
        [$ipLimit, $accountLimit, $seconds] = self::LIMITS[$operation];
        try {
            $connection = db();
            $limiter = new RateLimiter(new DatabaseThrottleStorage($connection, 'cms_auth_throttle'), clock: $this->clock);
            // Retain the InnoDB row locks through the storage's read of the incremented counters.
            $retry = $connection->transaction(function () use ($limiter, $request, $operation, $ipLimit, $accountLimit, $seconds): int {
                $source = hash('sha256', $operation . ':ip:' . $request->ip());
                $result = $limiter->attempt($source, $ipLimit, $seconds);
                if ($result['limited']) {
                    return max(1, $result['retry_after']);
                }
                $account = $this->account($request, $operation);
                if ($accountLimit === 0 || $account === null) {
                    return 0;
                }
                $key = hash('sha256', $operation . ':account:' . $account);
                $result = $limiter->attempt($key, $accountLimit, $seconds);

                return $result['limited'] ? max(1, $result['retry_after']) : 0;
            });
        } catch (\Throwable) {
            throw new PublicHttpException(503, 'Authentication rate limiting is unavailable.');
        }
        if ($retry > 0) {
            throw new HttpException(429, 'Too many attempts.', ['Retry-After' => (string) $retry]);
        }

        return $next($request);
    }

    private function account(Request $request, string $operation): ?string
    {
        $value = match ($operation) {
            'login' => $request->input('login'),
            'reset-request' => $request->input('email'),
            'confirm', 'change', 'account-email-request' => (string) ($this->users->current()->id ?? ''),
            default => null,
        };
        if (!is_string($value) || strlen($value) > 320 || trim($value) === '') {
            return null;
        }

        return mb_convert_case(trim($value), MB_CASE_FOLD, 'UTF-8');
    }
}
