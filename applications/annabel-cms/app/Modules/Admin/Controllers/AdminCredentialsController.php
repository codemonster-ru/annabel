<?php

namespace Codemonster\Cms\Modules\Admin\Controllers;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Admin\Services\AdminShellRenderer;
use Codemonster\Cms\Modules\Admin\Services\RememberCookieResponseFactory;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatorInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessConfirmation;
use Codemonster\Cms\Modules\Auth\Services\AccountCredentials;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Validation\Validator;

final class AdminCredentialsController
{
    public function __construct(
        private UserSessionInterface $users,
        private AuthenticatorInterface $authenticator,
        private AccessConfirmation $confirmation,
        private AccountCredentials $credentials,
        private AdminShellRenderer $renderer,
        private RememberCookieResponseFactory $cookies,
        private Validator $validator,
    ) {
    }

    public function password(): Response
    {
        $user = $this->users->current(true) ?? throw new HttpException(401);
        if (!$user->temporaryPassword && !$user->hasPermission('admin.access')) {
            throw new HttpException(403);
        }

        return $this->renderer->render(false, 'change-password');
    }

    public function change(Request $request): Response
    {
        $user = $this->users->current(true) ?? throw new HttpException(401);
        $data = $this->validator->validateOrFail([
            'current_password' => (string) $request->input('current_password'),
            'password' => (string) $request->input('password'),
            'password_confirmation' => (string) $request->input('password_confirmation'),
        ], [
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
            'password_confirmation' => 'required|string',
        ]);
        $this->credentials->changeOwn($user, $data['current_password'], $data['password']);
        $this->users->logout();

        return $this->cookies->withoutRememberToken(Response::json(['redirect' => '/admin/login']));
    }

    public function confirm(Request $request): Response
    {
        $user = $this->users->current(true) ?? throw new HttpException(401);
        $proof = $this->authenticator->attempt($user->username, (string) $request->input('password'));
        if ($proof === null || $proof->temporaryPassword || (string) $proof->id !== (string) $user->id
            || $proof->authVersion !== $user->authVersion
        ) {
            throw new HttpException(422, 'The password could not be confirmed.');
        }
        $this->confirmation->record($proof);

        return Response::json(['message' => 'Password confirmed.']);
    }
}
