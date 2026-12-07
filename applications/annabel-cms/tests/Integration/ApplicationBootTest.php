<?php

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Admin\Services\AdminNavigationRegistry;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatorInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\PermissionRegistry;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Razor\Components\ComponentRegistry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ApplicationBootTest extends TestCase
{
    public function testModulesBootInDependencyOrderAndContractsResolve(): void
    {
        $app = $this->app();
        $modules = $app->make(ModuleManager::class);
        $adminNavigation = $app->make(AdminNavigationRegistry::class);

        self::assertSame([
            'Core' => '1.1.0',
            'Auth' => '1.0.0',
            'Settings' => '1.0.0',
            'Admin' => '1.0.0',
            'AdminModules' => '1.1.0',
            'Pages' => '1.1.0',
            'AdminPages' => '1.0.0',
            'AdminSettings' => '1.0.0',
            'AdminUsers' => '1.0.0',
            'Setup' => '1.0.0',
        ], $modules->listAll());

        self::assertSame([
            [
                'value' => 'appearance',
                'label' => 'Appearance',
                'leadingIcon' => 'paintBrush',
                'children' => [[
                    'value' => 'admin.appearance.themes',
                    'label' => 'Themes',
                    'href' => '/admin/settings/themes',
                ]],
            ],
            [
                'value' => 'dashboard',
                'label' => 'Dashboard',
                'leadingIcon' => 'house',
                'href' => '/admin',
            ],
            [
                'value' => 'admin.users',
                'label' => 'Users',
                'leadingIcon' => 'users',
                'children' => [
                    [
                        'value' => 'admin.users.list',
                        'label' => 'User list',
                        'href' => '/admin/users',
                    ],
                    [
                        'value' => 'admin.users.roles',
                        'label' => 'Roles',
                        'href' => '/admin/roles',
                    ],
                ],
            ],
            [
                'value' => 'admin.pages',
                'label' => 'Pages',
                'leadingIcon' => 'file-text',
                'href' => '/admin/pages',
            ],
            [
                'value' => 'admin.publication-categories',
                'label' => 'Publication categories',
                'leadingIcon' => 'folder',
                'href' => '/admin/publication-categories',
            ],
            [
                'value' => 'admin.media',
                'label' => 'Media',
                'leadingIcon' => 'image',
                'href' => '/admin/media',
            ],
            [
                'value' => 'settings',
                'label' => 'Settings',
                'leadingIcon' => 'gear',
                'children' => [
                    [
                        'value' => 'admin.settings.general',
                        'label' => 'General',
                        'href' => '/admin/settings/general',
                    ],
                    [
                        'value' => 'admin.settings.modules',
                        'label' => 'Modules',
                        'href' => '/admin/settings/modules',
                    ],
                    [
                        'value' => 'admin.settings.system-updates',
                        'label' => 'System updates',
                        'href' => '/admin/settings/system/updates',
                    ],
                    [
                        'value' => 'admin.settings.licenses',
                        'label' => 'Licenses',
                        'href' => '/admin/settings/licenses',
                    ],
                ],
            ],
        ], $adminNavigation->navigation());
        self::assertSame('General', $adminNavigation->label('admin.settings.general'));
        self::assertSame('Modules', $adminNavigation->label('admin.settings.modules'));
        self::assertSame('System updates', $adminNavigation->label('admin.settings.system-updates'));
        self::assertSame('Licenses', $adminNavigation->label('admin.settings.licenses'));
        self::assertSame('User list', $adminNavigation->label('admin.users.list'));
        self::assertSame('Roles', $adminNavigation->label('admin.users.roles'));
        self::assertNull($adminNavigation->label('admin.missing'));

        $basePath = dirname(__DIR__, 2);
        self::assertSame([
            $basePath . '/app/Modules/Core/database/migrations',
            $basePath . '/app/Modules/Auth/database/migrations',
            $basePath . '/app/Modules/Settings/database/migrations',
            $basePath . '/app/Modules/Pages/database/migrations',
            $basePath . '/app/Modules/AdminPages/database/migrations',
        ], $modules->migrationPaths());
        self::assertSame([
            $basePath . '/app/Modules/Auth/database/seeds',
            $basePath . '/app/Modules/Settings/database/seeds',
            $basePath . '/app/Modules/Pages/database/seeds',
        ], $modules->seedPaths());
        self::assertSame($modules->migrationPaths(), config('database.migrations.paths'));
        self::assertSame($modules->seedPaths(), config('database.seeds.paths'));

        self::assertInstanceOf(AuthenticatorInterface::class, $app->make(AuthenticatorInterface::class));
        self::assertInstanceOf(UserSessionInterface::class, $app->make(UserSessionInterface::class));
        $permissions = $app->make(PermissionRegistry::class)->all();
        self::assertCount(34, $permissions);
        self::assertContains('pages.publish', array_column($permissions, 'code'));
        self::assertContains('publications.categories.manage', array_column($permissions, 'code'));
        self::assertContains('media.view', array_column($permissions, 'code'));
        self::assertContains('media.upload', array_column($permissions, 'code'));
        self::assertContains('media.update', array_column($permissions, 'code'));
        self::assertContains('media.delete', array_column($permissions, 'code'));
        self::assertContains('roles.update', array_column($permissions, 'code'));
        self::assertContains('roles.permissions.manage', array_column($permissions, 'code'));
        self::assertContains('users.roles.manage', array_column($permissions, 'code'));
        self::assertInstanceOf(AdminScreenRendererInterface::class, $app->make(AdminScreenRendererInterface::class));
        self::assertInstanceOf(SiteSettings::class, $app->make(SiteSettings::class));
    }

    public function testCodeMonsterUiRendersThePublicRazorPage(): void
    {
        $app = $this->app();
        $components = $app->make(ComponentRegistry::class);

        self::assertTrue($components->handles('cm-card'));

        $html = $app->getView()->render('pages::show', [
            'title' => '<Welcome>',
            'meta_title' => 'Home',
            'meta_description' => 'A "quoted" description & more',
            'content' => "Safe <content>\nSecond line",
            'site' => (object) ['locale' => 'en', 'site_name' => 'Annabel'],
        ]);

        self::assertStringContainsString('data-cm-theme="system"', $html);
        self::assertStringContainsString('href="/css/pages.css"', $html);
        self::assertStringNotContainsString('<style', $html);
        self::assertStringContainsString('class="cm-container cm-container--md cms-page"', $html);
        self::assertStringContainsString('class="cm-card"', $html);
        self::assertStringContainsString('&lt;Welcome&gt;', $html);
        self::assertStringContainsString("Safe &lt;content&gt;\nSecond line", $html);
        self::assertStringContainsString('content="A &quot;quoted&quot; description &amp; more"', $html);
        self::assertStringNotContainsString('<Welcome>', $html);
        self::assertStringNotContainsString('<content>', $html);
    }

    private function app(): Application
    {
        return require dirname(__DIR__, 2) . '/bootstrap/app.php';
    }
}
