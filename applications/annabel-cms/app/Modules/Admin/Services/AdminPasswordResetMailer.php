<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Mail\Contracts\MailerInterface;
use Codemonster\Mail\Message;

class AdminPasswordResetMailer
{
    public function available(): bool
    {
        $authority = Ingress::authority(config('cms.password_reset_origin'));
        $address = config('mail.from.address');
        $dsn = config('mail.mailers.smtp.dsn');
        if (config('cms.password_reset_enabled') !== true || $authority === null
            || $authority !== Ingress::authority(config('cms.origin'))
            || config('mail.default') !== 'smtp' || config('mail.mailers.smtp.transport') !== 'smtp'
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
        $fromAddress = (string) config('mail.from.address', 'hello@example.com');
        $fromName = (string) config('mail.from.name', 'Annabel');
        $url = sprintf(
            '%s/admin/reset-password?token=%s',
            (string) config('cms.password_reset_origin'),
            rawurlencode($token),
        );

        app(MailerInterface::class)->send(
            Message::make()
                ->from($fromAddress, $fromName)
                ->to((string) $user->email)
                ->subject('Reset your Annabel CMS password')
                ->text(
                    "We received a request to reset your Annabel CMS admin password.\n\n"
                    . "Open this link to choose a new password:\n{$url}\n\n"
                    . 'This link will expire in 60 minutes.',
                ),
        );
    }
}
