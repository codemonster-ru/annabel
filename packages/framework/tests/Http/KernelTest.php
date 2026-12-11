<?php

namespace Codemonster\Annabel\Tests\Http;

use Codemonster\Annabel\Application;
use Codemonster\Annabel\Container;
use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Annabel\Http\Exceptions\MethodNotAllowedHttpException;
use Codemonster\Annabel\Http\Kernel;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Errors\Contracts\ExceptionHandlerInterface;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Router\Router;
use Codemonster\Session\Store;
use Codemonster\Validation\ValidationException;
use Codemonster\Validation\ValidationResult;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

class TestMiddlewareA
{
    public function handle(Request $req, callable $next, ?string $role = null): mixed
    {
        $out = $next($req);

        return 'A(' . (is_scalar($out) ? (string) $out : '') . ')';
    }
}

class TestMiddlewareB
{
    public function handle(Request $req, callable $next, ?string $role = null): mixed
    {
        $out = $next($req);

        return 'B(' . (is_scalar($out) ? (string) $out : '') . ')';
    }
}

class TestMiddlewareRole
{
    public function handle(Request $req, callable $next, ?string $role = null): mixed
    {
        $out = $next($req);

        return $role . ':' . (is_scalar($out) ? (string) $out : '');
    }
}

class TestMissingController
{
}

class TestPsrMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-PSR-15', 'yes');
    }
}

class TestArrayLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = compact('level', 'message', 'context');
    }
}

class TestValidatingController
{
    use \Codemonster\Annabel\Http\ValidatesRequests;

    /** @return array<string, mixed> */
    public function store(Request $request): array
    {
        return $this->validate($request, [
            'email' => 'required|email',
        ]);
    }
}

class TestRouteParameterController
{
    public function show(Request $request, string $id): string
    {
        return $request->method() . ':' . $id;
    }
}

class TestPublicServerError extends HttpException
{
}

class TestUnlistedServerError extends TestPublicServerError
{
}

class KernelTest extends TestCase
{
    public function test_kernel_dispatches_route(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/hello', fn () => 'world');
        $app = new Application(__DIR__ . '/..');

        $kernel = new Kernel($app, $router);
        $req = new Request('GET', '/hello');
        $res = $kernel->handle($req);

        $this->assertInstanceOf(Response::class, $res);
        $this->assertEquals('world', $res->getContent());
    }

    public function test_kernel_passes_route_parameters_to_closures(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/users/{id}', fn (Request $request, string $id) => $request->method() . ':' . $id);
        $app = new Application(__DIR__ . '/..');

        $kernel = new Kernel($app, $router);
        $res = $kernel->handle(new Request('GET', '/users/42'));

        $this->assertEquals('GET:42', $res->getContent());
    }

    public function test_kernel_passes_route_parameters_to_controllers(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/users/{id}', [TestRouteParameterController::class, 'show']);
        $app = new Application(__DIR__ . '/..');

        $kernel = new Kernel($app, $router);
        $res = $kernel->handle(new Request('GET', '/users/42'));

        $this->assertEquals('GET:42', $res->getContent());
    }

    public function test_kernel_returns_404(): void
    {
        Application::resetInstance();

        $router = new Router();
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('GET', '/not-found'));

        $this->assertEquals(404, $res->getStatusCode());
    }

    public function test_kernel_runs_multiple_middleware_from_single_call(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/hello', fn () => 'world')->middleware(TestMiddlewareA::class, TestMiddlewareB::class);
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('GET', '/hello'));

        $this->assertEquals('A(B(world))', $res->getContent());
    }

    public function test_kernel_treats_class_and_role_as_single_middleware(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/hello', fn () => 'world')->middleware([TestMiddlewareRole::class, 'admin']);
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('GET', '/hello'));

        $this->assertEquals('admin:world', $res->getContent());
    }

    public function test_kernel_resolves_middleware_aliases_with_arguments(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/hello', fn () => 'world')->middleware('role:admin');
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);
        $kernel->aliasMiddleware('role', TestMiddlewareRole::class);

        $res = $kernel->handle(new Request('GET', '/hello'));

        $this->assertEquals('admin:world', $res->getContent());
    }

    public function test_kernel_resolves_middleware_groups(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/hello', fn () => 'world')->middleware('web');
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);
        $kernel->middlewareGroup('web', [
            TestMiddlewareA::class,
            [TestMiddlewareRole::class, 'member'],
        ]);

        $res = $kernel->handle(new Request('GET', '/hello'));

        $this->assertEquals('A(member:world)', $res->getContent());
    }

    public function test_kernel_handles_missing_controller_method(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/missing', [TestMissingController::class, 'missing']);
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('GET', '/missing'));

        $this->assertEquals(500, $res->getStatusCode());
    }

    public function test_kernel_runs_psr15_middleware(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->get('/hello', fn () => 'world')->middleware(TestPsrMiddleware::class);
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('GET', '/hello'));

        $this->assertEquals('world', $res->getContent());
        $this->assertSame(['yes'], $res->getHeader('X-PSR-15'));
    }

    public function test_kernel_reports_exceptions_to_psr_logger(): void
    {
        Application::resetInstance();

        $logger = new TestArrayLogger();
        $router = new Router();
        $error = new QueryException(
            'Private database diagnostic',
            'SELECT private_fixture',
            ['fixture-binding'],
            previous: new \RuntimeException('Driver diagnostic'),
        );
        $router->get('/boom', fn () => throw $error);
        $app = new Application(__DIR__ . '/..');
        $app->getContainer()->instance(LoggerInterface::class, $logger);
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('GET', '/boom'));

        $this->assertEquals(500, $res->getStatusCode());
        $this->assertSame([[
            'level' => 'error',
            'message' => 'Unhandled HTTP exception.',
            'context' => ['class' => QueryException::class, 'line' => $error->getLine()],
        ]], $logger->records);
    }

    public function test_kernel_correlates_only_one_valid_reference_from_exception_headers(): void
    {
        Application::resetInstance();
        $logger = new TestArrayLogger();
        $app = new Application(__DIR__ . '/..');
        $app->getContainer()->instance(LoggerInterface::class, $logger);
        $router = new Router();
        $kernel = new Kernel($app, $router);
        $validReference = '3ea6ae572dc0e9ce';
        foreach ([
            [['x-annabel-reference' => [$validReference]], $validReference],
            [['X-Annabel-Reference' => $validReference], $validReference],
            [['X-Annabel-Reference' => 'unvalidated-reference'], null],
            [['X-Annabel-Reference' => [$validReference, $validReference]], null],
            [['X-Annabel-Reference' => $validReference, 'x-annabel-reference' => $validReference], null],
            [[], null],
        ] as $index => [$headers, $reference]) {
            $path = '/failure-' . $index;
            $error = new HttpException(503, 'Private diagnostic', $headers + ['Retry-After' => '60']);
            $router->get($path, fn () => throw $error);
            $response = $kernel->handle(new Request('GET', $path, headers: [
                'Accept' => 'application/json',
                'X-Annabel-Reference' => '6bd80a821ecb02f6',
            ]));

            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame(['60'], $response->getHeader('Retry-After'));
            if ($reference !== null) {
                $this->assertSame([$reference], $response->getHeader('X-Annabel-Reference'));
            }
            $this->assertSame(['message' => 'Internal Server Error', 'status' => 503], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $context = ['class' => HttpException::class, 'line' => $error->getLine(), 'status' => 503];
            if ($reference !== null) {
                $context['reference'] = $reference;
            }
            $this->assertSame($context, $logger->records[$index]['context']);
        }
        $this->assertCount(6, $logger->records);
    }

    public function test_kernel_keeps_server_error_response_when_logger_throws(): void
    {
        Application::resetInstance();
        $app = new Application(__DIR__ . '/..');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->willThrowException(new \RuntimeException('Unavailable sink'));
        $app->getContainer()->instance(LoggerInterface::class, $logger);
        $router = new Router();
        $router->get('/failure', fn () => throw new HttpException(503, 'Server diagnostic', ['Retry-After' => '60']));
        $router->get('/invalid', fn () => throw new HttpException(422, 'Invalid input'));
        $kernel = new Kernel($app, $router);
        $headers = ['Accept' => 'application/json'];

        $response = $kernel->handle(new Request('GET', '/failure', headers: $headers));
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['60'], $response->getHeader('Retry-After'));
        $this->assertSame(['message' => 'Internal Server Error', 'status' => 503], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        $invalid = $kernel->handle(new Request('GET', '/invalid', headers: $headers));
        $this->assertSame(422, $invalid->getStatusCode());
        $this->assertSame(['message' => 'Invalid input', 'status' => 422], json_decode($invalid->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_kernel_uses_a_generic_plain_response_if_the_error_renderer_fails(): void
    {
        Application::resetInstance();
        $app = new Application(__DIR__ . '/..');
        $handler = $this->createStub(ExceptionHandlerInterface::class);
        $handler->method('handle')->willThrowException(new \RuntimeException('Renderer diagnostic'));
        $app->getContainer()->instance(ExceptionHandlerInterface::class, $handler);
        $kernel = new Kernel($app, new Router());

        $response = $kernel->handle(new Request('GET', '/missing'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['text/plain'], $response->getHeader('Content-Type'));
        $this->assertSame('HTTP 404', $response->getContent());
    }

    public function test_kernel_retries_rendering_unexpected_server_errors_with_a_generic_message(): void
    {
        Application::resetInstance();
        $app = new Application(__DIR__ . '/..');
        $handler = $this->createStub(ExceptionHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(static function (\Throwable $exception): Response {
            if (!$exception instanceof HttpException) {
                throw new \RuntimeException('Renderer diagnostic');
            }

            return new Response($exception->getMessage(), $exception->getStatusCode());
        });
        $logger = new TestArrayLogger();
        $app->getContainer()->instance(ExceptionHandlerInterface::class, $handler);
        $app->getContainer()->instance(\Psr\Log\LoggerInterface::class, $logger);
        $router = new Router();
        $router->get('/failure', fn () => throw new \RuntimeException('Application diagnostic'));
        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new Request('GET', '/failure'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Internal Server Error', $response->getContent());
        $this->assertSame('Unhandled HTTP exception.', $logger->records[0]['message']);
    }

    public function test_kernel_uses_generic_json_messages_for_unlisted_server_errors(): void
    {
        Application::resetInstance();
        $app = new Application(__DIR__ . '/..');
        $app->getContainer()->instance('http.public_json_exception_types', [TestPublicServerError::class, HttpException::class]);
        $router = new Router();
        $router->get('/failure', fn () => throw new HttpException(500, 'Application diagnostic'));
        $router->get('/unavailable', fn () => throw new TestUnlistedServerError(503, 'Application diagnostic', ['Retry-After' => '60']));
        $router->get('/bad-request', fn () => throw new HttpException(400, 'Please correct the input.'));
        $kernel = new Kernel($app, $router);

        foreach ([
            ['/failure', ['Accept' => 'application/json'], 500],
            ['/unavailable', ['X-Requested-With' => 'XMLHttpRequest'], 503],
            ['/unavailable', ['Content-Type' => 'application/json'], 503],
        ] as [$path, $headers, $status]) {
            $response = $kernel->handle(new Request('GET', $path, headers: $headers));

            $this->assertSame($status, $response->getStatusCode());
            $this->assertSame(['message' => 'Internal Server Error', 'status' => $status], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame($status === 503 ? ['60'] : [], $response->getHeader('Retry-After'));
        }

        $badRequest = $kernel->handle(new Request('GET', '/bad-request', headers: ['Accept' => 'application/json']));
        $this->assertSame(400, $badRequest->getStatusCode());
        $this->assertSame(['message' => 'Please correct the input.', 'status' => 400], json_decode($badRequest->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_kernel_preserves_messages_for_exact_public_server_error_types(): void
    {
        Application::resetInstance();
        $app = new Application(__DIR__ . '/..');
        $container = $app->getContainer();
        $container->instance('http.public_json_exception_types', [TestPublicServerError::class]);
        $router = new Router();
        $router->get('/unavailable', fn () => throw new TestPublicServerError(
            503,
            'The service is temporarily unavailable.',
            ['X-Annabel-Reference' => 'example-reference'],
        ));
        $kernel = new Kernel($app, $router);
        $request = new Request('GET', '/unavailable', headers: ['Accept' => 'application/json']);
        $response = $kernel->handle($request);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['example-reference'], $response->getHeader('X-Annabel-Reference'));
        $this->assertSame([
            'message' => 'The service is temporarily unavailable.',
            'status' => 503,
        ], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));

        foreach ([TestPublicServerError::class, ['type' => TestPublicServerError::class], [TestPublicServerError::class, false]] as $invalid) {
            $container->instance('http.public_json_exception_types', $invalid);
            $response = $kernel->handle($request);
            $this->assertSame(['message' => 'Internal Server Error', 'status' => 503], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        }

        Application::resetInstance();
        $unconfigured = new Kernel(new Application(__DIR__ . '/..'), $router);
        $response = $unconfigured->handle($request);
        $this->assertSame(['message' => 'Internal Server Error', 'status' => 503], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_kernel_keeps_a_generic_json_error_when_policy_lookup_fails(): void
    {
        Application::resetInstance();
        $app = new class (__DIR__ . '/..', null, false) extends Application {
            public function getContainer(): Container
            {
                throw new \RuntimeException('Policy lookup failed.');
            }
        };
        $router = new Router();
        $router->get('/unavailable', fn () => throw new TestPublicServerError(503, 'Application diagnostic', ['Retry-After' => '60']));
        $kernel = new Kernel($app, $router);

        $response = $kernel->handle(new Request('GET', '/unavailable', headers: ['Accept' => 'application/json']));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['60'], $response->getHeader('Retry-After'));
        $this->assertSame(['message' => 'Internal Server Error', 'status' => 503], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_kernel_preserves_html_and_direct_json_server_error_responses(): void
    {
        Application::resetInstance();
        $app = new Application(__DIR__ . '/..');
        $handler = $this->createStub(ExceptionHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(static fn (\Throwable $e): Response => new Response($e->getMessage(), 503));
        $app->getContainer()->instance(ExceptionHandlerInterface::class, $handler);
        $router = new Router();
        $router->get('/unavailable', fn () => throw new HttpException(503, 'Rendered by the application.', ['Retry-After' => '60']));
        $router->get('/direct', fn () => Response::json(['code' => 'service_unavailable'], 503));
        $kernel = new Kernel($app, $router);

        $html = $kernel->handle(new Request('GET', '/unavailable', headers: ['Accept' => 'text/html']));
        $this->assertSame('Rendered by the application.', $html->getContent());
        $this->assertSame(['60'], $html->getHeader('Retry-After'));
        $this->assertSame(503, $html->getStatusCode());

        $direct = $kernel->handle(new Request('GET', '/direct', headers: ['Accept' => 'application/json']));
        $this->assertSame(503, $direct->getStatusCode());
        $this->assertSame(['code' => 'service_unavailable'], json_decode($direct->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_kernel_returns_json_422_for_validation_exceptions(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new ValidationException(new ValidationResult([
            'email' => ['The email field is required.'],
        ], [])));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users', headers: [
            'Accept' => 'application/json',
        ]));

        $this->assertEquals(422, $res->getStatusCode());
        $this->assertTrue($res->isJson());
        $this->assertStringContainsString('The email field is required.', $res->getContent());
    }

    public function test_kernel_redirects_back_for_web_validation_exceptions(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new ValidationException(new ValidationResult([
            'email' => ['The email field is required.'],
        ], [])));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users', body: [
            'name' => 'Annabel',
        ], headers: [
            'Referer' => '/users/create',
        ]));

        $this->assertEquals(302, $res->getStatusCode());
        $this->assertSame(['/users/create'], $res->getHeader('Location'));
        $session = $app->make('session');
        $this->assertInstanceOf(Store::class, $session);

        $this->assertSame(
            ['email' => ['The email field is required.']],
            $session->get('errors'),
        );
        $this->assertSame(['name' => 'Annabel'], $session->get('_old_input'));
    }

    public function test_kernel_rejects_external_validation_redirects(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new ValidationException(new ValidationResult([
            'email' => ['The email field is required.'],
        ], [])));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users', headers: [
            'Referer' => 'https://attacker.example/collect',
        ], server: [
            'HTTP_HOST' => 'annabel.test',
        ]));

        $this->assertEquals(422, $res->getStatusCode());
        $this->assertSame([], $res->getHeader('Location'));
    }

    public function test_kernel_normalizes_same_origin_validation_redirects(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new ValidationException(new ValidationResult([
            'email' => ['The email field is required.'],
        ], [])));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users', headers: [
            'Referer' => 'http://annabel.test/users/create?plan=pro',
        ], server: [
            'HTTP_HOST' => 'annabel.test',
        ]));

        $this->assertEquals(302, $res->getStatusCode());
        $this->assertSame(['/users/create?plan=pro'], $res->getHeader('Location'));
    }

    public function test_kernel_excludes_sensitive_fields_from_old_input(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new ValidationException(new ValidationResult([
            'email' => ['The email field is required.'],
        ], [])));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $kernel->handle(new Request('POST', '/users', body: [
            'name' => 'Annabel',
            'password' => 'secret',
            'profile' => [
                'api_key' => 'private',
                'city' => 'Novokuznetsk',
            ],
        ], headers: [
            'Referer' => '/users/create',
        ]));

        $session = $app->make('session');
        $this->assertInstanceOf(Store::class, $session);

        $this->assertSame([
            'name' => 'Annabel',
            'profile' => ['city' => 'Novokuznetsk'],
        ], $session->get('_old_input'));
    }

    public function test_kernel_preserves_http_exception_headers(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new MethodNotAllowedHttpException(['GET', 'HEAD']));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users'));

        $this->assertEquals(405, $res->getStatusCode());
        $this->assertSame(['GET, HEAD'], $res->getHeader('Allow'));
    }

    public function test_kernel_returns_json_for_http_exceptions_in_api_requests(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', fn () => throw new MethodNotAllowedHttpException(['GET']));
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users', headers: [
            'Accept' => 'application/json',
        ]));

        $this->assertEquals(405, $res->getStatusCode());
        $this->assertTrue($res->isJson());
        $this->assertSame(['GET'], $res->getHeader('Allow'));
        $this->assertStringContainsString('"status": 405', $res->getContent());
    }

    public function test_validates_requests_trait_uses_request_input(): void
    {
        Application::resetInstance();

        $router = new Router();
        $router->post('/users', [TestValidatingController::class, 'store']);
        $app = new Application(__DIR__ . '/..');
        $kernel = new Kernel($app, $router);

        $res = $kernel->handle(new Request('POST', '/users', body: [
            'email' => 'hello@example.com',
        ], headers: [
            'Accept' => 'application/json',
        ]));

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertTrue($res->isJson());
        $this->assertStringContainsString('hello@example.com', $res->getContent());
    }
}
