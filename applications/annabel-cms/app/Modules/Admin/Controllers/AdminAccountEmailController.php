<?php

namespace Codemonster\Cms\Modules\Admin\Controllers;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Admin\Services\AdminPasswordResetMailer;
use Codemonster\Cms\Modules\Admin\Services\AdminShellRenderer;
use Codemonster\Cms\Modules\Admin\Services\PasswordResetQueue;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessAdministration;
use Codemonster\Cms\Modules\Auth\Services\AccountEmail;
use Codemonster\Cms\Modules\Auth\Services\AccountEmailPurpose;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Validation\Validator;

final class AdminAccountEmailController
{
    public function __construct(
        private AccountEmail $email,
        private AccessAdministration $access,
        private UserSessionInterface $users,
        private AdminPasswordResetMailer $mailer,
        private PasswordResetQueue $queue,
        private AdminShellRenderer $renderer,
        private Validator $validator,
    ) {
    }

    public function invite(Request $request, string $id): Response
    {
        $this->requireDelivery();
        $revision = $request->input('access_revision');
        $this->access->invite($this->actor(), $id, is_scalar($revision) ? (int) $revision : 0, $this->email, $this->queue->submitAccountEmail(...));

        return Response::json(['message' => 'Invitation queued for delivery.'], 202);
    }

    public function requestVerification(): Response
    {
        $this->requireDelivery();
        $this->email->requestVerification($this->actor(), $this->queue->submitAccountEmail(...));

        return Response::json(['message' => 'Verification email queued for delivery.'], 202);
    }

    public function invitation(Request $request): Response
    {
        return $this->show($request, AccountEmailPurpose::Invitation, 'invitation');
    }

    public function verification(Request $request): Response
    {
        return $this->show($request, AccountEmailPurpose::Verification, 'verify-email');
    }

    public function accept(Request $request): Response
    {
        $this->requireDelivery();
        $password = $this->validator->validateOrFail([
            'password' => $request->input('password'),
            'password_confirmation' => $request->input('password_confirmation'),
        ], [
            'password' => 'required|string|min:8|confirmed',
            'password_confirmation' => 'required|string',
        ]);
        $this->email->consume(AccountEmailPurpose::Invitation, $this->token($request->input('token')), $password['password']);

        return Response::json(['message' => 'Your account is ready. Sign in to continue.', 'redirect' => '/admin/login']);
    }

    public function verify(Request $request): Response
    {
        $this->requireDelivery();
        $this->email->consume(AccountEmailPurpose::Verification, $this->token($request->input('token')));

        return Response::json(['message' => 'Your email address is confirmed.', 'redirect' => '/admin/login']);
    }

    private function show(Request $request, AccountEmailPurpose $purpose, string $screen): Response
    {
        $token = $this->token($request->query('token'));
        $valid = $this->mailer->accountEmailAvailable() && $this->email->validLink($purpose, $token);

        return $this->renderer->render(false, $screen, ['resetToken' => $valid ? $token : null]);
    }

    private function requireDelivery(): void
    {
        if (!$this->mailer->accountEmailAvailable()) {
            throw new PublicHttpException(503, 'Account email is unavailable. Contact your administrator.', [
                'X-Annabel-Error-Code' => 'account_email_unavailable',
            ]);
        }
    }

    private function actor(): AuthenticatedUser
    {
        return $this->users->current(true) ?? throw new HttpException(401);
    }

    private function token(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
