<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\DateTime\DateTime;
use Psr\Clock\ClockInterface;

final class AccountEmail
{
    public const DELIVERY_WINDOW = 300;

    public function __construct(
        private AccessTransaction $transaction,
        private AccessState $access,
        private AccessPolicy $policy,
        private AccessConfirmation $confirmation,
        private AccountCredentials $credentials,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Schedule the exact account state while holding the Auth transaction.
     *
     * @param callable(int, AccountEmailPurpose, string, int): void $enqueue
     */
    public function schedule(User $user, AccountEmailPurpose $purpose, int|string $actor, callable $enqueue): void
    {
        if (!$this->eligible($user, $purpose)) {
            throw new HttpException(409, 'This account is not eligible for the requested email.', [
                'X-Annabel-Error-Code' => 'account_email_ineligible',
            ]);
        }

        $requestId = bin2hex(random_bytes(16));
        $time = $this->clock->now()->getTimestamp();
        $this->delete($user->id, $purpose);
        if (!db()->table('cms_account_email_tokens')->insert([
            'user_id' => $user->id,
            'purpose' => $purpose->value,
            'email' => $user->email,
            'auth_version' => $user->auth_version,
            'request_id' => $requestId,
            'token_hash' => null,
            'expires_at' => $time + self::DELIVERY_WINDOW,
        ])) {
            throw new \RuntimeException('Unable to schedule the account email.');
        }
        $enqueue((int) $user->id, $purpose, $requestId, $time);
        $this->transaction->audit($actor, 'user.' . $purpose->value . '_requested', "user:{$user->id}", []);
    }

    /** @param callable(int, AccountEmailPurpose, string, int): void $enqueue */
    public function requestVerification(AuthenticatedUser $session, callable $enqueue): void
    {
        $this->transaction->run(function () use ($session, $enqueue): void {
            $user = User::find($session->id);
            $identity = $user instanceof User ? $this->access->identity($user) : null;
            if (!$user instanceof User || $identity === null || $identity->authVersion !== $session->authVersion) {
                throw new HttpException(401);
            }
            $this->policy->requireAbility($identity, AccessState::PANEL);
            $this->confirmation->requireRecent($identity);
            $this->schedule($user, AccountEmailPurpose::Verification, $identity->id, $enqueue);
        });
    }

    /** @return array{user:User,token:string}|null */
    public function issue(int $id, AccountEmailPurpose $purpose, string $requestId): ?array
    {
        return $this->transaction->run(function () use ($id, $purpose, $requestId): ?array {
            $record = db()->table('cms_account_email_tokens')->where('user_id', $id)
                ->where('purpose', $purpose->value)->where('request_id', $requestId)->first();
            $now = $this->clock->now()->getTimestamp();
            if ($record === null || $record['token_hash'] !== null || (int) $record['expires_at'] <= $now) {
                return null;
            }
            $user = User::find($id);
            if (!$user instanceof User || !$this->matches($user, $purpose, $record)) {
                $this->delete($id, $purpose);

                return null;
            }

            $token = bin2hex(random_bytes(32));
            if (db()->table('cms_account_email_tokens')->where('id', $record['id'])->update([
                'token_hash' => hash('sha256', $token),
                'expires_at' => $now + $purpose->lifetime(),
            ]) !== 1) {
                throw new \RuntimeException('Unable to issue the account email.');
            }

            return ['user' => $user, 'token' => $token];
        });
    }

    public function consume(
        AccountEmailPurpose $purpose,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password = '',
    ): void {
        $this->transaction->run(function () use ($purpose, $token, $password): void {
            $record = $this->record($purpose, $token);
            $user = $record === null ? null : User::find((int) $record['user_id']);
            if ($record === null || !$user instanceof User || !$this->matches($user, $purpose, $record)) {
                throw new HttpException(422, 'This account link is invalid or expired.', [
                    'X-Annabel-Error-Code' => 'account_email_invalid',
                ]);
            }

            $user->setAttribute('email_verified_at', DateTime::now($this->clock, 'UTC')->format(DateTime::DATABASE_FORMAT));
            if ($purpose === AccountEmailPurpose::Invitation) {
                $this->credentials->replace($user, $password);
            } else {
                if (!$user->save()) {
                    throw new \RuntimeException('Unable to confirm the email address.');
                }
                $this->delete($user->id, $purpose);
            }

            $this->transaction->audit('self-service', 'user.' . $purpose->value . '_accepted', "user:{$user->id}", []);
        });
    }

    public function validLink(AccountEmailPurpose $purpose, #[\SensitiveParameter] string $token): bool
    {
        return $this->record($purpose, $token) !== null;
    }

    private function eligible(User $user, AccountEmailPurpose $purpose): bool
    {
        $identity = $this->access->identity($user);
        if ($identity === null || $this->policy->isPrivileged($user->id)
            || strlen($user->email) > 254 || !filter_var($user->email, FILTER_VALIDATE_EMAIL)
        ) {
            return false;
        }

        return match ($purpose) {
            AccountEmailPurpose::Invitation => $user->temporary_password && $this->policy->potentialCodes($user->id) === [],
            AccountEmailPurpose::Verification => !$user->temporary_password
                && $user->email_verified_at === null && $identity->hasPermission(AccessState::PANEL),
        };
    }

    /** @param array<string, mixed> $record */
    private function matches(User $user, AccountEmailPurpose $purpose, array $record): bool
    {
        return $user->auth_version === (int) $record['auth_version']
            && $user->email === $record['email'] && $this->eligible($user, $purpose);
    }

    /** @return array<string, mixed>|null */
    private function record(AccountEmailPurpose $purpose, #[\SensitiveParameter] string $token): ?array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
            return null;
        }

        return db()->table('cms_account_email_tokens')->where('purpose', $purpose->value)
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', $this->clock->now()->getTimestamp())->first();
    }

    private function delete(int|string $id, AccountEmailPurpose $purpose): void
    {
        db()->table('cms_account_email_tokens')->where('user_id', $id)->where('purpose', $purpose->value)->delete();
    }
}
