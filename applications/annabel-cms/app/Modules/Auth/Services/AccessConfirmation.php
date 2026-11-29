<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Psr\Clock\ClockInterface;

final class AccessConfirmation
{
    private const KEY = 'access_confirmation';

    public function __construct(private ClockInterface $clock)
    {
    }

    public function record(AuthenticatedUser $actor): void
    {
        session()->put(self::KEY, [
            'id' => (string) $actor->id,
            'version' => $actor->authVersion,
            'time' => $this->clock->now()->getTimestamp(),
        ]);
    }

    public function forget(): void
    {
        session()->forget(self::KEY);
    }

    public function requireRecent(AuthenticatedUser $actor): void
    {
        $record = session()->get(self::KEY);
        $now = $this->clock->now()->getTimestamp();
        $seconds = max(1, min(900, (int) config('cms.access_confirmation_seconds', 900)));
        if (!is_array($record) || ($record['id'] ?? null) !== (string) $actor->id
            || ($record['version'] ?? null) !== $actor->authVersion || !is_int($record['time'] ?? null)
            || $record['time'] > $now || $now - $record['time'] >= $seconds
        ) {
            throw new HttpException(403, 'Confirm your password before making this change.', [
                'X-Annabel-Error-Code' => 'recent_confirmation_required',
            ]);
        }
    }
}
