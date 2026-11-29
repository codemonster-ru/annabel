<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Mail\Contracts\MailerInterface;
use Codemonster\Mail\Message;

class AdminPasswordResetMailer
{
    public function __construct(
        private MailerInterface $mailer,
    ) {
    }

    public function available(): bool
    {
        $origin = config('cms.password_reset_origin');

        return is_string($origin) && preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~iD', $origin) === 1;
    }

    public function send(User $user, string $token): void
    {
        $fromAddress = (string) config('mail.from.address', 'hello@example.com');
        $fromName = (string) config('mail.from.name', 'Annabel');
        $url = sprintf(
            '%s/admin/reset-password?token=%s',
            (string) config('cms.password_reset_origin'),
            rawurlencode($token),
        );

        $this->mailer->send(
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
