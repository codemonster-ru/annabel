<?php

namespace Codemonster\Cms\Modules\Admin\Controllers;

use Codemonster\Cms\Modules\Admin\Services\AdminPasswordResetMailer;
use Codemonster\Cms\Modules\Admin\Services\AdminShellRenderer;
use Codemonster\Cms\Modules\Admin\Services\RememberCookieResponseFactory;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccountCredentials;
use Codemonster\Cms\Modules\Auth\Services\PasswordResetTokenService;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Validation\Validator;

class AdminPasswordResetController
{
    private const PASSWORD_RESET_TTL_SECONDS = 3600;

    public function __construct(
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private AdminShellRenderer $renderer,
        private PasswordResetTokenService $tokens,
        private AccountCredentials $credentials,
        private AdminPasswordResetMailer $mailer,
        private RememberCookieResponseFactory $rememberCookies,
        private Validator $validator,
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

        $token = trim((string) $request->input('token'));

        if ($token === '' || $this->tokens->validRecord($token) === null) {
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

        if ($this->mailer->available()) {
            $reset = $this->credentials->issueReset($validated['email'], self::PASSWORD_RESET_TTL_SECONDS);
            if ($reset !== null) {
                $this->mailer->send($reset['user'], $reset['token']);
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
