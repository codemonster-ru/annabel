<?php

namespace Codemonster\Cms\Modules\Admin\Controllers;

use Codemonster\Cms\Modules\Admin\Services\AdminPasswordResetMailer;
use Codemonster\Cms\Modules\Admin\Services\AdminShellRenderer;
use Codemonster\Cms\Modules\Admin\Services\PasswordResetQueue;
use Codemonster\Cms\Modules\Admin\Services\RememberCookieResponseFactory;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccountCredentials;
use Codemonster\Cms\Modules\Auth\Services\PasswordResetTokenService;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Validation\Validator;
use Psr\Log\LoggerInterface;

class AdminPasswordResetController
{
    public function __construct(
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private AdminShellRenderer $renderer,
        private PasswordResetTokenService $tokens,
        private AccountCredentials $credentials,
        private AdminPasswordResetMailer $mailer,
        private PasswordResetQueue $queue,
        private RememberCookieResponseFactory $rememberCookies,
        private Validator $validator,
        private LoggerInterface $logger,
    ) {
    }

    public function forgotPassword(): Response
    {
        $redirect = $this->redirectIfAuthenticatedAdmin();

        if ($redirect !== null) {
            return $redirect;
        }

        return $this->renderer->render(false, 'forgot-password');
    }

    public function showResetPassword(Request $request): Response
    {
        $redirect = $this->redirectIfAuthenticatedAdmin();

        if ($redirect !== null) {
            return $redirect;
        }

        $token = $request->query('token');

        if (!$this->mailer->available() || !is_string($token) || $this->tokens->validRecord($token) === null) {
            return Response::redirect('/admin/forgot-password');
        }

        return $this->renderer->render(false, 'reset-password', [
            'resetToken' => $token,
        ]);
    }

    public function sendForgotPassword(Request $request): Response
    {
        $validated = $this->validator->validateOrFail([
            'email' => trim((string) $request->input('email')),
        ], [
            'email' => 'required|email',
        ]);

        if (!$this->mailer->available()) {
            return $this->json([
                'message' => 'Email recovery is unavailable. Contact your administrator.',
                'code' => 'email_recovery_unavailable',
            ], 503);
        }
        if (strlen($validated['email']) <= 254) {
            try {
                $this->queue->submit($validated['email']);
            } catch (\Throwable) {
                $this->logger->warning('CMS password reset queue is unavailable.');
            }
        }

        return $this->json([
            'message' => 'If an admin account with that email exists, we have sent a password reset link.',
        ]);
    }

    public function resetPassword(Request $request): Response
    {
        $validated = $this->validator->validateOrFail([
            'token' => trim((string) $request->input('token')),
            'password' => (string) $request->input('password'),
            'password_confirmation' => (string) $request->input('password_confirmation'),
        ], [
            'token' => 'required',
            'password' => 'required|min:8|confirmed',
            'password_confirmation' => 'required',
        ]);

        if (!$this->mailer->available()) {
            throw new \Codemonster\Annabel\Http\Exceptions\HttpException(422, 'The password reset link is invalid or expired.');
        }
        $this->credentials->recoverOrdinary($validated['token'], $validated['password']);

        return $this->rememberCookies->withoutRememberToken($this->json([
            'message' => 'Password updated successfully.',
            'redirect' => '/admin/login',
        ]));
    }

    private function redirectIfAuthenticatedAdmin(): ?Response
    {
        $user = $this->users->current(true);

        if ($user === null) {
            return null;
        }

        if ($this->authorization->denies($user, 'admin.access')) {
            abort(403);
        }

        return Response::redirect('/admin');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status = 200): Response
    {
        return new Response(json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ), $status, [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }
}
