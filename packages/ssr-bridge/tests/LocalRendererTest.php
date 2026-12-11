<?php

declare(strict_types=1);

use Codemonster\Ssr\ProcessHelper;
use Codemonster\Ssr\SsrBridge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SsrBridge::class)]
#[CoversClass(ProcessHelper::class)]
final class LocalRendererTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (ProcessHelper::run('node', ['--version'])['exitCode'] !== 0) {
            self::markTestSkipped('Local SSR fixtures require Node.js.');
        }
    }

    #[Test]
    public function rendersWithAnExplicitScriptAndAcceptsOutputAtTheByteLimit(): void
    {
        $html = '<p>Home: Ада</p>';
        $bridge = new SsrBridge([
            'script' => __DIR__ . '/fixtures/local-renderer.cjs',
            'local_max_output_bytes' => strlen($html . 'renderer note'),
        ]);

        self::assertSame($html, $bridge->render('Home', ['name' => 'Ада']));
    }

    #[Test]
    public function genericProcessHelperStillReturnsStdoutStderrAndExitCode(): void
    {
        $result = ProcessHelper::run(
            'node',
            [__DIR__ . '/fixtures/local-renderer.cjs'],
            '{"component":"Home","props":{"name":"Ada"}}',
        );

        self::assertSame([
            'exitCode' => 0,
            'stdout' => '<p>Home: Ada</p>',
            'stderr' => 'renderer note',
        ], $result);
    }

    #[Test]
    public function preservesEmptyZeroAndBinaryOutput(): void
    {
        $bridge = new SsrBridge(['script' => __DIR__ . '/fixtures/local-renderer.cjs']);

        self::assertSame('', $bridge->render('Empty'));
        self::assertSame('0', $bridge->render('Zero'));
        self::assertSame("\0", $bridge->render('Nul'));
    }

    #[Test]
    public function honorsPathsWithSpacesAndUnicode(): void
    {
        $name = 'annabel renderer Ада ' . bin2hex(random_bytes(6));
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;
        $script = $directory . DIRECTORY_SEPARATOR . 'render Ада.cjs';
        self::assertTrue(mkdir($directory));

        try {
            self::assertTrue(copy(__DIR__ . '/fixtures/local-renderer.cjs', $script));
            $bridge = new SsrBridge(['script' => $script, 'cwd' => $directory]);

            self::assertSame($name, $bridge->render('WorkingDirectory'));
        } finally {
            if (is_file($script)) {
                unlink($script);
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function reapsTheDirectRendererByTheTimeTheDeadlineFailureReturns(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'annabel-ssr-pid-');
        self::assertIsString($pidFile);
        $bridge = new SsrBridge([
            'script' => __DIR__ . '/fixtures/local-renderer.cjs',
            'local_timeout_ms' => 1000,
        ]);

        try {
            $error = null;
            try {
                $bridge->render('Slow', ['pidFile' => $pidFile]);
            } catch (RuntimeException $error) {
            }
            self::assertInstanceOf(RuntimeException::class, $error);
            self::assertSame('Local SSR timed out.', $error->getMessage());

            $pid = file_get_contents($pidFile);
            self::assertIsString($pid);
            self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $pid);
            $result = ProcessHelper::run('node', [
                '-e',
                "try { process.kill(Number(process.argv[1]), 0); } catch (e) { if (e.code === 'ESRCH') process.exitCode = 3; else throw e; }",
                $pid,
            ]);
            self::assertSame(3, $result['exitCode']);
        } finally {
            unlink($pidFile);
        }
    }

    /**
     * @param array<string, int> $limits
     * @param array<string, string> $props
     */
    #[Test]
    #[DataProvider('failedRenders')]
    public function reportsFailedLocalRendersWithoutReturningPartialOutput(
        array $limits,
        string $component,
        array $props,
        string $expected,
    ): void {
        $bridge = new SsrBridge($limits + ['script' => __DIR__ . '/fixtures/local-renderer.cjs']);

        $started = hrtime(true);
        try {
            $bridge->render($component, $props);
        } catch (RuntimeException $error) {
            self::assertSame($expected, $error->getMessage());
            self::assertLessThan(3, (hrtime(true) - $started) / 1_000_000_000);

            return;
        }

        self::fail('An expected local renderer failure was accepted.');
    }

    /** @return array<string, array{array<string, int>, string, array<string, string>, string}> */
    public static function failedRenders(): array
    {
        return [
            'input cap' => [
                ['local_max_input_bytes' => 8], 'Home', ['name' => 'Ada'], 'Local SSR input limit exceeded.',
            ],
            'combined output cap' => [
                ['local_max_output_bytes' => 24], 'Home', ['name' => 'Ada'], 'Local SSR output limit exceeded.',
            ],
            'deadline' => [
                ['local_timeout_ms' => 300], 'Slow', [], 'Local SSR timed out.',
            ],
            'private process diagnostics' => [
                [], 'Failed', ['marker' => 'synthetic diagnostic'], 'Local SSR failed.',
            ],
        ];
    }
}
