<?php

namespace Codemonster\Cms\Modules\Admin\Services;

use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessPolicy;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Http\Response;
use Codemonster\View\View;

class AdminShellRenderer implements AdminScreenRendererInterface
{
    public function __construct(
        private AdminNavigationRegistry $navigation,
        private UserSessionInterface $users,
        private AdminAssetManager $assets,
        private SiteSettings $settings,
        private View $view,
        private AdminPasswordResetMailer $mailer,
        private AccessPolicy $accessPolicy,
    ) {
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function render(bool $isAuthenticated, string $screen, array $extra = []): Response
    {
        try {
            $assets = $this->assets->tags();

            return new Response($this->view->render('admin::app', [
                'boot' => $this->payload($isAuthenticated, $screen, $extra) + ['assetGeneration' => $assets['generation'] ?? null],
                'assets' => $assets,
            ]), 200, AssetRuntime::SHELL_HEADERS);
        } catch (AssetFailure $failure) {
            return AssetRuntime::failure($failure, AssetRuntime::SHELL_HEADERS);
        }
    }

    public function renderAuthenticated(
        string $screen,
        ?string $navigationValue = null,
        ?string $pageTitle = null,
    ): Response {
        $navigationValue ??= $screen;

        return $this->render(true, $screen, [
            'navigationValue' => $navigationValue,
            'pageTitle' => $pageTitle ?? $this->navigation->label($navigationValue),
        ]);
    }

    /**
     * @return array{
     *     authenticated: bool,
     *     screen: string,
     *     csrfToken: string,
     *     user: array{id: int|string, username: string, email: string, roles: array<int, string>, permissions: array<int, string>}|null,
     *     navigation: array<int, array{value: string, label: string, leadingIcon?: string, href?: string, children?: array<mixed>}>,
     *     navigationValue: string,
     *     pageTitle: string|null,
     *     siteName: string,
     *     locale: string,
     *     interfaceLocale: string,
     *     emailResetAvailable: bool,
     *     emailVerificationAvailable: bool,
     *     resetToken: string|null
     * }
     * @param array<string, mixed> $extra
     */
    public function payload(bool $isAuthenticated, string $screen = 'login', array $extra = []): array
    {
        $user = $isAuthenticated ? $this->users->current() : null;
        $navigation = $user !== null ? $this->navigation->navigationFor($user) : [];
        $settings = $this->settings->current();

        return array_merge([
            'authenticated' => $isAuthenticated,
            'screen' => $screen,
            'csrfToken' => csrf_token(),
            'user' => $user?->toArray(),
            'navigation' => $navigation,
            'navigationValue' => $isAuthenticated ? $screen : '',
            'pageTitle' => $isAuthenticated ? $this->navigation->label($screen) : null,
            'siteName' => (string) $settings->site_name,
            'locale' => (string) $settings->locale,
            'interfaceLocale' => InterfaceLocale::admin($user?->adminLocale),
            'emailResetAvailable' => $this->mailer->available(),
            'emailVerificationAvailable' => $user !== null && $user->authVersion > 0
                && !$user->emailVerified && !$user->temporaryPassword && $this->mailer->accountEmailAvailable()
                && !$this->accessPolicy->isPrivileged($user->id),
            'resetToken' => null,
        ], $extra);
    }
}
