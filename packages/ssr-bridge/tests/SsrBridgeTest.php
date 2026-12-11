<?php

declare(strict_types=1);

use Codemonster\Ssr\SsrBridge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SsrBridge::class)]
final class SsrBridgeTest extends TestCase
{
    /** @param array<string, string> $config */
    #[Test]
    #[DataProvider('localScriptPaths')]
    public function localScriptPathMatchesThePublishedServiceOrAnExplicitOverride(array $config, string $expected): void
    {
        $bridge = new class ($config) extends SsrBridge {
            public function scriptPath(): string
            {
                return $this->config['script'];
            }
        };

        self::assertSame($expected, $bridge->scriptPath());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function localScriptPaths(): array
    {
        return [
            'published service' => [[], 'node_modules/@codemonster-ru/ssr-service/dist/bin/cli.js'],
            'configured override' => [['script' => 'vendor/custom-ssr.js'], 'vendor/custom-ssr.js'],
        ];
    }

    #[Test]
    public function unknownModeThrows(): void
    {
        try {
            $bridge = new SsrBridge([
                'mode' => 'foo',
                'script' => __FILE__,
            ]);
            $bridge->render('Home');

            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unknown SSR mode: foo', $e->getMessage());
        }
    }

    #[Test]
    #[DataProvider('invalidHttpUrls')]
    public function httpRequiresAnExplicitHttpRenderer(?string $url, string $expected): void
    {
        $config = ['transport' => 'http'];
        if ($url !== null) {
            $config['url'] = $url;
        }
        $bridge = new SsrBridge($config);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expected);
        $bridge->render('Home');
    }

    /** @return array<string, array{string|null, string}> */
    public static function invalidHttpUrls(): array
    {
        return [
            'no renderer' => [null, 'SSR URL is not configured.'],
            'wrong scheme' => ['file:///tmp/unused', 'SSR URL must identify an HTTP or HTTPS renderer.'],
            'missing host' => ['/render', 'SSR URL must identify an HTTP or HTTPS renderer.'],
        ];
    }

    #[Test]
    public function httpAcceptsAConfiguredRendererAndRejectsRedirects(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        self::assertIsString($address);
        $marker = tempnam(sys_get_temp_dir(), 'annabel-ssr-redirect-');
        self::assertIsString($marker);
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/http-renderer.php'],
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
            env_vars: ['SSR_TEST_REDIRECT_MARKER' => $marker] + getenv(),
        );

        try {
            self::assertIsResource($process);
            $started = false;
            $deadline = hrtime(true) + 3_000_000_000;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }

                $connection = @stream_socket_client('tcp://' . $address, timeout: 0.1);
                if ($connection !== false) {
                    fclose($connection);
                    $started = true;
                    break;
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);
            $reason = '';
            if (!$started) {
                $log = rewind($output) ? stream_get_contents($output, 4096) : false;
                $reason = match (true) {
                    is_string($log) && str_contains($log, 'Failed to listen on ') => 'PHP could not bind the listener.',
                    is_string($log) && str_contains($log, 'PHP Startup:') => 'PHP reported a startup error.',
                    !$status['running'] => 'PHP exited with code ' . $status['exitcode'] . '.',
                    default => 'PHP was still running when the readiness deadline elapsed.',
                };
            }
            self::assertTrue($started, 'The isolated HTTP renderer did not start. ' . $reason);

            $baseUrl = 'http://' . $address;
            $bridge = new SsrBridge(['transport' => 'http', 'url' => $baseUrl]);
            self::assertSame('<p>Home: Ada</p>', $bridge->render('Home', ['name' => 'Ada']));

            foreach (['/redirect', '/status', '/missing'] as $path) {
                try {
                    (new SsrBridge(['transport' => 'http', 'url' => $baseUrl . $path]))->render('Home');
                } catch (RuntimeException $error) {
                    self::assertSame('Remote SSR request failed.', $error->getMessage());

                    continue;
                }

                self::fail('A non-success renderer response was accepted.');
            }
            self::assertSame('', file_get_contents($marker));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            fclose($output);
            unlink($marker);
        }
    }
}
