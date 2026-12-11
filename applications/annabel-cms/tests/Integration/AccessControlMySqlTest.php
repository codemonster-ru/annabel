<?php

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Annabel\Application;
use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Admin\Services\AdminAssetManager;
use Codemonster\Cms\Modules\AdminPages\Controllers\PageManagementController;
use Codemonster\Cms\Modules\AdminPages\Services\PageDraftStore;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Modules\Auth\Services\AccessConfirmation;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Auth\Services\AccountCredentials;
use Codemonster\Cms\Modules\Auth\Services\AccountEmail;
use Codemonster\Cms\Modules\Auth\Services\AccountEmailPurpose;
use Codemonster\Cms\Modules\Auth\Services\AdminAccountCreator;
use Codemonster\Cms\Modules\Auth\Services\PasswordResetTokenService;
use Codemonster\Cms\Modules\Auth\Services\PermissionRegistry;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Setup\Services\CmsInstaller;
use Codemonster\Cms\Modules\Setup\Services\DatabaseProbe;
use Codemonster\Cms\Modules\Setup\Services\DatabaseTarget;
use Codemonster\Cms\Modules\Setup\Services\EnvironmentFile;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\DateTime\FrozenClock;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Scheduler\Schedule;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Codemonster\Session\Session;
use PDO;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccessControlMySqlTest extends TestCase
{
    private PDO $server;
    private string $database;
    private string $directory;
    private Application $app;
    private int $root;
    private int $systemRole;
    private string $firstAdminPassword;

    protected function setUp(): void
    {
        if (getenv('ANNABEL_S1_MYSQL_TEST') !== '1') {
            self::markTestSkipped('Requires an isolated MySQL test server. Set ANNABEL_S1_MYSQL_TEST=1 to run.');
        }

        $host = getenv('ANNABEL_S1_MYSQL_HOST') ?: '127.0.0.1';
        $port = getenv('ANNABEL_S1_MYSQL_PORT') ?: '3306';
        $username = getenv('ANNABEL_S1_MYSQL_USER') ?: 'root';
        $password = getenv('ANNABEL_S1_MYSQL_PASSWORD') ?: '';
        $this->server = new PDO("mysql:host={$host};port={$port}", $username, $password);
        $this->database = 'annabel_s1_' . bin2hex(random_bytes(8));
        $this->server->exec('CREATE DATABASE ' . $this->database);
        $this->directory = sys_get_temp_dir() . '/' . $this->database;
        mkdir($this->directory, 0700);
        $_ENV['DB_CONNECTION'] = 'mysql';
        $_ENV['DB_HOST'] = $host;
        $_ENV['DB_PORT'] = $port;
        $_ENV['DB_DATABASE'] = $this->database;
        $_ENV['DB_USERNAME'] = $username;
        $_ENV['DB_PASSWORD'] = $password;
        $this->app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $state = new InstallationState($this->directory . '/installed.json');
        $this->app->getContainer()->instance(InstallationState::class, $state);

        $installer = new CmsInstaller(
            $this->app,
            new EnvironmentFile($this->directory . '/environment.json'),
            $state,
            $this->app->make(ModuleManager::class),
            $this->app->make(AdminAccountCreator::class),
            new DatabaseProbe(),
            $this->app->make(AccessTransaction::class),
            $this->app->make(AdminAssetManager::class),
            $this->app->make(LoggerInterface::class),
        );
        $database = (array) config('database.connections.mysql');
        $status = $installer->start(DatabaseTarget::from($database), $database);
        config(['database.installation_id' => $status['installation_id']]);
        $this->firstAdminPassword = bin2hex(random_bytes(24));
        $administrator = [
            'username' => 'first-admin',
            'email' => 'first@example.test',
            'password' => $this->firstAdminPassword,
        ];
        while ($status['state'] !== 'installed') {
            $status = $installer->advance($status['installation_id'], $status['revision'], $administrator);
        }
        self::assertTrue($state->isInstalled());
        $this->root = (int) db()->table('users')->where('username', 'first-admin')->first()['id'];
        $this->systemRole = (int) db()->table('roles')->where('code', 'admin')->first()['id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->server->exec('DROP DATABASE ' . $this->database);
        }
        if (isset($this->directory)) {
            foreach (['environment.json', 'installed.json', 'installed.json.lock', 'worker.log'] as $file) {
                if (is_file($this->directory . '/' . $file)) {
                    unlink($this->directory . '/' . $file);
                }
            }
            rmdir($this->directory);
        }
    }

    public function testDirectApiEnforcesActorTargetAndGrantAndKeepsTheLastAdmin(): void
    {
        $operator = $this->user('operator');
        $target = $this->user('target-user');
        $operatorRole = $this->role('operator-role', [
            'admin.access', 'users.view', 'users.create', 'users.update', 'users.delete', 'users.roles.manage',
            'roles.view', 'roles.create', 'roles.permissions.manage', 'pages.view', 'pages.create', 'modules.manage',
        ]);
        $pageRole = $this->role('page-reader', ['pages.view']);
        $this->assign($operator, $operatorRole);
        $this->login('operator', 'User-test-password');

        $originalAudit = db()->table('access_audit')->count();
        self::assertSame(403, $this->call('GET', '/admin/settings/modules/data')->getStatusCode());
        self::assertSame(403, $this->call('POST', "/admin/users/data/{$operator}", $this->userFields('operator') + [
            'roles' => [],
        ])->getStatusCode());
        self::assertSame(403, $this->call('POST', "/admin/users/data/{$target}", $this->userFields('target-user') + [
            'roles' => [['id' => $this->systemRole]],
        ])->getStatusCode());
        $denied = $this->call('POST', "/admin/users/data/{$this->root}/temporary-password", [
            'access_revision' => '1',
            'password' => 'Fixture-replacement-password',
            'password_confirmation' => 'Fixture-replacement-password',
        ]);
        self::assertSame(403, $denied->getStatusCode());
        self::assertStringContainsString('application/json', $denied->getHeaderLine('Content-Type'));
        self::assertSame(403, $this->call('POST', "/admin/roles/data/{$pageRole}", $this->roleFields('page-reader') + [
            'permissions' => ['pages.view', 'settings.update'],
        ])->getStatusCode());
        self::assertSame(403, $this->call('POST', "/admin/users/data/{$this->root}", array_replace(
            $this->userFields('first-admin', 'first@example.test'),
            ['is_active' => '0'],
        ))->getStatusCode());
        self::assertSame($originalAudit, db()->table('access_audit')->count());
        self::assertFalse(db()->table('role_user')->where('user_id', $target)->exists());

        self::assertSame(200, $this->call('POST', "/admin/users/data/{$target}", $this->userFields('target-user') + [
            'roles' => [['id' => $pageRole]],
        ])->getStatusCode());
        self::assertTrue(db()->table('role_user')->where('user_id', $target)->where('role_id', $pageRole)->exists());
        self::assertSame($originalAudit + 1, db()->table('access_audit')->count());
        self::assertSame(200, $this->call('POST', "/admin/roles/data/{$pageRole}", $this->roleFields('page-reader') + [
            'permissions' => ['pages.view', 'pages.create'],
        ])->getStatusCode());
        self::assertTrue(db()->table('role_permission')->where('role_id', $pageRole)->where('permission', 'pages.create')->exists());
        self::assertSame(409, $this->call('POST', "/admin/users/data/{$target}", $this->userFields('target-user'))->getStatusCode());

        db()->table('role_permission')->where('role_id', $operatorRole)->where('permission', 'admin.access')->delete();
        self::assertSame(403, $this->call('GET', '/admin/users/data')->getStatusCode());
        $this->login('first-admin', $this->firstAdminPassword);
        self::assertSame(403, $this->call('POST', "/admin/users/data/{$this->root}/superadministrator", [
            'access_revision' => '1',
            'grant' => '0',
        ])->getStatusCode());

        $backup = $this->user('temporary-admin');
        $this->assign($backup, $this->systemRole);
        db()->table('role_user')->where('user_id', $backup)->update(['active_until' => '2037-01-01 00:00:00']);
        self::assertTrue($this->app->make(AccessTransaction::class)->hasPermanentAdministrator());
        try {
            $this->app->make(AccessTransaction::class)->run(function (): void {
                db()->table('users')->where('id', $this->root)->update(['is_active' => 0]);
            });
            self::fail('The transaction committed without a permanent superadministrator.');
        } catch (HttpException $error) {
            self::assertSame(409, $error->getStatusCode());
        }
        self::assertSame(1, (int) db()->table('users')->where('id', $this->root)->first()['is_active']);
    }

    public function testScheduledMembershipSurvivesProfileAndRoleChanges(): void
    {
        $target = $this->user('scheduled-user');
        $existing = $this->role('first-role', ['pages.view']);
        $new = $this->role('second-role', ['pages.create']);
        $this->assign($target, $existing);
        $membership = db()->table('role_user')->where('user_id', $target)->where('role_id', $existing);
        $membership->update(['active_until' => '2035-01-01 01:02:03']);
        $this->login('first-admin', $this->firstAdminPassword);

        $fields = $this->userFields('scheduled-user', 'changed@example.test');
        self::assertSame(200, $this->call('POST', "/admin/users/data/{$target}", $fields)->getStatusCode());
        self::assertSame('2035-01-01 01:02:03', $membership->first()['active_until']);

        $fields['access_revision'] = '2';
        $roles = [
            ['id' => $existing, 'active_until' => '2035-01-01T01:02:03.000Z'],
            ['id' => $new],
        ];
        self::assertSame(200, $this->call('POST', "/admin/users/data/{$target}", $fields + ['roles' => $roles])->getStatusCode());
        self::assertSame('2035-01-01 01:02:03', $membership->first()['active_until']);
        self::assertTrue(db()->table('role_user')->where('user_id', $target)->where('role_id', $new)->exists());

        $empty = $this->role('empty-role', []);
        self::assertSame(409, $this->call('POST', "/admin/roles/data/{$empty}/delete", ['access_revision' => '2'])->getStatusCode());
        self::assertSame(200, $this->call('POST', "/admin/roles/data/{$empty}/delete", ['access_revision' => '1'])->getStatusCode());
        self::assertFalse(db()->table('roles')->where('id', $empty)->exists());
    }

    public function testTemporaryPasswordAndAuditFailureAreAtomic(): void
    {
        $target = $this->user('content-user');
        $role = $this->role('content-reader', ['admin.access', 'pages.view']);
        $this->assign($target, $role);
        $this->login('content-user', 'User-test-password', true);
        $oldStore = session();
        $account = db()->table('users')->where('id', $target);
        $oldRememberToken = $account->first()['remember_token'];
        self::assertIsString($oldRememberToken);
        $user = User::find($target);
        self::assertInstanceOf(User::class, $user);
        $tokens = $this->app->make(PasswordResetTokenService::class);
        $oldResetToken = $tokens->issue($user, 600);

        $this->login('first-admin', $this->firstAdminPassword);
        $payload = ['access_revision' => '1', 'password' => 'Temporary-test-password', 'password_confirmation' => 'Temporary-test-password'];
        db()->statement("CREATE TRIGGER reject_access_audit BEFORE INSERT ON access_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'");
        self::assertSame(500, $this->call('POST', "/admin/users/data/{$target}/temporary-password", $payload)->getStatusCode());
        db()->statement('DROP TRIGGER reject_access_audit');
        self::assertSame($oldRememberToken, $account->first()['remember_token']);
        self::assertSame(1, (int) $account->first()['auth_version']);
        self::assertNotNull($tokens->validRecord($oldResetToken));

        self::assertSame(200, $this->call('POST', "/admin/users/data/{$target}/temporary-password", $payload)->getStatusCode());
        $temporary = $account->first();
        self::assertSame(2, (int) $temporary['auth_version']);
        self::assertTrue((bool) $temporary['temporary_password']);
        self::assertNull($temporary['remember_token']);
        self::assertNull($tokens->validRecord($oldResetToken));
        $this->app->getContainer()->instance('session', $oldStore);
        self::assertSame(401, $this->call('GET', '/admin/pages/data')->getStatusCode());

        $response = $this->login('content-user', 'Temporary-test-password', true);
        self::assertStringContainsString('/admin/password', $response->getContent());
        self::assertSame(403, $this->call('GET', '/admin/pages/data')->getStatusCode());
        self::assertNull($account->first()['remember_token']);
        self::assertSame(200, $this->call('POST', '/admin/password', [
            'current_password' => 'Temporary-test-password',
            'password' => 'Permanent-test-password',
            'password_confirmation' => 'Permanent-test-password',
        ])->getStatusCode());
        $permanent = $account->first();
        self::assertSame(3, (int) $permanent['auth_version']);
        self::assertFalse((bool) $permanent['temporary_password']);
        self::assertNull($permanent['remember_token']);
        self::assertSame(401, $this->call('POST', '/admin/login', [
            'login' => 'content-user',
            'password' => 'Temporary-test-password',
        ])->getStatusCode());
        $this->login('content-user', 'Permanent-test-password');
        self::assertSame(200, $this->call('GET', '/admin/pages/data')->getStatusCode());
        $audit = db()->table('access_audit')->where('target', "user:{$target}")->orderBy('id')->get();
        self::assertSame(['user.temporary_password', 'user.password_change'], array_column($audit, 'action'));
        self::assertSame([(string) $this->root, (string) $target], array_column($audit, 'actor'));
        self::assertSame(['[]', '[]'], array_column($audit, 'changes'));
    }

    public function testOperatorRecoveryRestoresAnInactiveSuperadministrator(): void
    {
        db()->table('users')->where('id', $this->root)->update(['is_active' => 0]);
        self::assertFalse($this->app->make(AccessTransaction::class)->hasPermanentAdministrator());
        $this->app->make(AccountCredentials::class)->recoverPrivileged($this->root, 'Restored-test-password');
        self::assertTrue($this->app->make(AccessTransaction::class)->hasPermanentAdministrator());
        $this->login('first-admin', 'Restored-test-password');
        self::assertSame(200, $this->call('GET', '/admin/users/data')->getStatusCode());
    }

    public function testAccountEmailPreservesProvisioningAndResetBoundaries(): void
    {
        $target = $this->user('invited-user');
        db()->table('users')->where('id', $target)->update(['temporary_password' => 1]);
        $email = $this->app->make(AccountEmail::class);
        $this->login('first-admin', $this->firstAdminPassword);
        $invite = "/admin/users/data/{$target}/invite";
        $body = ['access_revision' => '1'];
        self::assertSame(503, $this->call('POST', $invite, $body)->getStatusCode());

        config([
            'cms.account_email_enabled' => true,
            'cms.origin' => 'https://cms.example.test',
            'mail.default' => 'smtp',
            'mail.from.address' => 'noreply@example.test',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.dsn' => 'smtps://smtp.example.test',
        ]);
        $this->app->make(AccessConfirmation::class)->forget();
        self::assertSame(403, $this->call('POST', $invite, $body)->getStatusCode());
        self::assertSame(200, $this->call('POST', '/admin/confirm-password', ['password' => $this->firstAdminPassword])->getStatusCode());
        self::assertSame(202, $this->call('POST', $invite, $body)->getStatusCode());
        $queue = db()->table('cms_password_reset_jobs')->first();
        self::assertNotNull($queue);
        self::assertArrayHasKey('reservation_token', $queue);
        self::assertNull($queue['reservation_token']);
        self::assertTrue(db()->table('migrations')
            ->where('migration', '2026_12_11_000002_add_reservation_token_to_password_reset_jobs')->exists());
        $job = json_decode($queue['payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['user_id', 'purpose', 'request_id', 'requested_at'], array_keys($job));
        $first = $email->issue($target, AccountEmailPurpose::Invitation, $job['request_id']);
        self::assertNotNull($first);
        self::assertSame(202, $this->call('POST', $invite, $body)->getStatusCode());
        self::assertFalse($email->validLink(AccountEmailPurpose::Invitation, $first['token']));
        self::assertNull($email->issue($target, AccountEmailPurpose::Invitation, $job['request_id']));
        $request = db()->table('cms_account_email_tokens')->where('user_id', $target)->first();
        self::assertNotNull($request);
        $issued = $email->issue($target, AccountEmailPurpose::Invitation, $request['request_id']);
        self::assertNotNull($issued);
        self::assertFalse($email->validLink(AccountEmailPurpose::Verification, $issued['token']));
        $accept = ['token' => $issued['token'], 'password' => 'Accepted-account-password', 'password_confirmation' => 'Accepted-account-password'];
        self::assertSame(200, $this->call('POST', '/admin/invitation', $accept)->getStatusCode());
        self::assertSame(422, $this->call('POST', '/admin/invitation', $accept)->getStatusCode());
        $user = User::find($target);
        self::assertInstanceOf(User::class, $user);
        self::assertFalse($user->temporary_password);
        self::assertNotNull($user->email_verified_at);
        self::assertSame(2, $user->auth_version);
        self::assertFalse(db()->table('role_user')->where('user_id', $target)->exists());

        $existing = $this->user('existing-ordinary');
        $role = $this->role('email-reader', ['admin.access']);
        $this->assign($existing, $role);
        $this->login('existing-ordinary', 'User-test-password');
        $this->app->make(AccessConfirmation::class)->forget();
        self::assertSame(403, $this->call('POST', '/admin/account/verify-email')->getStatusCode());
        self::assertSame(200, $this->call('POST', '/admin/confirm-password', ['password' => 'User-test-password'])->getStatusCode());
        self::assertSame(202, $this->call('POST', '/admin/account/verify-email')->getStatusCode());
        $request = db()->table('cms_account_email_tokens')->where('user_id', $existing)->first();
        self::assertNotNull($request);
        $issued = $email->issue($existing, AccountEmailPurpose::Verification, $request['request_id']);
        self::assertNotNull($issued);
        db()->table('cms_account_email_tokens')->where('id', $request['id'])->update(['expires_at' => 1]);
        self::assertFalse($email->validLink(AccountEmailPurpose::Verification, $issued['token']));
        self::assertSame(422, $this->call('POST', '/admin/verify-email', ['token' => $issued['token']])->getStatusCode());
        self::assertNull(db()->table('users')->where('id', $existing)->first()['email_verified_at']);
        self::assertSame(202, $this->call('POST', '/admin/account/verify-email')->getStatusCode());
        $request = db()->table('cms_account_email_tokens')->where('user_id', $existing)->first();
        self::assertNotNull($request);
        $issued = $email->issue($existing, AccountEmailPurpose::Verification, $request['request_id']);
        self::assertNotNull($issued);
        self::assertSame(200, $this->call('POST', '/admin/verify-email', ['token' => $issued['token']])->getStatusCode());
        $verified = User::find($existing);
        self::assertInstanceOf(User::class, $verified);
        self::assertSame(1, $verified->auth_version);
        self::assertTrue(password_verify('User-test-password', $verified->password));
        self::assertNotNull($verified->email_verified_at);
        self::assertNotNull($this->app->make(AccountCredentials::class)->issueReset($verified->email, 3600));
    }

    public function testPagesAndSettingsRejectStaleWrites(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $this->login('first-admin', $this->firstAdminPassword);
        $created = $this->call('POST', '/admin/pages/data', [
            'slug' => 'unpublished',
            'title' => 'Unpublished page',
            'content' => 'Draft',
            'is_active' => '0',
        ]);
        self::assertSame(200, $created->getStatusCode());
        self::assertFalse(json_decode($created->getContent(), true)['page']['is_active']);
        $page = db()->table('pages')->where('slug', 'home')->first();
        self::assertNotNull($page);
        $path = '/admin/pages/data/' . $page['id'];
        $form = ['revision' => '1', 'slug' => 'home', 'title' => 'First editor', 'content' => 'Updated text', 'is_active' => '1'];
        $saved = $this->call('POST', $path, $form, $origin);
        self::assertSame(200, $saved->getStatusCode(), $saved->getContent());
        $payload = json_decode($saved->getContent(), true);
        self::assertSame($page['title'], $payload['page']['title']);
        self::assertSame('First editor', $payload['draft']['title']);
        $form['title'] = 'Stale editor';
        $stale = $this->call('POST', $path, $form, $origin);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('revision_conflict', json_decode($stale->getContent(), true)['code']);
        self::assertSame(409, $this->call('POST', $path . '/delete', ['revision' => '1'])->getStatusCode());
        $publish = '/admin/pages/' . $page['id'] . '/draft/publish';
        self::assertSame(403, $this->call('POST', $publish, ['revision' => $payload['page']['revision']])->getStatusCode());
        self::assertSame($page['title'], Page::findActiveBySlug('home')?->title);
        self::assertSame(200, $this->call('POST', $publish, ['revision' => $payload['page']['revision']], $origin)->getStatusCode());
        self::assertSame('First editor', Page::findActiveBySlug('home')?->title);

        $settings = '/admin/settings/general/data';
        $body = ['revision' => '1', 'site_name' => 'First setting', 'locale' => 'en'];
        self::assertSame(200, $this->call('POST', $settings, $body)->getStatusCode());
        $body['site_name'] = 'Stale setting';
        self::assertSame(409, $this->call('POST', $settings, $body)->getStatusCode());
        self::assertSame('First setting', db()->table('site_settings')->where('id', 1)->first()['site_name']);
    }

    public function testSiteCalendarChangesPresentationAndResolvesEditorSchedulesInUtc(): void
    {
        $this->login('first-admin', $this->firstAdminPassword);
        $settingsPath = '/admin/settings/general/data';
        $initial = json_decode($this->call('GET', $settingsPath)->getContent(), true);
        $calendar = ['timezone' => 'America/New_York', 'date_format' => 'd.m.Y', 'time_format' => 'g:i A'];
        $defaults = ['timezone' => 'UTC', 'date_format' => 'Y-m-d', 'time_format' => 'H:i'];
        self::assertSame($defaults, array_intersect_key($initial['settings'], $defaults));
        self::assertContains($calendar['timezone'], $initial['calendar_options']['timezones']);
        $settingsForm = ['site_name' => 'Example calendar', 'locale' => 'en'];
        $configured = $this->call('POST', $settingsPath, $settingsForm + $calendar + ['revision' => '1']);
        self::assertSame(200, $configured->getStatusCode(), $configured->getContent());
        self::assertSame(409, $this->call('POST', $settingsPath, $settingsForm + $defaults + ['revision' => '1'])->getStatusCode());

        $legacy = $this->call('POST', $settingsPath, $settingsForm + ['revision' => '2']);
        self::assertSame(200, $legacy->getStatusCode(), $legacy->getContent());
        self::assertSame($calendar, array_intersect_key(json_decode($legacy->getContent(), true)['settings'], $calendar));

        $path = '/admin/pages/data';
        $form = [
            'slug' => 'local-schedule', 'title' => 'Calendar example', 'content' => 'Body', 'is_active' => '0',
            'schedule_timezone' => $calendar['timezone'], 'active_until' => '2026-12-01T00:00:53.400Z',
        ];
        foreach (['2026-03-08T02:30', '2026-11-01T01:30'] as $unclearMinute) {
            $invalid = $this->call('POST', $path, $form + ['active_from' => $unclearMinute]);
            self::assertSame(422, $invalid->getStatusCode(), $invalid->getContent());
            self::assertArrayHasKey('active_from', json_decode($invalid->getContent(), true)['errors']);
        }

        $saved = $this->call('POST', $path, $form + ['active_from' => '2026-06-10T09:30']);
        self::assertSame(200, $saved->getStatusCode(), $saved->getContent());
        $payload = json_decode($saved->getContent(), true);
        self::assertSame($calendar, $payload['calendar']);
        $page = $payload['page'];
        self::assertSame('2026-06-10T13:30:00+00:00', $page['active_from']);
        self::assertSame('2026-12-01T00:00:53+00:00', $page['active_until']);
        $wall = ['active_from' => '2026-06-10T09:30', 'active_until' => '2026-11-30T19:00'];
        self::assertSame($wall, $page['schedule_wall']);
        self::assertSame('10.06.2026 9:30 AM', $page['display_times']['publication_date']);
        foreach (['created_at', 'updated_at'] as $date) {
            $localDate = (new \DateTimeImmutable($page[$date]))->setTimezone(new \DateTimeZone($calendar['timezone']));
            self::assertSame($localDate->format('d.m.Y g:i A'), $page['display_times'][$date]);
        }
        $stored = db()->table('pages')->where('id', $page['id'])->first();
        self::assertSame('2026-06-10 13:30:00', $stored['active_from']);
        self::assertSame('2026-12-01 00:00:53', $stored['active_until']);
        foreach ([$path, $path . '/' . $page['id']] as $endpoint) {
            $editor = $this->call('GET', $endpoint);
            self::assertSame(200, $editor->getStatusCode(), $editor->getContent());
            $editorPayload = json_decode($editor->getContent(), true);
            self::assertSame($calendar, $editorPayload['calendar']);
            $editorPage = $editorPayload['page'] ?? array_column($editorPayload['data'], null, 'id')[$page['id']];
            self::assertSame($wall, $editorPage['schedule_wall']);
            self::assertSame($page['display_times'], $editorPage['display_times']);
        }
        ini_set('error_log', $this->directory . '/worker.log');
        $components = $this->call('GET', '/admin/pages/components');
        self::assertSame(503, $components->getStatusCode(), $components->getContent());
        self::assertSame($calendar, json_decode($components->getContent(), true)['calendar']);

        $changed = $this->call('POST', $settingsPath, $settingsForm + ['timezone' => 'UTC', 'revision' => '3']);
        self::assertSame(200, $changed->getStatusCode(), $changed->getContent());
        $pagePath = $path . '/' . $page['id'];
        $refreshed = json_decode($this->call('GET', $pagePath)->getContent(), true)['page'];
        self::assertSame($page['active_from'], $refreshed['active_from']);
        self::assertSame($page['active_until'], $refreshed['active_until']);
        self::assertSame(['active_from' => '2026-06-10T13:30', 'active_until' => '2026-12-01T00:00'], $refreshed['schedule_wall']);
        self::assertSame('10.06.2026 1:30 PM', $refreshed['display_times']['publication_date']);
        $staleForm = $form + ['revision' => $page['revision'], 'active_from' => '2026-11-01T03:30'];
        $staleZone = $this->call('POST', $pagePath, $staleForm);
        self::assertSame(422, $staleZone->getStatusCode(), $staleZone->getContent());
        self::assertArrayHasKey('schedule_timezone', json_decode($staleZone->getContent(), true)['errors']);
        self::assertSame($stored, db()->table('pages')->where('id', $page['id'])->first());

        // Resubmitting untouched editor dates preserves the UTC seconds suppressed in wall inputs.
        $absolute = $this->call('POST', $pagePath, array_replace($staleForm, [
            'active_from' => '2026-06-10T13:30:00.000Z', 'active_until' => '2026-12-01T00:00:53.000Z',
        ]));
        self::assertSame(200, $absolute->getStatusCode(), $absolute->getContent());
        $resaved = json_decode($absolute->getContent(), true)['page'];
        self::assertSame($refreshed['active_from'], $resaved['active_from']);
        self::assertSame($refreshed['active_until'], $resaved['active_until']);
        self::assertSame($refreshed['schedule_wall'], $resaved['schedule_wall']);
    }

    public function testPublicationMetadataAndReferencesFollowPageRevisionAndPermissions(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $this->login('first-admin', $this->firstAdminPassword);

        $category = $this->call('POST', '/admin/publication-categories/create', ['name' => 'Release news', 'slug' => 'release-news'], $origin);
        self::assertSame(201, $category->getStatusCode(), $category->getContent());
        $category = json_decode($category->getContent(), true)['item'];
        $categoryDelete = '/admin/publication-categories/' . $category['id'] . '/delete';
        $cover = str_repeat('a', 32);
        self::assertTrue(db()->table('media_files')->insert([
            'id' => $cover, 'name' => 'cover.png', 'mime' => 'image/png', 'size' => 80, 'width' => 1, 'height' => 1,
            'created_at' => '2026-12-07 00:00:00',
        ]));
        $form = ['slug' => 'release-notes', 'title' => 'Release notes', 'content' => 'Draft body', 'is_active' => '0'];
        $publication = ['kind' => 'news', 'excerpt' => 'A release preview', 'author' => 'Editorial team',
            'cover_media_id' => $cover, 'category_ids' => [$category['id']]];
        $created = $this->call('POST', '/admin/pages/data', $form + ['publication' => json_encode($publication)], $origin);
        self::assertSame(200, $created->getStatusCode(), $created->getContent());
        $page = json_decode($created->getContent(), true)['page'];
        $path = '/admin/pages/data/' . $page['id'];
        self::assertSame($publication + ['categories' => [array_diff_key($category, ['revision' => true])]], $page['publication']);
        self::assertFalse($page['is_active']);
        self::assertTrue(db()->table('page_media')->where('page_id', $page['id'])->where('media_id', $cover)->exists());

        $cannotDelete = $this->call('POST', $categoryDelete, ['revision' => $category['revision']], $origin);
        self::assertSame(409, $cannotDelete->getStatusCode());
        self::assertSame('category_in_use', json_decode($cannotDelete->getContent(), true)['code']);

        $ordinarySave = $this->call('POST', $path, $form + ['revision' => $page['revision']]);
        self::assertSame(200, $ordinarySave->getStatusCode(), $ordinarySave->getContent());
        $saved = json_decode($ordinarySave->getContent(), true)['page'];
        self::assertSame($page['publication'], $saved['publication']);
        self::assertSame(409, $this->call('POST', $path, $form + ['revision' => $page['revision'], 'publication' => 'null'], $origin)->getStatusCode());
        self::assertTrue(db()->table('page_media')->where('page_id', $page['id'])->where('media_id', $cover)->exists());

        $list = $this->app->handle(new Request('GET', '/admin/pages/data', ['kind' => 'news'], [], ['Accept' => 'application/json']));
        self::assertSame(200, $list->getStatusCode(), $list->getContent());
        self::assertSame([$page['id']], array_column(json_decode($list->getContent(), true)['data'], 'id'));

        $categoryUpdate = '/admin/publication-categories/' . $category['id'] . '/update';
        $renameForm = ['name' => 'Release updates', 'slug' => $category['slug'], 'revision' => $category['revision']];
        $renamed = $this->call('POST', $categoryUpdate, $renameForm, $origin);
        self::assertSame(200, $renamed->getStatusCode(), $renamed->getContent());
        $expectedCategory = array_replace($category, ['name' => $renameForm['name'], 'revision' => $category['revision'] + 1]);
        self::assertSame($expectedCategory, json_decode($renamed->getContent(), true)['item']);
        $staleRename = $this->call('POST', $categoryUpdate, array_replace($renameForm, ['name' => 'Stale category']), $origin);
        self::assertSame(409, $staleRename->getStatusCode());
        self::assertSame('revision_conflict', json_decode($staleRename->getContent(), true)['code']);

        $categories = $this->app->handle(new Request('GET', '/admin/publication-categories/data', ['q' => $renameForm['name']], [], ['Accept' => 'application/json']));
        self::assertSame(200, $categories->getStatusCode(), $categories->getContent());
        self::assertSame([$expectedCategory], json_decode($categories->getContent(), true)['items']);
        $readBack = $this->call('GET', $path);
        self::assertSame(200, $readBack->getStatusCode(), $readBack->getContent());
        self::assertSame(
            $publication + ['categories' => [array_diff_key($expectedCategory, ['revision' => true])]],
            json_decode($readBack->getContent(), true)['page']['publication'],
        );

        $cleared = $this->call('POST', $path, $form + ['revision' => $saved['revision'], 'publication' => 'null'], $origin);
        self::assertSame(200, $cleared->getStatusCode(), $cleared->getContent());
        self::assertNull(json_decode($cleared->getContent(), true)['page']['publication']);
        self::assertFalse(db()->table('page_media')->where('page_id', $page['id'])->where('media_id', $cover)->exists());
        self::assertSame(200, $this->call('POST', $categoryDelete, ['revision' => $expectedCategory['revision']], $origin)->getStatusCode());
    }

    public function testPublishedPagePickerRequiresAccessToEditThemeSettings(): void
    {
        $path = '/admin/settings/themes/published-pages';
        self::assertSame(401, $this->call('GET', $path)->getStatusCode());

        $viewer = $this->user('theme-viewer');
        $this->assign($viewer, $this->role('theme-viewer-role', ['admin.access', 'themes.view', 'pages.view']));
        $this->login('theme-viewer', 'User-test-password');
        self::assertSame(403, $this->call('GET', $path)->getStatusCode());

        $editor = $this->user('theme-editor');
        $this->assign($editor, $this->role('theme-editor-role', ['admin.access', 'themes.settings.update']));
        $this->login('theme-editor', 'User-test-password');
        self::assertSame(403, $this->call('GET', $path)->getStatusCode());

        $this->assign($editor, $this->role('theme-view-role', ['themes.view']));
        $response = $this->call('GET', $path);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(['data' => [['title' => 'Welcome to Annabel', 'path' => '/']],
            'current_page' => 1, 'per_page' => 20, 'total' => 1], json_decode($response->getContent(), true));
    }

    public function testPublishedPagePickerSearchAndPaginationUseOnlyTheLiveEdition(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $this->login('first-admin', $this->firstAdminPassword);
        $get = fn (array $query): Response => $this->app->handle(new Request(
            'GET',
            '/admin/settings/themes/published-pages',
            $query,
            [],
            ['Accept' => 'application/json'],
        ));

        $now = time();
        $earlier = gmdate('Y-m-d H:i:s', $now - 3600);
        $later = gmdate('Y-m-d H:i:s', $now + 3600);
        $ids = [];
        for ($number = 1; $number <= 21; $number++) {
            $ids[] = db()->table('pages')->insertGetId([
                'slug' => sprintf('menu-%02d', $number), 'title' => 'Available link',
                'content' => 'Stored editorial content', 'meta_title' => 'Stored SEO title',
                'is_active' => 1, 'active_from' => $earlier, 'active_until' => $later, 'owner_id' => $this->root,
            ]);
        }
        foreach ([
            ['slug' => 'menu-inactive', 'is_active' => 0],
            ['slug' => 'menu-future', 'is_active' => 1, 'active_from' => $later],
            ['slug' => 'menu-expired', 'is_active' => 1, 'active_until' => $earlier],
            ['slug' => 'contacts', 'is_active' => 1, 'title' => 'Контакты 100%'],
        ] as $fixture) {
            self::assertTrue(db()->table('pages')->insert($fixture + ['title' => 'Unavailable link', 'content' => 'Page body']));
        }

        $staged = $this->call('POST', '/admin/pages/data/' . $ids[0], [
            'slug' => 'private-menu', 'title' => 'Pending menu name', 'content' => 'Pending body', 'is_active' => '1', 'revision' => 1,
        ], $origin);
        self::assertSame(200, $staged->getStatusCode(), $staged->getContent());
        self::assertSame('private-menu', json_decode($staged->getContent(), true)['draft']['slug']);

        $first = $get(['q' => ' menu- ']);
        self::assertSame(200, $first->getStatusCode(), $first->getContent());
        $list = json_decode($first->getContent(), true);
        self::assertSame(1, $list['current_page']);
        self::assertSame(20, $list['per_page']);
        self::assertSame(21, $list['total']);
        self::assertSame(array_map(
            static fn (int $number): array => ['title' => 'Available link', 'path' => sprintf('/pages/menu-%02d', $number)],
            range(1, 20),
        ), $list['data']);
        self::assertSame(['data' => [['title' => 'Available link', 'path' => '/pages/menu-21']],
            'current_page' => 2, 'per_page' => 20, 'total' => 21], json_decode($get(['q' => 'menu-', 'page' => '2'])->getContent(), true));
        self::assertSame(
            ['data' => [], 'current_page' => 3, 'per_page' => 20, 'total' => 21],
            json_decode($get(['q' => 'menu-', 'page' => '3'])->getContent(), true),
        );

        foreach (['Контакты', '%'] as $term) {
            self::assertSame(['data' => [['title' => 'Контакты 100%', 'path' => '/pages/contacts']],
                'current_page' => 1, 'per_page' => 20, 'total' => 1], json_decode($get(['q' => $term])->getContent(), true));
        }
        foreach (['private-menu', 'Pending menu name', 'Unavailable link', '_'] as $term) {
            self::assertSame(
                ['data' => [], 'current_page' => 1, 'per_page' => 20, 'total' => 0],
                json_decode($get(['q' => $term])->getContent(), true),
            );
        }
    }

    public function testPublishedDraftRetainsPrivateContentAndReferencesUntilExplicitPromotion(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $this->login('first-admin', $this->firstAdminPassword);
        $fields = ['slug' => 'visible-news', 'title' => 'Public title', 'meta_title' => 'Public SEO',
            'content' => 'Public body', 'is_active' => '1'];
        $original = $this->call('POST', '/admin/pages/data', $fields + ['publication' => ['kind' => 'article']], $origin);
        self::assertSame(200, $original->getStatusCode(), $original->getContent());
        $page = json_decode($original->getContent(), true)['page'];
        $id = $page['id'];
        $old = db()->table('pages')->where('id', $id)->first();
        self::assertNotNull($old);
        $categoryResponse = $this->call('POST', '/admin/publication-categories/create', ['name' => 'Pending rubric', 'slug' => 'pending'], $origin);
        self::assertSame(201, $categoryResponse->getStatusCode(), $categoryResponse->getContent());
        $category = json_decode($categoryResponse->getContent(), true)['item']['id'];
        $cover = str_repeat('b', 32);
        self::assertTrue(db()->table('media_files')->insert([
            'id' => $cover, 'name' => 'alternative.png', 'mime' => 'image/png', 'size' => 80, 'width' => 1, 'height' => 1,
            'created_at' => '2026-12-07 00:00:00',
        ]));

        $path = '/admin/pages/data/' . $id;
        $edit = array_replace($fields, [
            'slug' => 'pending-news', 'title' => 'Private title', 'meta_title' => 'Private SEO',
            'content' => 'Private body', 'revision' => $page['revision'],
        ]);
        $publication = ['kind' => 'news', 'excerpt' => 'Private introduction', 'category_ids' => [$category], 'cover_media_id' => $cover];
        $response = $this->call('POST', $path, $edit + ['publication' => $publication], $origin);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $staged = json_decode($response->getContent(), true);
        self::assertTrue($staged['page']['has_live_version']);
        self::assertSame('Public SEO', $staged['page']['meta_title']);
        self::assertSame('Private SEO', $staged['draft']['meta_title']);
        self::assertSame('Private body', $staged['draft']['content']);
        self::assertSame('article', $staged['page']['publication']['kind']);
        self::assertSame([$category], $staged['draft']['publication']['category_ids']);
        self::assertSame(array_replace($old, ['revision' => $staged['draft']['revision']]), db()->table('pages')->where('id', $id)->first());
        self::assertSame('Public body', Page::findActiveBySlug('visible-news')?->content);
        self::assertNull(Page::findActiveBySlug('pending-news'));
        self::assertFalse(db()->table('page_media')->where('media_id', $cover)->exists());
        self::assertTrue(db()->table('page_draft_media')->where('media_id', $cover)->exists());
        self::assertSame(404, $this->call('GET', '/media/' . $cover)->getStatusCode());
        self::assertSame(409, $this->call('POST', '/admin/media/' . $cover . '/delete', ['revision' => 1], $origin)->getStatusCode());
        self::assertSame(409, $this->call('POST', '/admin/publication-categories/' . $category . '/delete', ['revision' => 1], $origin)->getStatusCode());

        $shown = json_decode($this->call('GET', $path)->getContent(), true);
        self::assertSame($staged['draft'], $shown['draft']);
        $listed = json_decode($this->call('GET', '/admin/pages/data')->getContent(), true);
        self::assertStringNotContainsString('Private body', json_encode($listed, JSON_THROW_ON_ERROR));
        $action = '/admin/pages/' . $id . '/draft/';
        $scheduled = $this->call('POST', $action . 'schedule', [
            'revision' => $shown['draft']['revision'], 'publish_at' => gmdate('Y-m-d\TH:i:s.000\Z', time() + 600),
        ], $origin);
        self::assertSame(200, $scheduled->getStatusCode(), $scheduled->getContent());
        $pending = json_decode($scheduled->getContent(), true)['draft'];
        self::assertNotNull($pending['scheduled_at']);
        $resaved = $this->call('POST', $path, array_replace($edit, ['revision' => $pending['revision']]), $origin);
        self::assertSame(200, $resaved->getStatusCode(), $resaved->getContent());
        $pending = json_decode($resaved->getContent(), true)['draft'];
        self::assertNull($pending['scheduled_at']);
        self::assertSame('news', $pending['publication']['kind']);
        self::assertSame($cover, $pending['publication']['cover_media_id']);
        self::assertSame(409, $this->call('POST', $action . 'publish', ['revision' => $shown['draft']['revision']], $origin)->getStatusCode());

        $promoted = $this->call('POST', $action . 'publish', ['revision' => $pending['revision']], $origin);
        self::assertSame(200, $promoted->getStatusCode(), $promoted->getContent());
        $published = json_decode($promoted->getContent(), true);
        self::assertNull($published['draft']);
        $live = Page::published()->where('pages.slug', 'pending-news')->first();
        self::assertInstanceOf(Page::class, $live);
        self::assertSame('Private body', $live->content);
        self::assertNull(Page::findActiveBySlug('visible-news'));
        self::assertSame('Private SEO', $published['page']['meta_title']);
        self::assertTrue(db()->table('page_media')->where('media_id', $cover)->exists());
        self::assertFalse(db()->table('page_draft_media')->where('media_id', $cover)->exists());
        self::assertTrue(db()->table('page_publication_categories')->where('category_id', $category)->exists());
        self::assertFalse(db()->table('page_draft_categories')->where('category_id', $category)->exists());

        $clear = $this->call('POST', $path, array_replace($edit, ['revision' => $published['page']['revision'], 'publication' => null]), $origin);
        self::assertSame(200, $clear->getStatusCode(), $clear->getContent());
        $beforeDiscard = json_decode($clear->getContent(), true);
        self::assertNull($beforeDiscard['draft']['publication']);
        self::assertSame($cover, $beforeDiscard['page']['publication']['cover_media_id']);
        $discarded = $this->call('POST', $action . 'discard', ['revision' => $beforeDiscard['draft']['revision']], $origin);
        self::assertSame(200, $discarded->getStatusCode(), $discarded->getContent());
        $afterDiscard = json_decode($discarded->getContent(), true);
        self::assertNull($afterDiscard['draft']);
        self::assertSame($cover, $afterDiscard['page']['publication']['cover_media_id']);
        self::assertSame('Private body', $afterDiscard['page']['content']);
    }

    public function testPageHistoryRestoresAsAnOwnedPrivateDraftAndPreservesCurrentPublication(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $clock = new FrozenClock(new \DateTimeImmutable('2026-12-07T09:00:00+00:00'));
        $this->app->getContainer()->instance(ClockInterface::class, $clock);
        $owner = $this->user('history-owner');
        $other = $this->user('history-other');
        $role = $this->role('history-editor', ['admin.access', 'pages.update.own']);
        $this->assign($owner, $role);
        $this->assign($other, $role);
        $id = (int) db()->table('pages')->insertGetId([
            'slug' => 'public-history', 'title' => 'Public title', 'content' => 'Public body',
            'owner_id' => $owner, 'is_active' => 1, 'active_from' => '2026-12-01 09:00:00',
            'active_until' => '2026-12-31 09:00:00', 'created_by' => $this->root, 'updated_by' => $this->root,
            'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
            'activated_at' => '2026-12-01 09:00:00', 'revision' => 1,
        ]);
        $path = '/admin/pages/' . $id;
        $history = $path . '/history';
        $edit = '/admin/pages/data/' . $id;
        $this->login('first-admin', $this->firstAdminPassword);
        $page = Page::find($id);
        self::assertInstanceOf(Page::class, $page);
        $oldDraft = [
            'slug' => 'previous-private-slug', 'title' => 'Previous draft', 'content' => 'Previous private text',
            'sort_order' => 10, 'meta_title' => 'Previous SEO', 'meta_description' => null,
            'updated_by' => $owner, 'owner_id' => $other, 'is_active' => 0, 'active_from' => null, 'active_until' => null,
        ];
        self::assertTrue($this->app->make(PageDraftStore::class)->save($page, $oldDraft, null, []));
        self::assertSame([], json_decode($this->call('GET', $history)->getContent(), true)['data']);
        $saved = $this->call('POST', $edit, [
            'revision' => $page->revision, 'slug' => 'new-private-slug', 'title' => 'New pending draft',
            'content' => 'New private text', 'owner_id' => $other, 'is_active' => '1',
        ], $origin);
        self::assertSame(200, $saved->getStatusCode(), $saved->getContent());
        $scheduled = $this->call('POST', $path . '/draft/schedule', [
            'revision' => json_decode($saved->getContent(), true)['page']['revision'], 'publish_at' => '2026-12-08T09:00:00.000Z',
        ], $origin);
        self::assertSame(200, $scheduled->getStatusCode(), $scheduled->getContent());
        $draft = json_decode($scheduled->getContent(), true)['draft'];
        self::assertNotNull($draft['scheduled_at']);

        $list = $this->call('GET', $history);
        self::assertSame(200, $list->getStatusCode(), $list->getContent());
        self::assertSame('private, no-store', $list->getHeaderLine('Cache-Control'));
        $listing = json_decode($list->getContent(), true);
        self::assertSame(3, $listing['total']);
        self::assertSame(20, $listing['per_page']);
        [$recent, $old, $baseline] = $listing['data'];
        self::assertSame(['draft', 'draft', 'published'], array_column($listing['data'], 'state'));
        self::assertSame('New pending draft', $recent['title']);
        self::assertSame('2026-12-07T09:00:00+00:00', $recent['saved_at']);
        self::assertNotEmpty($recent['saved_display']);
        self::assertSame('Public title', $baseline['title']);
        self::assertSame('2026-12-01T09:00:00+00:00', $baseline['saved_at']);
        self::assertSame(['id' => $owner, 'label' => 'history-owner'], $old['actor']);
        self::assertNull($old['saved_at']);
        self::assertArrayNotHasKey('content', $old);
        $previewPath = $history . '/' . $old['id'];
        $preview = $this->call('GET', $previewPath);
        self::assertSame(200, $preview->getStatusCode(), $preview->getContent());
        self::assertSame('private, no-store', $preview->getHeaderLine('Cache-Control'));
        $item = json_decode($preview->getContent(), true)['item'];
        self::assertSame('Previous private text', $item['content']);
        self::assertSame('Previous SEO', $item['meta_title']);
        self::assertArrayNotHasKey('owner_id', $item);
        self::assertArrayNotHasKey('scheduled_at', $item);

        $restore = $previewPath . '/restore';
        $body = ['revision' => $draft['revision']];
        $this->login('history-other', 'User-test-password');
        self::assertSame(403, $this->call('GET', $history)->getStatusCode());
        self::assertSame(403, $this->call('GET', $previewPath)->getStatusCode());
        self::assertSame(403, $this->call('POST', $restore, $body, $origin)->getStatusCode());
        $this->login('history-owner', 'User-test-password');
        self::assertSame(419, $this->app->handle(new Request('POST', $restore, [], $body, [
            'Accept' => 'application/json', 'Origin' => $origin,
        ]))->getStatusCode());
        self::assertSame(403, $this->call('POST', $restore, $body)->getStatusCode());
        self::assertSame(409, $this->call('POST', $restore, ['revision' => $draft['revision'] - 1], $origin)->getStatusCode());
        self::assertSame(404, $this->call('POST', $history . '/9999999999/restore', $body, $origin)->getStatusCode());

        $before = db()->table('pages')->where('id', $id)->first();
        self::assertNotNull($before);
        $restored = $this->call('POST', $restore, $body, $origin);
        self::assertSame(200, $restored->getStatusCode(), $restored->getContent());
        self::assertSame('private, no-store', $restored->getHeaderLine('Cache-Control'));
        $result = json_decode($restored->getContent(), true);
        self::assertSame('Previous private text', $result['draft']['content']);
        self::assertSame('Previous SEO', $result['draft']['meta_title']);
        self::assertSame($owner, $result['draft']['owner_id']);
        self::assertTrue($result['draft']['is_active']);
        self::assertSame($result['page']['active_from'], $result['draft']['active_from']);
        self::assertSame($result['page']['active_until'], $result['draft']['active_until']);
        self::assertNull($result['draft']['scheduled_at']);
        self::assertSame(array_replace($before, ['revision' => $draft['revision'] + 1]), db()->table('pages')->where('id', $id)->first());
        $at = $clock->now()->format('Y-m-d H:i:s');
        self::assertSame('Public body', Page::published($at)->where('slug', 'public-history')->first()?->content);
        self::assertNull(Page::published($at)->where('slug', 'previous-private-slug')->first());
        self::assertSame(4, json_decode($this->call('GET', $history)->getContent(), true)['total']);
        self::assertSame('New private text', json_decode($this->call('GET', $history . '/' . $recent['id'])->getContent(), true)['item']['content']);
    }

    public function testPageHistoryRejectsMissingHistoricalReferencesWithoutChangingTheCurrentEdition(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $this->login('first-admin', $this->firstAdminPassword);
        $category = $this->call('POST', '/admin/publication-categories/create', ['name' => 'Old rubric', 'slug' => 'old-rubric'], $origin);
        self::assertSame(201, $category->getStatusCode(), $category->getContent());
        $rubric = json_decode($category->getContent(), true)['item'];
        $form = ['slug' => 'archived-news', 'title' => 'First version', 'content' => 'First text', 'is_active' => '0'];
        $created = $this->call('POST', '/admin/pages/data', $form, $origin);
        self::assertSame(200, $created->getStatusCode(), $created->getContent());
        $page = json_decode($created->getContent(), true)['page'];
        $edit = '/admin/pages/data/' . $page['id'];
        $history = '/admin/pages/' . $page['id'] . '/history';
        $withRubric = $this->call('POST', $edit, array_replace($form, [
            'revision' => $page['revision'], 'title' => 'With an old rubric', 'publication' => ['kind' => 'news', 'category_ids' => [$rubric['id']]],
        ]), $origin);
        self::assertSame(200, $withRubric->getStatusCode(), $withRubric->getContent());
        $current = $this->call('POST', $edit, array_replace($form, [
            'revision' => json_decode($withRubric->getContent(), true)['page']['revision'],
            'title' => 'Current version', 'content' => 'Current text', 'publication' => ['kind' => 'news'],
        ]), $origin);
        self::assertSame(200, $current->getStatusCode(), $current->getContent());
        $currentPage = json_decode($current->getContent(), true)['page'];
        self::assertSame(200, $this->call('POST', '/admin/publication-categories/' . $rubric['id'] . '/delete', [
            'revision' => $rubric['revision'],
        ], $origin)->getStatusCode());

        $listing = json_decode($this->call('GET', $history)->getContent(), true);
        self::assertSame(3, $listing['total']);
        $before = db()->table('pages')->where('id', $page['id'])->first();
        $body = ['revision' => $currentPage['revision']];
        $failed = $this->call('POST', $history . '/' . $listing['data'][1]['id'] . '/restore', $body, $origin);
        self::assertSame(422, $failed->getStatusCode(), $failed->getContent());
        self::assertArrayHasKey('publication.category_ids', json_decode($failed->getContent(), true)['errors']);
        self::assertSame($before, db()->table('pages')->where('id', $page['id'])->first());
        self::assertSame($listing, json_decode($this->call('GET', $history)->getContent(), true));

        $restored = $this->call('POST', $history . '/' . $listing['data'][2]['id'] . '/restore', $body, $origin);
        self::assertSame(200, $restored->getStatusCode(), $restored->getContent());
        $result = json_decode($restored->getContent(), true);
        self::assertNull($result['draft']);
        self::assertFalse($result['page']['is_active']);
        self::assertNull($result['page']['publication']);
        self::assertSame('First text', $result['page']['content']);
        self::assertSame($currentPage['owner_id'], $result['page']['owner_id']);
        self::assertSame(4, json_decode($this->call('GET', $history)->getContent(), true)['total']);

        $published = $this->call('POST', $edit, array_replace($form, [
            'revision' => $result['page']['revision'], 'is_active' => '1',
        ]), $origin);
        self::assertSame(200, $published->getStatusCode(), $published->getContent());
        $edited = $this->call('POST', $edit, array_replace($form, [
            'revision' => json_decode($published->getContent(), true)['page']['revision'],
            'title' => 'Current draft', 'content' => 'Current private text', 'is_active' => '1',
        ]), $origin);
        self::assertSame(200, $edited->getStatusCode(), $edited->getContent());
        $before = json_decode($edited->getContent(), true);
        self::assertSame('Current private text', $before['draft']['content']);
        $failed = $this->call('POST', $history . '/' . $listing['data'][1]['id'] . '/restore', [
            'revision' => $before['page']['revision'],
        ], $origin);
        self::assertSame(422, $failed->getStatusCode(), $failed->getContent());
        $after = json_decode($this->call('GET', $edit)->getContent(), true);
        self::assertSame($before['page'], $after['page']);
        self::assertSame($before['draft'], $after['draft']);
        self::assertSame(6, json_decode($this->call('GET', $history)->getContent(), true)['total']);
    }

    public function testScheduledDraftPromotionChecksWindowAndCurrentActorAuthority(): void
    {
        $origin = 'https://cms.example.test';
        config(['cms.origin' => $origin]);
        $clock = new FrozenClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->app->getContainer()->instance(ClockInterface::class, $clock);
        $author = $this->user('draft-author');
        $role = $this->role('draft-author-role', ['admin.access', 'pages.update.own']);
        $this->assign($author, $role);
        $this->login('first-admin', $this->firstAdminPassword);
        $fields = ['slug' => 'scheduled-version', 'title' => 'Original', 'content' => 'Original edition', 'is_active' => '1'];
        $created = $this->call('POST', '/admin/pages/data', $fields + ['owner_id' => $author]);
        self::assertSame(200, $created->getStatusCode(), $created->getContent());
        $page = json_decode($created->getContent(), true)['page'];
        $editor = '/admin/pages/data/' . $page['id'];
        $action = '/admin/pages/' . $page['id'] . '/draft/';
        $this->login('draft-author', 'User-test-password');
        $home = db()->table('pages')->where('slug', 'home')->first();
        self::assertSame(403, $this->call('GET', '/admin/pages/data/' . $home['id'])->getStatusCode());

        $next = array_replace($fields, ['title' => 'Scheduled edition', 'revision' => $page['revision']]);
        $response = $this->call('POST', $editor, $next, $origin);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $draft = json_decode($response->getContent(), true)['draft'];
        $future = $clock->advance(new \DateInterval('PT2M'));
        $schedule = ['revision' => $draft['revision'], 'publish_at' => $future->now()->format('Y-m-d\TH:i:s.v\Z')];
        self::assertSame(403, $this->call('POST', $action . 'publish', ['revision' => $draft['revision']], $origin)->getStatusCode());
        self::assertSame(403, $this->call('POST', $action . 'schedule', $schedule, $origin)->getStatusCode());
        db()->table('role_permission')->insert(['role_id' => $role, 'permission' => 'pages.publish.own']);
        $scheduled = $this->call('POST', $action . 'schedule', $schedule, $origin);
        self::assertSame(200, $scheduled->getStatusCode(), $scheduled->getContent());
        self::assertSame('Original', Page::findActiveBySlug('scheduled-version')?->title);

        db()->table('role_permission')->where('role_id', $role)->where('permission', 'pages.publish.own')->delete();
        $this->app->getContainer()->instance(ClockInterface::class, $future);
        $this->app->make(PageManagementController::class)->publishDue();
        $failed = json_decode($this->call('GET', $editor)->getContent(), true);
        self::assertSame('publication_forbidden', $failed['draft']['schedule_error']);
        self::assertNull($failed['draft']['scheduled_at']);
        self::assertSame('Original', $failed['page']['title']);

        db()->table('role_permission')->insert(['role_id' => $role, 'permission' => 'pages.publish.own']);
        $expiry = $future->advance(new \DateInterval('PT3M'));
        $staged = $this->call('POST', $editor, array_replace($next, [
            'revision' => $failed['draft']['revision'], 'active_until' => $expiry->now()->format('Y-m-d\TH:i:s.v\Z'),
        ]), $origin);
        self::assertSame(200, $staged->getStatusCode(), $staged->getContent());
        $draft = json_decode($staged->getContent(), true)['draft'];
        $late = $expiry->advance(new \DateInterval('PT1M'));
        $invalid = $this->call('POST', $action . 'schedule', [
            'revision' => $draft['revision'], 'publish_at' => $late->now()->format('Y-m-d\TH:i:s.v\Z'),
        ], $origin);
        self::assertSame(422, $invalid->getStatusCode(), $invalid->getContent());
        self::assertArrayHasKey('publish_at', json_decode($invalid->getContent(), true)['errors']);
        $due = $future->advance(new \DateInterval('PT1M'));
        $scheduled = $this->call('POST', $action . 'schedule', [
            'revision' => $draft['revision'], 'publish_at' => $due->now()->format('Y-m-d\TH:i:s.v\Z'),
        ], $origin);
        self::assertSame(200, $scheduled->getStatusCode(), $scheduled->getContent());
        $this->app->getContainer()->instance(ClockInterface::class, $late);
        $this->app->make(PageManagementController::class)->publishDue();
        $closed = json_decode($this->call('GET', $editor)->getContent(), true);
        self::assertSame('publication_window_closed', $closed['draft']['schedule_error']);
        self::assertSame('Original', $closed['page']['title']);

        $staged = $this->call('POST', $editor, array_replace($next, ['revision' => $closed['draft']['revision']]), $origin);
        self::assertSame(200, $staged->getStatusCode(), $staged->getContent());
        $draft = json_decode($staged->getContent(), true)['draft'];
        $final = $late->advance(new \DateInterval('PT1M'));
        $scheduled = $this->call('POST', $action . 'schedule', [
            'revision' => $draft['revision'], 'publish_at' => $final->now()->format('Y-m-d\TH:i:s.v\Z'),
        ], $origin);
        self::assertSame(200, $scheduled->getStatusCode(), $scheduled->getContent());
        $this->app->getContainer()->instance(ClockInterface::class, $final);
        $schedule = $this->app->make(Schedule::class);
        require dirname(__DIR__, 2) . '/app/Modules/AdminPages/schedule.php';
        $scheduleResults = $schedule->runDue($final->now());
        self::assertSame('succeeded', $scheduleResults[0]->status(), $scheduleResults[0]->exception()?->getMessage() ?? '');
        $live = Page::published()->where('pages.slug', 'scheduled-version')->first();
        self::assertInstanceOf(Page::class, $live);
        self::assertSame('Scheduled edition', $live->title);
        self::assertSame($author, $live->owner_id);
        $after = json_decode($this->call('GET', $editor)->getContent(), true);
        self::assertNull($after['draft']);
    }

    public function testResetRevokesExistingSessionAndRememberCredentials(): void
    {
        $target = $this->user('reset-user');
        $this->assign($target, $this->role('reset-reader', ['admin.access', 'pages.view']));
        $account = db()->table('users')->where('id', $target);
        $credentials = $this->app->make(AccountCredentials::class);
        $unverified = $credentials->issueReset('reset-user@example.test', 3600);
        self::assertNull($unverified);
        $account->update(['email_verified_at' => gmdate('Y-m-d H:i:s')]);
        db()->table('users')->where('id', $this->root)->update(['email_verified_at' => gmdate('Y-m-d H:i:s')]);
        self::assertNull($credentials->issueReset('first@example.test', 3600));

        $this->login('reset-user', 'User-test-password', true);
        $previousSession = session();
        self::assertNotNull($account->first()['remember_expires_at']);
        $first = $credentials->issueReset('reset-user@example.test', 3600);
        $last = $credentials->issueReset('reset-user@example.test', 3600);
        self::assertNotNull($first);
        self::assertNotNull($last);
        self::assertNull($this->app->make(PasswordResetTokenService::class)->validRecord($first['token']));
        config([
            'cms.password_reset_enabled' => true,
            'cms.origin' => 'https://cms.example.test',
            'cms.password_reset_origin' => 'https://cms.example.test',
            'mail.default' => 'smtp',
            'mail.from.address' => 'noreply@example.test',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.dsn' => 'smtps://smtp.example.test',
        ]);
        Session::start('array');
        $this->app->getContainer()->instance('session', Session::store());
        $page = $this->app->handle(new Request('GET', '/admin/reset-password', ['token' => $last['token']]));
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('"screen":"reset-password"', $page->getContent());

        db()->statement("CREATE TRIGGER reject_reset_audit BEFORE INSERT ON access_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test audit failure'");
        $failed = false;
        try {
            $credentials->recoverOrdinary($last['token'], 'Replacement-password');
        } catch (\Codemonster\Database\Exceptions\QueryException) {
            $failed = true;
        } finally {
            db()->statement('DROP TRIGGER reject_reset_audit');
        }
        self::assertTrue($failed);
        self::assertSame(1, (int) $account->first()['auth_version']);
        self::assertNotNull($account->first()['remember_token']);
        self::assertNotNull($this->app->make(PasswordResetTokenService::class)->validRecord($last['token']));

        $credentials->recoverOrdinary($last['token'], 'Replacement-password');
        self::assertNull($account->first()['remember_token']);
        self::assertSame(2, (int) $account->first()['auth_version']);
        self::assertNull($this->app->make(PasswordResetTokenService::class)->validRecord($last['token']));
        self::assertSame(1, db()->table('access_audit')->where('action', 'user.password_reset')->count());
        $this->app->getContainer()->instance('session', $previousSession);
        self::assertSame(401, $this->call('GET', '/admin/pages/data')->getStatusCode());
        $this->login('reset-user', 'Replacement-password');
    }

    public function testRememberRotatesAndPreservesPasswordDeadline(): void
    {
        $target = $this->user('remember-user');
        $this->assign($target, $this->role('remember-reader', ['admin.access', 'pages.view']));
        $this->login('remember-user', 'User-test-password');
        $identity = $this->app->make(\Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface::class)->current();
        self::assertNotNull($identity);
        $remember = $this->app->make(\Codemonster\Cms\Modules\Auth\Services\RememberMeService::class);
        $token = $remember->issue($identity, time() + 3600, 86400);
        self::assertNotNull($token);
        $replaced = $remember->consume($token);
        self::assertNotNull($replaced);
        self::assertNull($remember->consume($token));
        $again = $remember->consume($replaced['value']);
        self::assertNotNull($again);
        self::assertSame($replaced['auth_until'], $again['auth_until']);
        self::assertSame($replaced['expires'], $again['expires']);

        db()->table('users')->where('id', $target)->update(['remember_auth_until' => time() - 1]);
        self::assertNull($remember->consume($again['value']));
        $beforeVersionChange = $remember->issue($identity, time() + 3600, 86400);
        self::assertNotNull($beforeVersionChange);
        db()->table('users')->where('id', $target)->update(['auth_version' => $identity->authVersion + 1]);
        self::assertNull($remember->consume($beforeVersionChange));
        $this->login('first-admin', $this->firstAdminPassword, true);
        self::assertNull(db()->table('users')->where('id', $this->root)->first()['remember_token']);
    }

    public function testAuthThrottleIsSharedAcrossSessionsAndFailsClosed(): void
    {
        for ($attempt = 0; $attempt < 6; ++$attempt) {
            Session::start('array');
            $this->app->getContainer()->instance('session', Session::store());
            $response = $this->call('POST', '/admin/login', ['login' => 'unknown-user', 'password' => 'wrong-password']);
            self::assertSame($attempt < 5 ? 401 : 429, $response->getStatusCode());
        }
        self::assertNotEmpty($response->getHeader('Retry-After'));

        db()->statement('RENAME TABLE cms_auth_throttle TO cms_auth_throttle_offline');
        try {
            $response = $this->call('POST', '/admin/login', ['login' => 'unknown-other', 'password' => 'wrong-password']);
            self::assertSame(503, $response->getStatusCode());
        } finally {
            db()->statement('RENAME TABLE cms_auth_throttle_offline TO cms_auth_throttle');
        }
    }

    public function testModulePermissionsRequireTheAdmittedVersionAndExplicitRestoration(): void
    {
        $core = $this->app->make(ModuleManager::class);
        $digest = str_repeat('a', 64);
        $extension = new ModuleDefinition('Example', '1.2.0', $this->directory, metadata: [
            'permissions' => [
                ['code' => 'example.read', 'name' => 'Example reader', 'category' => 'Test', 'delegation' => 'delegable'],
                ['code' => 'example.manage', 'name' => 'Example manager', 'category' => 'Test'],
            ],
        ], digest: $digest);
        (new \ReflectionProperty(ModuleManager::class, 'verified'))->setValue($core, [$digest => $extension]);
        $active = new \ReflectionProperty(ModuleManager::class, 'modules');
        $system = $core->definitions();
        db()->table('module_installations')->insert([
            'name' => 'Example', 'installed_version' => '1.1.0', 'artifact_digest' => $digest,
            'is_enabled' => 1, 'installed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $catalog = $this->app->make(PermissionRegistry::class);
        self::assertFalse($catalog->hasAdmittedVersion('Example'));
        self::assertFalse($catalog->has('example.read'));

        db()->table('module_installations')->where('name', 'Example')->update(['installed_version' => '1.2.0']);
        $active->setValue($core, $system + ['Example' => $extension]);
        $catalog->refresh();
        self::assertTrue($catalog->hasAdmittedVersion('Example'));
        self::assertTrue($catalog->isDelegable('example.read'));
        self::assertFalse($catalog->isDelegable('example.manage'));

        $role = $this->role('example-reader', ['example.read']);
        $this->login('first-admin', $this->firstAdminPassword);
        $csrf = $this->app->make(\Codemonster\Security\Csrf\CsrfTokenManager::class)->token();
        self::assertSame(200, $this->call('POST', '/admin/confirm-password', ['_token' => $csrf, 'password' => $this->firstAdminPassword])->getStatusCode());
        $identity = $this->app->make(\Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface::class)->current(true);
        $administration = $this->app->make(\Codemonster\Cms\Modules\Auth\Services\AccessAdministration::class);
        $registry = $this->app->make(\Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry::class);
        $administration->changeModuleState($identity, 'Example', 'disable', false, fn () => $registry->disable('Example'));
        $active->setValue($core, $system);
        self::assertFalse($catalog->has('example.read'));
        self::assertTrue(db()->table('role_permission')->where('role_id', $role)->exists());
        try {
            $administration->changeModuleState($identity, 'Example', 'enable', false, fn () => $registry->enable('Example'));
            self::fail('Retained grants require explicit restoration.');
        } catch (\Codemonster\Annabel\Http\Exceptions\HttpException $failure) {
            self::assertSame(409, $failure->getStatusCode());
        }
        $administration->changeModuleState($identity, 'Example', 'enable', true, fn () => $registry->enable('Example'));
        $active->setValue($core, $system + ['Example' => $extension]);
        self::assertTrue($catalog->has('example.read'));
        $administration->changeModuleState($identity, 'Example', 'disable', false, fn () => $registry->disable('Example'));
        $active->setValue($core, $system);
        $administration->changeModuleState($identity, 'Example', 'uninstall', false, fn () => $registry->uninstall('Example'));
        self::assertFalse(db()->table('role_permission')->where('role_id', $role)->exists());
        self::assertFalse($catalog->has('example.read'));
    }

    public function testSchemaPreparationRollsBackPendingClaimsAndGrantsWhenAuditFails(): void
    {
        $core = $this->app->make(ModuleManager::class);
        $source = str_repeat('a', 64);
        $digest = str_repeat('b', 64);
        $target = new ModuleDefinition('Example', '1.2.0', $this->directory, metadata: [
            'permissions' => [
                ['code' => 'example.read', 'name' => 'Example reader', 'category' => 'Test', 'delegation' => 'delegable'],
            ],
        ], digest: $digest);
        (new \ReflectionProperty(ModuleManager::class, 'verified'))->setValue($core, [$digest => $target]);
        db()->table('module_installations')->insert([
            'name' => 'Example', 'installed_version' => '1.1.0', 'artifact_digest' => $source,
            'is_enabled' => 1, 'installed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $role = $this->role('example-schema-reader', ['example.read']);
        $this->login('first-admin', $this->firstAdminPassword);
        $identity = $this->app->make(\Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface::class)->current(true);
        $administration = $this->app->make(\Codemonster\Cms\Modules\Auth\Services\AccessAdministration::class);
        $registry = $this->app->make(\Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry::class);
        config(['cms.module_schema_maintenance' => true]);
        $before = db()->table('access_audit')->count();
        $prepare = function () use ($registry, $digest): void {
            self::assertTrue(db()->getPdo()->inTransaction());
            $registry->beginTransition('Example', $digest, 'update');
            db()->table('module_migration_owners')->insert([
                'migration' => 'lifecycle_fixture_change', 'module' => 'Example', 'digest' => $digest,
            ]);
        };

        db()->statement("CREATE TRIGGER lifecycle_test_abort_audit BEFORE INSERT ON access_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture stop'");
        $failure = null;
        try {
            $administration->authorizeModuleSchemaChange($identity, $target, 'update', db(), $prepare);
        } catch (\Throwable $caught) {
            $failure = $caught;
        } finally {
            db()->statement('DROP TRIGGER lifecycle_test_abort_audit');
        }
        self::assertNotNull($failure);
        self::assertSame($before, db()->table('access_audit')->count());
        self::assertTrue(db()->table('role_permission')->where('role_id', $role)->exists());
        self::assertFalse(db()->table('module_migration_owners')->where('migration', 'lifecycle_fixture_change')->exists());
        self::assertTrue($registry->snapshot()['Example']['is_enabled']);

        $administration->authorizeModuleSchemaChange($identity, $target, 'update', db(), $prepare);
        self::assertSame($before + 1, db()->table('access_audit')->count());
        self::assertFalse(db()->table('role_permission')->where('role_id', $role)->exists());
        self::assertTrue(db()->table('module_migration_owners')->where('migration', 'lifecycle_fixture_change')->exists());
        self::assertSame($digest, $registry->snapshot(allowPending: true)['Example']['pending_digest']);
    }

    public function testConcurrentAdministratorsCannotRemoveEachOther(): void
    {
        $second = $this->user('second-admin');
        $this->assign($second, $this->systemRole);
        $before = db()->table('access_audit')->count();

        $this->server->exec('USE ' . $this->database);
        $this->server->beginTransaction();
        $this->server->query('SELECT id FROM roles WHERE id = ' . $this->systemRole . ' FOR UPDATE');
        $workers = [];
        try {
            $workers[] = $this->worker('first-admin', $this->firstAdminPassword, $second);
            $workers[] = $this->worker('second-admin', 'User-test-password', $this->root);
            $ids = [];
            foreach ($workers as [, $pipe]) {
                stream_set_timeout($pipe, 10);
                $ready = fgets($pipe);
                self::assertIsString($ready);
                self::assertMatchesRegularExpression('/^mysql:[0-9]+$/', trim($ready));
                $ids[] = (int) substr($ready, 6);
            }
            self::assertCount(2, array_unique($ids));

            $deadline = microtime(true) + 5;
            do {
                $rows = $this->server->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC);
                $waiting = array_filter($rows, fn (array $row): bool => in_array((int) $row['Id'], $ids, true)
                    && str_contains((string) $row['Info'], 'FOR UPDATE'));
                if (count($waiting) === 2) {
                    break;
                }
                usleep(20_000);
            } while (microtime(true) < $deadline);
            self::assertCount(2, $waiting, 'Both database connections must wait at the serialization row.');
            $this->server->commit();

            $codes = [];
            foreach ($workers as [, $pipe]) {
                $result = fgets($pipe);
                self::assertIsString($result);
                $codes[] = (int) trim($result);
            }
            sort($codes);
            self::assertSame([200, 401], $codes);
            self::assertSame(1, db()->table('role_user')->where('role_id', $this->systemRole)->count());
            self::assertSame($before + 1, db()->table('access_audit')->count());
        } finally {
            if ($this->server->inTransaction()) {
                $this->server->rollBack();
            }
            foreach ($workers as [$process, $pipe]) {
                fclose($pipe);
                proc_close($process);
            }
        }
    }

    /** @return array{resource,resource} */
    private function worker(string $username, string $password, int $target): array
    {
        $script = <<<'WORKER'
            foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
                $value = getenv('S1_WORKER_' . $key);
                $_ENV[$key] = $value === false ? '' : $value;
            }
            $_ENV['DB_DATABASE'] = $argv[5];
            $app = require 'bootstrap/app.php';
            $app->getContainer()->instance(
                \Codemonster\Cms\Support\Installation\InstallationState::class,
                new \Codemonster\Cms\Support\Installation\InstallationState($argv[1]),
            );
            $send = static function (string $uri, array $body) use ($app) {
                $body['_token'] = $app->make(\Codemonster\Security\Csrf\CsrfTokenManager::class)->token();
                return $app->handle(new \Codemonster\Http\Request('POST', $uri, [], $body, ['Accept' => 'application/json']));
            };
            try {
                $connection = db()->selectOne('SELECT DATABASE() AS schema_name, CONNECTION_ID() AS id');
                if ($connection['schema_name'] !== $argv[5]) {
                    fwrite(STDOUT, 'schema mismatch' . PHP_EOL);
                    exit(1);
                }
                $available = $app->make(\Codemonster\Cms\Modules\Auth\Services\AccessTransaction::class)->hasPermanentAdministrator();
            } catch (Throwable $error) {
                fwrite(STDOUT, 'connection: ' . $error->getMessage() . PHP_EOL);
                exit(1);
            }
            if (!$available) {
                fwrite(STDOUT, 'no usable administrator' . PHP_EOL);
                exit(1);
            }
            $login = $send('/admin/login', ['login' => $argv[2], 'password' => $argv[3]]);
            if ($login->getStatusCode() !== 200) {
                fwrite(STDOUT, 'login:' . $login->getStatusCode() . ' ' . trim(preg_replace('/\s+/', ' ', strip_tags($login->getContent()))) . PHP_EOL);
                exit(1);
            }
            fwrite(STDOUT, 'mysql:' . $connection['id'] . PHP_EOL);
            $response = $send('/admin/users/data/' . $argv[4] . '/superadministrator', [
                'access_revision' => '1',
                'grant' => '0',
            ]);
            fwrite(STDOUT, (string) $response->getStatusCode() . PHP_EOL);
            WORKER;
        $environment = getenv();
        foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
            $environment['S1_WORKER_' . $key] = $_ENV[$key];
        }
        $environment['SESSION_DRIVER'] = 'array';
        $process = proc_open(
            [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'pdo_mysql.default_socket=' . ini_get('pdo_mysql.default_socket'), '-r', $script, $this->directory . '/installed.json', $username, $password, (string) $target, $this->database],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->directory . '/worker.log', 'a']],
            $pipes,
            dirname(__DIR__, 2),
            $environment,
        );
        if ($process === false) {
            self::fail('Unable to start the concurrent request.');
        }

        return [$process, $pipes[1]];
    }

    /** @param list<string> $permissions */
    private function role(string $code, array $permissions): int
    {
        $id = (int) db()->table('roles')->insertGetId(['name' => $code, 'code' => $code, 'sort_order' => 0]);
        foreach ($permissions as $permission) {
            db()->table('role_permission')->insert(['role_id' => $id, 'permission' => $permission]);
        }

        return $id;
    }

    private function user(string $username): int
    {
        return (int) db()->table('users')->insertGetId([
            'username' => $username,
            'email' => $username . '@example.test',
            'password' => password_hash('User-test-password', PASSWORD_DEFAULT),
        ]);
    }

    private function assign(int $user, int $role): void
    {
        db()->table('role_user')->insert(['user_id' => $user, 'role_id' => $role]);
    }

    private function login(string $name, string $password, bool $remember = false): Response
    {
        Session::start('array');
        $this->app->getContainer()->instance('session', Session::store());
        $response = $this->call('POST', '/admin/login', ['login' => $name, 'password' => $password, 'remember' => $remember ? '1' : '0']);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());

        return $response;
    }

    /** @param array<string,mixed> $body */
    private function call(string $method, string $path, array $body = [], ?string $origin = null): Response
    {
        if ($method === 'POST') {
            $body['_token'] = $this->app->make(CsrfTokenManager::class)->token();
        }

        $headers = ['Accept' => 'application/json'];
        if ($origin !== null) {
            $headers['Origin'] = $origin;
        }

        return $this->app->handle(new Request($method, $path, [], $body, $headers));
    }

    /** @return array<string,string> */
    private function userFields(string $username, ?string $email = null): array
    {
        return ['username' => $username, 'email' => $email ?? $username . '@example.test', 'is_active' => '1', 'access_revision' => '1'];
    }

    /** @return array<string,string> */
    private function roleFields(string $code): array
    {
        return ['name' => $code, 'code' => $code, 'is_active' => '1', 'sort_order' => '0', 'access_revision' => '1'];
    }
}
