<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Modules\Auth\Services\AccessPolicy;
use Codemonster\Cms\Modules\Auth\Services\AccessState;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\SessionRequestLock;
use Codemonster\Cms\Support\WebSessionPolicy;
use Codemonster\Session\Handlers\FileSessionHandler;
use Psr\Clock\ClockInterface;

final readonly class ThemePreview
{
    public const COOKIE = '__Host-annabel-theme-preview';
    private const TABLE = 'theme_preview_sessions';
    private const HANDOFF_SECONDS = 60;
    private const SESSION_SECONDS = 600;

    public function __construct(
        private ThemeAuthority $authority,
        private AccessTransaction $transaction,
        private AccessPolicy $policy,
        private AccessState $access,
        private ClockInterface $clock,
        private ThemeDeployment $deployment,
        private ThemeState $state,
    ) {
    }

    public static function origin(): ?string
    {
        $origin = env('CMS_PREVIEW_ORIGIN');
        $cms = env('CMS_ORIGIN');
        $authority = Ingress::authority($origin);
        if ($authority === null || Ingress::authority($cms) === null) {
            return null;
        }
        $previewHost = strtolower(rtrim((string) parse_url($origin, PHP_URL_HOST), '.'));
        $cmsHost = strtolower(rtrim((string) parse_url($cms, PHP_URL_HOST), '.'));

        return $previewHost !== '' && $previewHost !== $cmsHost ? 'https://' . $authority : null;
    }

    /**
     * @param array<string,mixed> $target
     * @param array<string,mixed> $overrides
     */
    public function issue(array $target, int $baseRevision, array $overrides, #[\SensitiveParameter] mixed $source): string
    {
        if (self::origin() === null) {
            throw new HttpException(422, 'Interactive preview is unavailable in this profile.');
        }
        if (!is_string($source) || preg_match('/\A[a-f0-9]{32}\z/D', $source) !== 1) {
            throw new HttpException(403, 'preview_source_cookie');
        }
        $this->authority->actor('themes.preview', confirm: true);
        $deployment = $this->deployment->snapshot();
        $theme = $this->deployment->target($deployment, $target['id'], $target['version'], $target['digest']);
        $generation = $deployment['catalogue']->generation;
        if ($target['generation'] !== $generation) {
            throw new HttpException(409);
        }
        $base = $this->state->snapshot($theme);
        if ((int) ($base['revision'] ?? 0) !== $baseRevision) {
            throw new HttpException(409);
        }
        $settings = ThemeSettings::values($theme['schema'], array_replace($this->state->values($theme, $base), $overrides));
        $token = bin2hex(random_bytes(32));
        $issuedAt = $this->clock->now()->getTimestamp();
        $binding = self::seal($source);
        $this->transaction->run(function () use ($theme, $generation, $baseRevision, $settings, $token, $binding, $issuedAt): void {
            $actor = $this->authority->actor('themes.preview', confirm: true);
            $this->state->lock();
            $this->deployment->recheckGeneration($generation);
            if ((int) ($this->state->snapshot($theme)['revision'] ?? 0) !== $baseRevision) {
                throw new HttpException(409);
            }
            db()->table(self::TABLE)->where('expires_at', '<=', $issuedAt)->delete();
            if (db()->table(self::TABLE)->where('actor_id', $actor->id)->where('issued_at', '>', $issuedAt - 60)->count() >= 8) {
                throw new HttpException(429);
            }
            if (!db()->table(self::TABLE)->insert([
                'handoff_hash' => hash('sha256', $token), 'session_hash' => null,
                'actor_id' => $actor->id, 'auth_version' => $actor->authVersion, 'source_binding' => $binding,
                'theme_id' => $theme['id'], 'artifact_version' => $theme['version'], 'artifact_digest' => $theme['digest'],
                'asset_generation' => $generation, 'settings_revision' => $baseRevision,
                'schema_digest' => $theme['schemaDigest'], 'settings' => AssetRules::encode($settings),
                'issued_at' => $issuedAt, 'redeem_until' => $issuedAt + self::HANDOFF_SECONDS,
                'expires_at' => $issuedAt + self::SESSION_SECONDS,
            ])) {
                throw new ThemeFailure('theme_preview_write_failed');
            }
        });

        return $token;
    }

    /** @return array{token:string,maxAge:int} */
    public function redeem(#[\SensitiveParameter] mixed $token): array
    {
        $hash = self::tokenHash($token);
        $now = $this->clock->now()->getTimestamp();
        $row = db()->table(self::TABLE)->where('handoff_hash', $hash)->first();
        if ($row === null || $row['session_hash'] !== null || (int) $row['redeem_until'] <= $now) {
            throw new HttpException(403, 'preview_handoff_expired_or_redeemed');
        }
        $this->context($row);
        $session = bin2hex(random_bytes(32));
        $updated = db()->table(self::TABLE)->where('handoff_hash', $hash)->whereNull('session_hash')
            ->where('redeem_until', '>', $now)->update(['session_hash' => hash('sha256', $session)]);
        if ($updated !== 1) {
            throw new HttpException(403, 'preview_handoff_race');
        }

        return ['token' => $session, 'maxAge' => (int) $row['expires_at'] - $now];
    }

    /** @return array<string,mixed> */
    public function session(#[\SensitiveParameter] mixed $cookie): array
    {
        $hash = self::tokenHash($cookie);
        $row = db()->table(self::TABLE)->where('session_hash', $hash)->first();
        if ($row === null) {
            throw new HttpException(403, 'preview_session_missing');
        }

        return $this->context($row);
    }

    public function exit(#[\SensitiveParameter] mixed $cookie): void
    {
        db()->table(self::TABLE)->where('session_hash', self::tokenHash($cookie))->delete();
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function context(array $row): array
    {
        $now = $this->clock->now()->getTimestamp();
        if ((int) $row['expires_at'] <= $now || $row['asset_generation'] !== env('CMS_ASSET_GENERATION')) {
            throw new HttpException(403, 'preview_deployment_or_expiry');
        }
        $this->requireLiveSource($row, $now);
        $deployment = $this->deployment->snapshot();
        $theme = $this->deployment->target($deployment, $row['theme_id'], $row['artifact_version'], $row['artifact_digest']);
        if ($deployment['catalogue']->generation !== $row['asset_generation']
            || (int) ($this->state->snapshot($theme)['revision'] ?? 0) !== (int) $row['settings_revision']) {
            throw new HttpException(403, 'preview_settings_revision');
        }

        return ['deployment' => $deployment, 'selection' => $row, 'settings' => $this->state->values($theme, $row)];
    }

    /** @param array<string,mixed> $row */
    private function requireLiveSource(array $row, int $now): void
    {
        $binding = self::unseal($row['source_binding']);
        $configuration = config('session');
        WebSessionPolicy::requireSafe($configuration, base_path(), false);
        $path = $configuration['path'];
        $lock = SessionRequestLock::acquire($path, [SessionRequestLock::COOKIE_NAME => $binding]);
        try {
            $stat = @lstat($path . '/sess_' . $binding);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
                throw new HttpException(403, 'preview_source_session_missing');
            }
            $encryption = $configuration['encryption'];
            $encryption['previous_keys'] = array_values(array_filter($encryption['previous_keys']));
            $source = new PreviewSourceSession(new FileSessionHandler($path, $this->clock), $binding, encryptionOptions: $encryption, clock: $this->clock);
            $source->start();
            $session = $source->get('user');
            $confirmation = $source->get('access_confirmation');
            $window = max(1, min(900, (int) config('cms.access_confirmation_seconds', 900)));
            $idle = max(60, min(1800, (int) config('cms.session_idle_seconds', 1800)));
            if (!is_array($session) || (string) ($session['id'] ?? '') !== (string) $row['actor_id']
                || ($session['auth_version'] ?? null) !== (int) $row['auth_version']
                || !is_int($session['auth_until'] ?? null) || $session['auth_until'] <= $now
                || !is_int($session['last_activity'] ?? null) || $session['last_activity'] > $now || $session['last_activity'] + $idle <= $now
                || !is_array($confirmation) || ($confirmation['id'] ?? null) !== (string) $row['actor_id']
                || ($confirmation['version'] ?? null) !== (int) $row['auth_version']
                || !is_int($confirmation['time'] ?? null) || $confirmation['time'] > $now || $confirmation['time'] + $window <= $now) {
                throw new HttpException(403, 'preview_source_session_expired');
            }
            $user = User::find((string) $row['actor_id']);
            $actor = $user instanceof User ? $this->access->identity($user) : null;
            if ($actor === null || $actor->authVersion !== (int) $row['auth_version']) {
                throw new HttpException(403, 'preview_source_actor_changed');
            }
            $this->policy->requireAbility($actor, AccessState::PANEL);
            $this->policy->requireAbility($actor, 'themes.preview');
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private static function tokenHash(#[\SensitiveParameter] mixed $token): string
    {
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
            throw new HttpException(403, 'preview_token_format');
        }

        return hash('sha256', $token);
    }

    private static function key(): string
    {
        $key = config('session.encryption.key');
        if (!is_string($key) || $key === '') {
            throw new ThemeFailure('theme_preview_encryption_unavailable');
        }

        return hash_hmac('sha256', 'annabel/theme-preview/source-binding/v1', $key, true);
    }

    private static function seal(#[\SensitiveParameter] string $value): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, self::key()));
    }

    private static function unseal(#[\SensitiveParameter] string $value): string
    {
        $record = base64_decode($value, true);
        if (!is_string($record) || strlen($record) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES + 32) {
            throw new HttpException(403, 'preview_source_binding_format');
        }
        $plaintext = sodium_crypto_secretbox_open(
            substr($record, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($record, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key(),
        );
        if (!is_string($plaintext) || preg_match('/\A[a-f0-9]{32}\z/D', $plaintext) !== 1) {
            throw new HttpException(403, 'preview_source_binding_integrity');
        }

        return $plaintext;
    }
}
