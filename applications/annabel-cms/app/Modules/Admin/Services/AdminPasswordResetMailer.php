<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Modules\Auth\Services\AccountEmailPurpose;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Mail\Contracts\MailerInterface;
use Codemonster\Mail\Message;

class AdminPasswordResetMailer
{
    public function available(): bool
    {
        $authority = Ingress::authority(config('cms.password_reset_origin'));

        return config('cms.password_reset_enabled') === true
            && $authority !== null && $authority === Ingress::authority(config('cms.origin'))
            && $this->qualifiedTransport();
    }

    public function accountEmailAvailable(): bool
    {
        return config('cms.account_email_enabled') === true
            && Ingress::authority(config('cms.origin')) !== null
            && $this->qualifiedTransport();
    }

    private function qualifiedTransport(): bool
    {
        $address = config('mail.from.address');
        $dsn = config('mail.mailers.smtp.dsn');
        if (config('mail.default') !== 'smtp' || config('mail.mailers.smtp.transport') !== 'smtp'
            || !is_string($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)
            || !is_string($dsn) || !is_array($parts = parse_url($dsn)) || empty($parts['host'])
        ) {
            return false;
        }
        parse_str($parts['query'] ?? '', $options);

        return array_diff_key($options, ['require_tls' => true, 'verify_peer' => true]) === []
            && ($options['verify_peer'] ?? '1') === '1'
            && (($parts['scheme'] ?? null) === 'smtps'
                || (($parts['scheme'] ?? null) === 'smtp' && ($options['require_tls'] ?? null) === '1'));
    }

    public function send(User $user, #[\SensitiveParameter] string $token): void
    {
        $this->deliver($user, 'reset', (string) config('cms.password_reset_origin'), 'reset-password', $token);
    }

    public function sendAccountEmail(User $user, AccountEmailPurpose $purpose, #[\SensitiveParameter] string $token): void
    {
        $path = $purpose === AccountEmailPurpose::Invitation ? 'invitation' : 'verify-email';
        $this->deliver($user, $purpose->value, (string) config('cms.origin'), $path, $token);
    }

    private function deliver(
        User $user,
        string $purpose,
        string $origin,
        string $path,
        #[\SensitiveParameter] string $token,
    ): void {
        $fromAddress = (string) config('mail.from.address', 'hello@example.com');
        $fromName = (string) config('mail.from.name', 'Annabel');
        $url = sprintf('%s/admin/%s?token=%s', $origin, $path, rawurlencode($token));
        $locale = InterfaceLocale::admin($user->admin_locale);
        $catalog = require dirname(__DIR__, 4) . '/resources/lang/' . $locale . '/mail.php';
        [$subject, $body] = $catalog[$purpose];

        app(MailerInterface::class)->send(
            Message::make()
                ->from($fromAddress, $fromName)
                ->to((string) $user->email)
                ->subject($subject)
                ->text(sprintf($body, $url)),
        );
    }
}
