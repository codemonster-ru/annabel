<?php

namespace Codemonster\Cms\Tests\Unit\Setup;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Setup\Controllers\SetupController;
use Codemonster\Cms\Modules\Setup\Services\CmsInstaller;
use Codemonster\Cms\Modules\Setup\Services\OperatorAuthorization;
use Codemonster\Cms\Modules\Setup\Services\SetupAssetManager;
use Codemonster\Cms\Modules\Setup\Services\SystemRequirements;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Config\Config;
use Codemonster\DateTime\SystemClock;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Codemonster\View\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;
use Stringable;

final class SetupControllerTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_unexpected_setup_failure_keeps_the_response_when_psr_logging_is_unavailable(): void
    {
        $directory = sys_get_temp_dir() . '/annabel-setup-log-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $log = $directory . '/php-errors.log';
        ini_set('error_log', $log);
        $_ENV['CMS_SETUP_ORIGIN'] = 'https://setup.example.test';
        $app = new Application($directory, null, false);
        $app->getContainer()->instance('config', new Config());
        Config::set('session', [
            'driver' => 'file',
            'cookie' => ['secure' => true, 'httponly' => true, 'samesite' => 'Lax'],
            'encryption' => ['key' => 'fixture-only', 'allow_plaintext' => false],
            'path' => $directory,
        ]);
        $request = new Request('GET', '/setup', server: ['HTTP_HOST' => 'setup.example.test', 'HTTPS' => 'on']);
        $state = new class ($directory . '/installation.json') extends InstallationState {
            public function data(): ?array
            {
                throw new RuntimeException('Unexpected fixture diagnostic');
            }
        };
        $csrf = new CsrfTokenManager();
        $authorization = new OperatorAuthorization($state, $csrf, new SystemClock(), new NullLogger());
        $makeController = fn (LoggerInterface $logger): SetupController => new SetupController(
            $state,
            $authorization,
            $csrf,
            $this->createStub(SetupAssetManager::class),
            new SystemRequirements($directory),
            (new ReflectionClass(CmsInstaller::class))->newInstanceWithoutConstructor(),
            new View(),
            $logger,
        );
        $healthy = new class () extends NullLogger {
            /** @var list<array{string, array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
        $broken = $this->createMock(LoggerInterface::class);
        $broken->expects($this->once())->method('error')->willThrowException(new RuntimeException('Sink fixture failure'));

        try {
            $reference = $this->assertSetupFailure($makeController($healthy)->index($request));
            self::assertSame([['CMS installation operation failed.', ['reference' => $reference]]], $healthy->records);
            self::assertFileDoesNotExist($log);

            $defaultReference = $this->assertSetupFailure($makeController(new NullLogger())->index($request));
            $brokenReference = $this->assertSetupFailure($makeController($broken)->index($request));
            $contents = file_get_contents($log);
            self::assertIsString($contents);
            self::assertStringContainsString('CMS installation operation failed. Reference: ' . $defaultReference, $contents);
            self::assertStringContainsString('CMS installation operation failed. Reference: ' . $brokenReference, $contents);
            self::assertSame(2, substr_count($contents, 'CMS installation operation failed.'));
            self::assertStringNotContainsString('fixture diagnostic', $contents);
            self::assertStringNotContainsString('Sink fixture failure', $contents);
        } finally {
            if (is_file($log)) {
                unlink($log);
            }
            rmdir($directory);
        }
    }

    private function assertSetupFailure(Response $response): string
    {
        self::assertSame(503, $response->getStatusCode());
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(['code', 'reference'], array_keys($body));
        self::assertSame('operation_failed', $body['code']);
        self::assertIsString($body['reference']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $body['reference']);

        return $body['reference'];
    }
}
