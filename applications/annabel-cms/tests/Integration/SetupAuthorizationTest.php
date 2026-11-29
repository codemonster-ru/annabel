<?php

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\PrivateFile;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Codemonster\Session\Session;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SetupAuthorizationTest extends TestCase
{
    private const ORIGIN = 'https://setup.example.test';
    private string $directory;
    private Application $app;
    private int $now = 1_800_000_000;
    private string $token;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/annabel-auth-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        self::assertTrue(mkdir($this->directory . '/sessions', 0700));
        $_ENV['APP_DEBUG'] = 'false';
        $_ENV['SESSION_DRIVER'] = 'file';
        $_ENV['SESSION_PATH'] = $this->directory . '/sessions';
        $_ENV['SESSION_COOKIE_SECURE'] = 'true';
        $_ENV['SESSION_ENCRYPTION_KEY'] = base64_encode(random_bytes(32));
        $_ENV['CMS_SETUP_ORIGIN'] = self::ORIGIN;
        $_ENV['DB_HOST'] = '127.0.0.1';
        $_ENV['DB_PORT'] = '3306';
        $_ENV['DB_DATABASE'] = 'setup_test';
        $cmsSetup = true;
        $this->app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $this->app->getContainer()->instance(InstallationState::class, new InstallationState($this->directory . '/installed.json'));
        $this->app->getContainer()->instance(ClockInterface::class, new class ($this->now) implements ClockInterface {
            public function __construct(private int &$time)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@' . $this->time);
            }
        });
        $this->token = bin2hex(random_bytes(32));
    }

    protected function tearDown(): void
    {
        Session::destroy();
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testSystemOnlyBootstrapDoesNotReadModuleRegistry(): void
    {
        Application::resetInstance();
        $app = new Application(dirname(__DIR__, 2));
        $registry = $this->createMock(ModuleInstallationRegistry::class);
        $registry->expects(self::never())->method('states');
        $registry->expects(self::never())->method('records');
        $app->getContainer()->instance(ModuleInstallationRegistry::class, $registry);

        (new ModuleManager($app))->bootAll(systemOnly: true);
    }

    public function testClosedByDefaultAndRejectsUnauthenticatedRequests(): void
    {
        self::assertSame(404, $this->call('GET', '/setup')->getStatusCode());
        $this->issue();
        self::assertSame(200, $this->call('GET', '/setup')->getStatusCode());
        self::assertSame(401, $this->call('GET', '/setup/requirements')->getStatusCode());
        self::assertSame(401, $this->call('POST', '/setup/database', ['db_username' => 'fixture', 'db_password' => bin2hex(random_bytes(24))])->getStatusCode());
        self::assertSame(401, $this->call('POST', '/setup', ['license_accepted' => true])->getStatusCode());
    }

    public function testAuthorizationChecksCsrfOriginExpiryAndReplay(): void
    {
        $this->issue();
        self::assertSame(403, $this->call('POST', '/setup/authorize', ['token' => $this->token], origin: 'https://another.example.test')->getStatusCode());
        self::assertContains($this->call('POST', '/setup/authorize', ['token' => $this->token], csrf: 'invalid')->getStatusCode(), [403, 419]);
        $this->now += 3601;
        self::assertSame(403, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
        $this->issue(generation: 2);
        $redeemed = $this->call('POST', '/setup/authorize', ['token' => $this->token]);
        self::assertSame(200, $redeemed->getStatusCode());
        self::assertStringNotContainsString($this->token, $redeemed->getContent());

        $password = bin2hex(random_bytes(24));
        $invalid = $this->call('POST', '/setup/database', ['db_host' => 'different.example.test', 'db_password' => $password]);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringNotContainsString($password, $invalid->getContent());
        Session::invalidate();
        self::assertSame(403, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
    }

    public function testSessionExpiresAndPermissionRemovalRevokesAccess(): void
    {
        $this->issue();
        self::assertSame(200, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
        self::assertSame(200, $this->call('GET', '/setup/status')->getStatusCode());
        $this->now += 900;
        self::assertSame(401, $this->call('GET', '/setup/status')->getStatusCode());

        $this->issue(generation: 2);
        self::assertSame(200, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
        $this->issue(generation: 3);
        self::assertSame(401, $this->call('GET', '/setup/status')->getStatusCode());
        self::assertSame(200, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
        self::assertTrue(unlink($this->directory . '/authorization.json'));
        self::assertSame(404, $this->call('GET', '/setup/status')->getStatusCode());
    }

    public function testRateLimitIsSharedAcrossSessions(): void
    {
        $this->issue();
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            Session::invalidate();
            self::assertSame(403, $this->call('POST', '/setup/authorize', ['token' => str_repeat('0', 64)])->getStatusCode());
        }
        Session::invalidate();
        self::assertSame(429, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
        $this->now += 60;
        self::assertSame(200, $this->call('POST', '/setup/authorize', ['token' => $this->token])->getStatusCode());
    }

    private function issue(int $generation = 1): void
    {
        PrivateFile::write($this->directory . '/authorization.json', [
            'version' => 1, 'purpose' => 'fresh', 'generation' => $generation,
            'target' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'setup_test'],
            'issued_at' => $this->now, 'expires_at' => $this->now + 3600,
            'token_hash' => hash('sha256', $this->token),
        ]);
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, string $path, array $body = [], ?string $csrf = null, string $origin = self::ORIGIN): Response
    {
        return $this->app->handle(new Request(
            $method,
            $path,
            body: $body,
            headers: ['Accept' => 'application/json', 'Origin' => $origin, 'X-CSRF-TOKEN' => $csrf ?? $this->app->make(CsrfTokenManager::class)->token()],
            server: ['HTTPS' => 'on', 'HTTP_HOST' => 'setup.example.test', 'REMOTE_ADDR' => '127.0.0.1'],
        ));
    }
}
