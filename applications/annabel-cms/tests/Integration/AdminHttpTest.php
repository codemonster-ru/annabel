<?php

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Annabel\Application;
use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Admin\Middleware\AdminThrottle;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatorInterface;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Core\ModuleApi;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\ModuleRequestScope;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Modules\Core\Services\ModuleInstaller;
use Codemonster\Cms\Modules\Core\Services\ModuleUpdater;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Settings\Models\SiteSetting;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Database\Connection;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Security\Csrf\CsrfTokenManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class AdminHttpTest extends TestCase
{
    public function testGuestReceivesVueShell(): void
    {
        $response = $this->app()->handle(new Request('GET', '/admin/login'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('id="admin-app"', (string) $response->getContent());
        self::assertMatchesRegularExpression(
            '#/admin/assets/admin-[^"]+\.js#',
            (string) $response->getContent(),
        );
    }

    public function testAdminLoginRequiresCsrfToken(): void
    {
        $response = $this->app()->handle(new Request(
            'POST',
            '/admin/login',
            [],
            ['login' => 'admin@example.com', 'password' => 'secret'],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(419, $response->getStatusCode());
        self::assertSame(
            'CSRF token mismatch.',
            json_decode((string) $response->getContent(), true)['message'],
        );
    }

    public function testAdminCanLoginThroughContracts(): void
    {
        $app = $this->app();
        $identity = new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true);
        $session = new InMemoryUserSession();

        $app->getContainer()->instance(
            AuthenticatorInterface::class,
            new FixedAuthenticator($identity),
        );
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $token = $app->make(CsrfTokenManager::class)->token();
        $response = $app->handle(new Request(
            'POST',
            '/admin/login',
            [],
            [
                '_token' => $token,
                'login' => 'admin@example.com',
                'password' => 'secret',
            ],
            ['Accept' => 'application/json'],
        ));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($payload['authenticated']);
        self::assertSame('admin@example.com', $payload['user']['email']);
        self::assertSame($identity, $session->current());
    }

    public function testAdminLoginPreservesThePublicUnavailableMessage(): void
    {
        $app = $this->app();
        $authenticator = $this->createStub(AuthenticatorInterface::class);
        $authenticator->method('attempt')->willThrowException(new QueryException('Fixture unavailable.'));
        $app->getContainer()->instance(AuthenticatorInterface::class, $authenticator);

        $response = $app->handle(new Request('POST', '/admin/login', body: [
            '_token' => $app->make(CsrfTokenManager::class)->token(),
            'login' => 'admin@example.test',
            'password' => 'fixture-password',
        ], headers: ['Accept' => 'application/json']));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame([
            'message' => 'Authentication is unavailable.',
            'status' => 503,
        ], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testModuleApiPreservesItsOwnErrorEnvelopeAndReferences(): void
    {
        $app = $this->app();
        $module = ModuleManifest::read(dirname(__DIR__) . '/fixtures/modules-v2/noticeboard');
        $manager = $this->createStub(ModuleManager::class);
        $manager->method('definitions')->willReturn([$module->name => $module]);
        $scope = new ModuleRequestScope($manager);
        $api = new ModuleApi(
            $app->make(AccessTransaction::class),
            $this->createStub(AuthorizationInterface::class),
            $this->createStub(UserSessionInterface::class),
            $app->make(CsrfTokenManager::class),
            $scope,
        );
        $binding = $module->name . ':' . $module->metadata['settings']['read'];
        foreach ([
            '/fixture/module-failure' => static fn () => throw new \RuntimeException('Fixture unavailable.'),
            '/fixture/module-invalid-response' => static fn (): Response => Response::json(['unexpected' => true]),
            '/fixture/module-failed-content' => static fn (): Response => new class ('', 200, ['Content-Type' => 'application/json']) extends Response {
                public function getContent(): string
                {
                    throw new \RuntimeException('Private module response fixture diagnostic');
                }
            },
            '/fixture/module-http-error' => static fn () => throw new HttpException(503, 'Module diagnostic.', ['Retry-After' => '60']),
        ] as $path => $next) {
            $app->get($path, static fn (Request $request): Response => $scope->handle(
                $request,
                static fn (Request $scoped): Response => $api->handle($scoped, $next),
                $binding,
            ));
        }

        $diagnostics = tmpfile();
        self::assertIsResource($diagnostics);
        $previousLog = ini_set('error_log', stream_get_meta_data($diagnostics)['uri']);
        try {
            foreach ([
                '/fixture/module-failure' => ['code' => 'module_request_failed'],
                '/fixture/module-invalid-response' => ['message' => 'The module request is unavailable.'],
                '/fixture/module-failed-content' => ['message' => 'The module request is unavailable.'],
            ] as $path => $body) {
                $response = $app->handle(new Request('GET', $path, headers: ['Accept' => 'application/json']));
                $reference = $response->getHeaderLine('X-Annabel-Reference');
                self::assertSame(500, $response->getStatusCode());
                self::assertSame($body, json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
                self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
                self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/D', $reference);
                rewind($diagnostics);
                $records = (string) stream_get_contents($diagnostics);
                self::assertStringContainsString($reference, $records);
                self::assertStringNotContainsString('Private module response fixture diagnostic', $records);
            }
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            fclose($diagnostics);
        }

        $moduleError = $app->handle(new Request('GET', '/fixture/module-http-error', headers: ['Accept' => 'application/json']));
        self::assertSame(503, $moduleError->getStatusCode());
        self::assertSame('60', $moduleError->getHeaderLine('Retry-After'));
        self::assertSame(['message' => 'The module request is unavailable.'], json_decode($moduleError->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testNonAdminCannotLoginToAdmin(): void
    {
        $app = $this->app();
        $identity = new AuthenticatedUser(2, 'user', 'user@example.com', ['user']);

        $app->getContainer()->instance(
            AuthenticatorInterface::class,
            new FixedAuthenticator($identity),
        );
        $app->getContainer()->instance(UserSessionInterface::class, new InMemoryUserSession());

        $token = $app->make(CsrfTokenManager::class)->token();
        $response = $app->handle(new Request(
            'POST',
            '/admin/login',
            [],
            [
                '_token' => $token,
                'login' => 'user@example.com',
                'password' => 'secret',
            ],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(403, $response->getStatusCode());
    }

    public function testUserWithAdminAccessPermissionCanLogin(): void
    {
        $app = $this->app();
        $identity = new AuthenticatedUser(2, 'editor', 'editor@example.com', ['editor'], ['admin.access', 'pages.view']);

        $app->getContainer()->instance(
            AuthenticatorInterface::class,
            new FixedAuthenticator($identity),
        );
        $app->getContainer()->instance(UserSessionInterface::class, new InMemoryUserSession());

        $token = $app->make(CsrfTokenManager::class)->token();
        $response = $app->handle(new Request(
            'POST',
            '/admin/login',
            [],
            [
                '_token' => $token,
                'login' => 'editor@example.com',
                'password' => 'secret',
            ],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testPermissionLimitsAdminRoutesAndNavigation(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(
            2,
            'editor',
            'editor@example.com',
            ['editor'],
            ['admin.access', 'pages.view'],
        ));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $pages = $app->handle(new Request('GET', '/admin/pages'));
        $users = $app->handle(new Request(
            'GET',
            '/admin/users',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(200, $pages->getStatusCode());
        self::assertStringContainsString('/admin/pages', (string) $pages->getContent());
        self::assertStringNotContainsString('/admin/users', (string) $pages->getContent());
        self::assertSame(403, $users->getStatusCode());
    }

    public function testOwnPagePermissionReachesObjectPolicy(): void
    {
        $app = $this->app();
        $connection = new Connection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $connection->statement('CREATE TABLE pages (id INTEGER PRIMARY KEY, owner_id INTEGER NULL)');
        $connection->table('pages')->insert(['id' => 999999, 'owner_id' => 2]);
        Page::setConnectionResolver(static fn () => $connection);
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(
            2,
            'editor',
            'editor@example.com',
            ['editor'],
            ['admin.access', 'pages.view', 'pages.update.own'],
        ));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request('GET', '/admin/pages/999999/edit'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testMediaNavigationAndUploadHonorTheirOwnPermissions(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $app->getContainer()->instance(UserSessionInterface::class, $session);
        $session->login(new AuthenticatedUser(
            2,
            'reader',
            'reader@example.test',
            ['editor'],
            ['admin.access', 'media.view'],
        ));

        $screen = $app->handle(new Request('GET', '/admin/media'));
        self::assertSame(200, $screen->getStatusCode());
        self::assertStringContainsString('/admin/media', (string) $screen->getContent());

        $invalidSearch = $app->handle(new Request('GET', '/admin/media/data', ['q' => str_repeat('x', 256)]));
        self::assertSame(422, $invalidSearch->getStatusCode());
        $error = json_decode((string) $invalidSearch->getContent(), true);
        self::assertSame('media_invalid_search', $error['code']);
        self::assertSame([$error['message']], $error['errors']['q']);

        $token = $app->make(CsrfTokenManager::class)->token();
        $denied = $app->handle(new Request('POST', '/admin/media/upload', [], ['_token' => $token], ['Accept' => 'application/json']));
        self::assertSame(403, $denied->getStatusCode());

        $session->login(new AuthenticatedUser(
            2,
            'editor',
            'editor@example.test',
            ['editor'],
            ['admin.access', 'media.view', 'media.upload'],
        ));
        $missingCsrf = $app->handle(new Request('POST', '/admin/media/upload', [], [], ['Accept' => 'application/json']));
        self::assertSame(419, $missingCsrf->getStatusCode());
    }

    public function testGuestCannotCallAdminLogout(): void
    {
        $app = $this->app();
        $token = $app->make(CsrfTokenManager::class)->token();
        $response = $app->handle(new Request(
            'POST',
            '/admin/logout',
            [],
            ['_token' => $token],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testPublicationCategoryManagementAndMetadataWritesHonorTheirOwnGuards(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $app->getContainer()->instance(UserSessionInterface::class, $session);
        config(['cms.origin' => 'https://cms.example.test']);
        $session->login(new AuthenticatedUser(
            2,
            'editor',
            'editor@example.test',
            ['editor'],
            ['admin.access', 'pages.create'],
        ));
        $invalidSearch = $app->handle(new Request('GET', '/admin/publication-categories/data', ['q' => str_repeat('x', 121)]));
        self::assertSame(422, $invalidSearch->getStatusCode());
        self::assertArrayHasKey('q', json_decode($invalidSearch->getContent(), true)['errors']);

        $token = $app->make(CsrfTokenManager::class)->token();
        $headers = ['Accept' => 'application/json', 'Origin' => 'https://other.example.test'];
        $body = ['_token' => $token, 'publication' => json_encode(['kind' => 'news'], JSON_THROW_ON_ERROR)];
        $publication = $app->handle(new Request('POST', '/admin/pages/data', [], $body, $headers));
        self::assertSame(403, $publication->getStatusCode());
        $headers['Origin'] = 'https://cms.example.test';
        $category = '/admin/publication-categories/create';
        self::assertSame(403, $app->handle(new Request('POST', $category, [], ['_token' => $token], $headers))->getStatusCode());

        $session->login(new AuthenticatedUser(
            2,
            'editor',
            'editor@example.test',
            ['editor'],
            ['admin.access', 'publications.categories.manage'],
        ));
        self::assertSame(419, $app->handle(new Request('POST', $category, [], [], $headers))->getStatusCode());
        self::assertSame(200, $app->handle(new Request('GET', '/admin/publication-categories'))->getStatusCode());
    }

    public function testAdminCanOpenUserList(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request('GET', '/admin/users'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"screen":"admin.users.list"', (string) $response->getContent());
        self::assertStringContainsString('"locale":"en"', (string) $response->getContent());
    }

    public function testGuestCannotLoadUserListData(): void
    {
        $response = $this->app()->handle(new Request(
            'GET',
            '/admin/users/data',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testGuestCannotLoadUserRoleOptions(): void
    {
        $response = $this->app()->handle(new Request(
            'GET',
            '/admin/users/role-options',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testAdminCanOpenRoleList(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request('GET', '/admin/roles'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"screen":"admin.roles.list"', (string) $response->getContent());
    }

    public function testGuestCannotLoadRoleListData(): void
    {
        $response = $this->app()->handle(new Request(
            'GET',
            '/admin/roles/data',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testAdminCanOpenGeneralSettings(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request('GET', '/admin/settings/general'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"screen":"admin.settings.general"', (string) $response->getContent());
    }

    public function testGuestCannotLoadGeneralSettingsData(): void
    {
        $response = $this->app()->handle(new Request(
            'GET',
            '/admin/settings/general/data',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testAdminCanOpenModuleList(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request('GET', '/admin/settings/modules'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"screen":"admin.settings.modules"', (string) $response->getContent());
    }

    public function testAdminCanLoadModuleListData(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request(
            'GET',
            '/admin/settings/modules/data',
            ['page' => '1', 'per_page' => '10'],
            [],
            ['Accept' => 'application/json'],
        ));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $payload['data']);
        self::assertSame(0, $payload['total']);
        self::assertSame(1, $payload['current_page']);
        self::assertSame(10, $payload['per_page']);
    }

    public function testAdminCanOpenSystemUpdates(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request('GET', '/admin/settings/system/updates'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            '"screen":"admin.settings.system-updates"',
            (string) $response->getContent(),
        );
    }

    public function testAdminCanLoadSystemUpdateData(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $response = $app->handle(new Request(
            'GET',
            '/admin/settings/system/updates/data',
            [],
            [],
            ['Accept' => 'application/json'],
        ));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1.1.0', $payload['cms_version']);
        self::assertNull($payload['latest_version']);
        self::assertSame('stable', $payload['channel']);
        self::assertNull($payload['last_checked_at']);
        self::assertNull($payload['last_successful_update_at']);
        self::assertSame(10, $payload['total']);
        self::assertSame(1, $payload['current_page']);
        self::assertSame(10, $payload['per_page']);
        self::assertSame([
            'Admin',
            'AdminModules',
            'AdminPages',
            'AdminSettings',
            'AdminUsers',
            'Auth',
            'Core',
            'Pages',
            'Settings',
            'Setup',
        ], array_column($payload['components'], 'name'));
        self::assertSame(
            [
                'name' => 'Setup',
                'installed_version' => null,
                'release_version' => '1.0.0',
                'available_version' => null,
            ],
            $payload['components'][9],
        );
    }

    public function testGuestCannotLoadSystemUpdateData(): void
    {
        $response = $this->app()->handle(new Request(
            'GET',
            '/admin/settings/system/updates/data',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testGuestCannotLoadModuleListData(): void
    {
        $response = $this->app()->handle(new Request(
            'GET',
            '/admin/settings/modules/data',
            [],
            [],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testModuleInstallRequiresMaintenance(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $installer = $this->createMock(ModuleInstaller::class);
        $installer->expects(self::never())->method('install');
        $app->getContainer()->instance(ModuleInstaller::class, $installer);

        $response = $app->handle(new Request(
            'POST',
            '/admin/settings/modules/data/Demo/install',
            [],
            ['_token' => $app->make(CsrfTokenManager::class)->token()],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(409, $response->getStatusCode());
    }

    public function testModuleUpdateRequiresMaintenance(): void
    {
        $app = $this->app();
        $session = new InMemoryUserSession();
        $session->login(new AuthenticatedUser(1, 'admin', 'admin@example.com', ['admin'], superadministrator: true));
        $app->getContainer()->instance(UserSessionInterface::class, $session);

        $updater = $this->createMock(ModuleUpdater::class);
        $updater->expects(self::never())->method('update');
        $app->getContainer()->instance(ModuleUpdater::class, $updater);

        $response = $app->handle(new Request(
            'POST',
            '/admin/settings/modules/data/Demo/update',
            [],
            ['_token' => $app->make(CsrfTokenManager::class)->token()],
            ['Accept' => 'application/json'],
        ));

        self::assertSame(409, $response->getStatusCode());
    }

    private function app(): Application
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->getContainer()->instance(InstallationState::class, new InstalledInstallationState());
        $throttle = $this->createStub(AdminThrottle::class);
        $throttle->method('handle')->willReturnCallback(static fn (Request $request, callable $next) => $next($request));
        $app->getContainer()->instance(AdminThrottle::class, $throttle);

        $settings = $this->createStub(SiteSettings::class);
        $settings->method('current')->willReturn(new SiteSetting([
            'id' => 1,
            'site_name' => 'Annabel CMS',
            'locale' => 'en',
        ], true));
        $app->getContainer()->instance(SiteSettings::class, $settings);

        $installations = $this->createStub(ModuleInstallationRegistry::class);
        $installedNames = [
            'Core',
            'Auth',
            'Settings',
            'Admin',
            'AdminModules',
            'Pages',
            'AdminPages',
            'AdminSettings',
            'AdminUsers',
        ];
        $installations->method('records')->willReturn(array_fill_keys($installedNames, [
            'is_enabled' => true,
            'installed_version' => '1.0.0',
            'installed_at' => null,
            'updated_at' => null,
        ]));
        $installations->method('states')->willReturn(array_fill_keys($installedNames, true));
        $app->getContainer()->instance(ModuleInstallationRegistry::class, $installations);

        return $app;
    }
}

final class InstalledInstallationState extends InstallationState
{
    public function __construct()
    {
        parent::__construct(sys_get_temp_dir() . '/annabel-cms-test-installed.json');
    }

    public function isInstalled(): bool
    {
        return true;
    }
}

final class FixedAuthenticator implements AuthenticatorInterface
{
    public function __construct(
        private ?AuthenticatedUser $user,
    ) {
    }

    public function attempt(string $login, string $password): ?AuthenticatedUser
    {
        return $this->user;
    }
}

final class InMemoryUserSession implements UserSessionInterface
{
    private ?AuthenticatedUser $user = null;

    public function current(bool $forceRefresh = false): ?AuthenticatedUser
    {
        return $this->user;
    }

    public function login(AuthenticatedUser $user, bool $remember = false): ?string
    {
        $this->user = $user;

        return null;
    }

    public function logout(): void
    {
        $this->user = null;
    }

    public function forgetRememberToken(int|string $userId): void
    {
    }

    public function rememberCookieName(): string
    {
        return 'annabel_remember';
    }

    public function rememberCookieLifetime(): int
    {
        return 2592000;
    }

    public function hasRole(string $role, bool $strict = false): bool
    {
        return $this->user?->hasRole($role) ?? false;
    }
}
