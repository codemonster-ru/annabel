<?php

namespace Codemonster\Annabel\Tests\Providers;

use Codemonster\Annabel\Application;
use Codemonster\Annabel\Http\Kernel;
use Codemonster\Annabel\Providers\CoreServiceProvider;
use Codemonster\Annabel\Providers\SecurityServiceProvider;
use Codemonster\Annabel\Publishing\PublishRegistry;
use Codemonster\Config\Config;
use Codemonster\DateTime\FrozenClock;
use Codemonster\Http\Request;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Codemonster\Security\Csrf\VerifyCsrfToken;
use Codemonster\Security\RateLimiting\Contracts\RateLimiterInterface;
use Codemonster\Security\RateLimiting\Storage\ThrottleStorageInterface;
use Codemonster\Security\RateLimiting\ThrottleRequests;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

class SecurityServiceProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::reset();
        Application::resetInstance();
    }

    public function test_security_services_are_registered_and_middleware_is_added(): void
    {
        Application::resetInstance();

        $app = new Application(__DIR__ . '/../../');

        $container = $app->getContainer();

        $this->assertTrue($container->has(CsrfTokenManager::class));
        $this->assertTrue($container->has(VerifyCsrfToken::class));
        $this->assertTrue($container->has(RateLimiterInterface::class));
        $this->assertTrue($container->has(ThrottleRequests::class));
        $aliases = $app->getKernel()->getMiddlewareAliases();
        $this->assertSame([
            'csrf' => VerifyCsrfToken::class,
            'throttle' => ThrottleRequests::class,
        ], array_intersect_key($aliases, array_flip(['csrf', 'throttle'])));
        $this->assertSame([
            'web' => ['csrf'],
            'api' => ['throttle'],
        ], array_intersect_key($app->getKernel()->getMiddlewareGroups(), array_flip(['web', 'api'])));

        $reflection = new \ReflectionClass(Kernel::class);
        $property = $reflection->getProperty('middleware');
        $property->setAccessible(true);

        $this->assertNotEmpty($property->getValue($app->getKernel()));
    }

    public function test_csrf_requires_a_token_independently_of_json_headers_by_default(): void
    {
        Application::resetInstance();
        Config::reset();

        $app = new Application(__DIR__ . '/../../');
        $kernel = $app->getKernel();
        $kernel->getRouter()->post('/submit', fn () => 'ok');
        $kernel->getRouter()->post('/api/submit', fn () => 'ok');

        $token = $app->make(CsrfTokenManager::class)->token();

        foreach ([[], ['Accept' => 'application/json'], ['Content-Type' => 'application/json']] as $headers) {
            $rejected = $kernel->handle(new Request('POST', '/submit', headers: $headers));
            $this->assertSame(419, $rejected->getStatusCode());

            $accepted = $kernel->handle(new Request('POST', '/submit', headers: $headers + ['X-CSRF-TOKEN' => $token]));
            $this->assertSame(200, $accepted->getStatusCode());
        }

        $stateless = $kernel->handle(new Request('POST', '/api/submit', headers: ['Accept' => 'application/json']));
        $this->assertSame(200, $stateless->getStatusCode());
    }

    public function test_csrf_provider_defaults_to_verifying_json_and_honors_an_explicit_override(): void
    {
        Application::resetInstance();
        Config::reset();

        $app = new Application(__DIR__ . '/../../');
        $kernel = $app->getKernel();
        $kernel->getRouter()->post('/submit', fn () => 'ok');
        $request = new Request('POST', '/submit', headers: ['Accept' => 'application/json']);

        config(['security.csrf' => []]);
        $this->assertSame(419, $kernel->handle($request)->getStatusCode());

        config(['security.csrf.verify_json' => false]);
        $this->assertSame(200, $kernel->handle($request)->getStatusCode());
    }

    public function test_csrf_configuration_reads_boolean_values_from_the_environment(): void
    {
        Application::resetInstance();
        Config::reset();

        $app = new Application(__DIR__ . '/../../');
        $kernel = $app->getKernel();
        $kernel->getRouter()->post('/submit', fn () => 'ok');
        $request = new Request('POST', '/submit', headers: ['Accept' => 'application/json']);

        $key = 'SECURITY_CSRF_VERIFY_JSON';
        $environment = $_ENV;
        $server = $_SERVER;
        $original = getenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        try {
            foreach (['false' => 200, 'true' => 419, 'invalid' => 419] as $setting => $status) {
                putenv($key . '=' . $setting);
                $config = require __DIR__ . '/../../config/security.php';
                $this->assertIsArray($config);
                config(['security.csrf' => $config['csrf']]);

                $this->assertSame($status, $kernel->handle($request)->getStatusCode(), $setting);
            }
        } finally {
            putenv($original === false ? $key : $key . '=' . $original);
            $_ENV = $environment;
            $_SERVER = $server;
        }
    }

    public function test_security_config_is_publishable(): void
    {
        Application::resetInstance();

        $app = new Application(__DIR__ . '/../../');
        $provider = new SecurityServiceProvider($app);

        $provider->register();

        /** @var PublishRegistry $registry */
        $registry = $app->make(PublishRegistry::class);
        $resources = $registry->matching(SecurityServiceProvider::class, 'security');

        $this->assertCount(1, $resources);
        $this->assertSame($app->getBasePath() . '/config/security.php', $resources[0]['destination']);
        $this->assertFileExists($resources[0]['source']);
    }

    public function test_route_throttle_alias_can_use_login_preset(): void
    {
        Application::resetInstance();
        Config::reset();

        $app = new Application(__DIR__ . '/../../', null, false);
        $core = new CoreServiceProvider($app);
        $core->register();

        config([
            'security.csrf.enabled' => false,
            'security.throttle.enabled' => true,
            'security.throttle.add_to_kernel' => false,
            'security.throttle.presets' => [
                'login' => [
                    'max_attempts' => 1,
                    'decay_seconds' => 60,
                ],
            ],
        ]);
        $app->bootstrap();

        $app->getKernel()->getRouter()->post('/login', fn () => 'ok')->middleware('throttle:login');

        $request = new Request('POST', '/login', [], ['email' => 'user@example.com'], [], '', [
            'REMOTE_ADDR' => '203.0.113.10',
        ]);

        $this->assertSame(200, $app->getKernel()->handle($request)->getStatusCode());
        $this->assertSame(429, $app->getKernel()->handle($request)->getStatusCode());
    }

    public function test_rate_limiter_uses_the_registered_clock(): void
    {
        Application::resetInstance();

        $app = new Application(__DIR__ . '/../../', null, false);
        (new CoreServiceProvider($app))->register();
        $clock = new FrozenClock(new \DateTimeImmutable('2026-06-09 10:15:00 UTC'));
        $app->getContainer()->instance(ClockInterface::class, $clock);
        (new SecurityServiceProvider($app))->register();
        $limiter = $app->make(RateLimiterInterface::class);
        $limiter->hit('clock-test', 60);
        $record = $app->make(ThrottleStorageInterface::class)->get('clock-test');

        $this->assertNotNull($record);
        $this->assertSame($clock->now()->getTimestamp() + 60, $record['expires_at']);
    }
}
