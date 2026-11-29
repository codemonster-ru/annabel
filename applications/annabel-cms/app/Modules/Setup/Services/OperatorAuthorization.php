<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\PrivateFile;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Http\Request;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Codemonster\Session\Session;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class OperatorAuthorization
{
    private const SESSION = 'cms_setup_operator';

    public function __construct(
        private InstallationState $state,
        private CsrfTokenManager $csrf,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function checkRequest(Request $request): void
    {
        $origin = env('CMS_SETUP_ORIGIN');
        $key = config('session.encryption.key');
        $sessionPath = config('session.path');
        if (!is_string($origin) || $origin !== 'https://' . strtolower($request->host()) || !$request->isSecure()
            || config('session.driver') !== 'file' || config('session.cookie.secure') !== true
            || config('session.cookie.httponly') !== true || !in_array(config('session.cookie.samesite'), ['Lax', 'Strict'], true)
            || config('session.encryption.allow_plaintext') !== false || !is_string($key) || $key === ''
            || !is_string($sessionPath)
        ) {
            throw new SetupFailure('setup_closed', 404);
        }
        PrivateFile::directory($sessionPath);
        if ($request->method() === 'POST') {
            $provided = $request->header('X-CSRF-TOKEN');
            if ($request->header('Origin') !== $origin || !is_string($provided) || !$this->csrf->validate($provided)) {
                throw new SetupFailure('request_denied', 403);
            }
        }
    }

    /** @return array<string, mixed> */
    public function permission(): array
    {
        $state = $this->state->data();
        $permission = PrivateFile::read(dirname($this->state->path()) . '/authorization.json');
        if (($state['phase'] ?? null) === 'installed' || $permission === null) {
            throw new SetupFailure('setup_closed', 404);
        }
        $issued = $permission['issued_at'] ?? null;
        $expiration = $permission['expires_at'] ?? null;
        $now = $this->clock->now()->getTimestamp();
        if (($permission['version'] ?? null) !== 1 || !is_int($issued) || !is_int($expiration)
            || $issued > $now + 30 || $expiration <= $issued
            || $expiration - $issued > self::seconds('TOKEN_LIFETIME', 3600, 86400)
            || !is_int($permission['generation'] ?? null) || $permission['generation'] < 1
            || !is_string($permission['token_hash'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $permission['token_hash']) !== 1
            || !is_array($permission['target'] ?? null)
        ) {
            throw new SetupFailure('setup_closed', 404);
        }
        $permission['target'] = DatabaseTarget::from($permission['target']);
        if ($state === null) {
            $configured = config('database.connections.mysql');
            if (($permission['purpose'] ?? null) !== 'fresh' || config('database.installation_id') !== null
                || (is_array($configured) && ($configured['database'] ?? '') !== '' && DatabaseTarget::from($configured) !== $permission['target'])
            ) {
                throw new SetupFailure('setup_closed', 404);
            }
        } elseif ($state['target'] !== $permission['target']
            || !(($permission['purpose'] ?? null) === 'resume' && ($permission['installation_id'] ?? null) === $state['id'])
                && !(($permission['purpose'] ?? null) === 'fresh' && $state['generation'] === $permission['generation'])
        ) {
            throw new SetupFailure('setup_closed', 404);
        }

        return $permission;
    }

    public function redeem(#[\SensitiveParameter] mixed $token, string $source): string
    {
        $grant = $this->state->locked(function () use ($token, $source): array {
            $permission = $this->permission();
            $now = $this->clock->now()->getTimestamp();
            $this->limit($source, $now);
            $usedPath = dirname($this->state->path()) . '/authorization-used.json';
            $used = PrivateFile::read($usedPath);
            if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
                || $now >= $permission['expires_at'] || $permission['generation'] <= ($used['generation'] ?? 0)
                || (($permission['purpose'] ?? null) === 'fresh' && $this->state->data() !== null)
                || !hash_equals($permission['token_hash'], hash('sha256', $token))
            ) {
                $this->logger->notice('CMS setup authorization denied.');
                throw new SetupFailure('authorization_denied', 403);
            }
            $id = bin2hex(random_bytes(32));
            PrivateFile::write($usedPath, ['generation' => $permission['generation'], 'grant' => hash('sha256', $id)]);
            $this->logger->notice('CMS setup authorization redeemed.', ['generation' => $permission['generation']]);

            return ['id' => $id, 'generation' => $permission['generation'], 'permission' => $this->fingerprint($permission), 'start' => $now, 'last' => $now];
        });

        Session::regenerate();
        session()->put(self::SESSION, $grant);

        return $this->csrf->regenerateToken();
    }

    /** @return array<string, mixed> */
    public function requireOperator(): array
    {
        $permission = $this->permission();
        $grant = session()->get(self::SESSION);
        $used = PrivateFile::read(dirname($this->state->path()) . '/authorization-used.json');
        $now = $this->clock->now()->getTimestamp();
        if (!is_array($grant) || $grant['generation'] !== $permission['generation'] || $grant['permission'] !== $this->fingerprint($permission)
            || $grant['generation'] !== ($used['generation'] ?? null) || !is_string($used['grant'] ?? null)
            || !hash_equals($used['grant'], hash('sha256', $grant['id']))
            || $now - $grant['last'] >= self::seconds('IDLE_TIMEOUT', 900, 3600)
            || $now - $grant['start'] >= self::seconds('SESSION_LIFETIME', 3600, 86400)
        ) {
            session()->forget(self::SESSION);
            throw new SetupFailure('authorization_required', 401);
        }
        $grant['last'] = $now;
        session()->put(self::SESSION, $grant);

        return $permission;
    }

    public function revokeSession(): void
    {
        session()->forget(self::SESSION);
        Session::regenerate();
        $this->csrf->regenerateToken();
    }

    /** @param array<string, mixed> $permission */
    private function fingerprint(array $permission): string
    {
        return hash('sha256', json_encode($permission, JSON_THROW_ON_ERROR));
    }

    public static function seconds(string $setting, int $default, int $maximum): int
    {
        $value = filter_var(env('CMS_SETUP_' . $setting, $default), FILTER_VALIDATE_INT);

        return $value !== false && $value >= 60 && $value <= $maximum ? $value : $default;
    }

    private function limit(string $source, int $now): void
    {
        $path = dirname($this->state->path()) . '/authorization-attempts.json';
        $data = PrivateFile::read($path);
        if (($data['minute'] ?? null) !== intdiv($now, 60)) {
            $data = ['minute' => intdiv($now, 60), 'total' => 0, 'sources' => []];
        }
        $key = hash('sha256', $source);
        $attempts = $data['sources'][$key] ?? 0;
        if ($attempts >= 5 || $data['total'] >= 40) {
            throw new SetupFailure('authorization_rate_limited', 429);
        }
        $data['sources'][$key] = $attempts + 1;
        ++$data['total'];
        PrivateFile::write($path, $data);
    }
}
