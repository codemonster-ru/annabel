<?php

namespace Codemonster\Cms\Support;

use Codemonster\Cms\Support\Installation\SetupFailure;

final class SessionRequestLock
{
    public const COOKIE_NAME = 'SESSION_ID';

    /**
     * @param array<string, mixed> $cookies
     * @return resource|null
     */
    public static function acquire(string $directory, array $cookies)
    {
        $id = $cookies[self::COOKIE_NAME] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
            return null;
        }
        // A bounded set of lock files holds the session boundary across the whole request.
        $path = $directory . '/request-' . substr(hash('sha256', $id), 0, 3) . '.lock';
        $lock = is_link($path) ? false : @fopen($path, 'c');
        if ($lock === false) {
            throw new SetupFailure('session_lock_unavailable', 503);
        }
        $stat = fstat($lock);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            fclose($lock);
            throw new SetupFailure('session_lock_unavailable', 503);
        }
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                return $lock;
            }
            usleep(20_000);
        } while (hrtime(true) < $deadline);
        fclose($lock);

        throw new SetupFailure('session_lock_busy', 503);
    }
}
