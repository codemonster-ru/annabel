<?php

declare(strict_types=1);

namespace Codemonster\Razor\Tests;

use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Components\ComponentRenderContext;
use Codemonster\Razor\Components\Contracts\ComponentInterface;
use Codemonster\Razor\Components\RenderedHtml;
use Codemonster\Razor\Exceptions\OutputLimitExceeded;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\RazorEngine;
use Codemonster\Razor\RenderLimits;
use Codemonster\View\Locator\DefaultLocator;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class BoundedRenderingTest extends TestCase
{
    private string $root;
    private RazorEngine $engine;
    private ComponentRegistry $components;

    protected function setUp(): void
    {
        $this->root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . '/razor-bounded-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/views', 0700, true);

        $this->components = new ComponentRegistry();
        $this->engine = new RazorEngine(new DefaultLocator($this->root . '/views'), cachePath: $this->root . '/cache', components: $this->components);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    public function testCountsFinalUtf8BytesAndKeepsUnboundedRender(): void
    {
        $this->template('text', '{{ $text }}');
        $limits = new RenderLimits(4, 100, 100);
        self::assertSame('яx', $this->engine->renderBounded('text', $limits, ['text' => 'яx']));
        self::assertSame('яя', $this->engine->renderBounded('text', $limits, ['text' => 'яя']));
        $error = $this->limit('text', $limits, ['text' => 'яяx']);
        self::assertSame('final', $error->limit);
        self::assertSame(4, $error->maxBytes);
        self::assertSame(str_repeat('я', 300), $this->engine->render('text', ['text' => str_repeat('я', 300)]));
        self::assertSame('', $this->engine->renderBounded('text', new RenderLimits(0, 1, 1), ['text' => '']));
    }

    public function testBoundedOutputPreservesEscapingAndRenderedHtml(): void
    {
        $this->template('html', '{{ $escaped }}|{{ $trusted }}|{!! $raw !!}');
        $data = ['escaped' => '<b>', 'trusted' => RenderedHtml::fromTrustedString('<i>'), 'raw' => '<u>'];
        self::assertSame('&lt;b&gt;|<i>|<u>', $this->engine->renderBounded('html', new RenderLimits(30, 30, 30), $data));
    }

    public function testHandlesManyWritesAndAnOversizedSingleWriteWithoutCallerOutput(): void
    {
        $path = $this->template('loop', "<?php\nfor (\$i = 0; \$i < \$count; \$i++) echo 'x';");
        $this->template('large', '{!! $value !!}');
        $limits = new RenderLimits(128, 128, 128);
        self::assertSame(str_repeat('x', 128), $this->engine->renderBounded('loop', $limits, ['count' => 128]));

        ob_start();
        try {
            echo 'prefix';
            $level = ob_get_level();
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $error = $this->failure('loop', $limits, ['count' => $attempt === 0 ? 129 : 10000]);
                self::assertStringContainsString("at [{$path}:2]", $error->getMessage());
                self::assertSame('buffer', $this->cause($error)->limit);
                self::assertSame($level, ob_get_level());
            }
            self::assertSame('buffer', $this->limit('large', $limits, ['value' => str_repeat('é', 65536)])->limit);
            self::assertSame('prefix', ob_get_contents());
            self::assertSame('x', $this->engine->renderBounded('loop', $limits, ['count' => 1]));
            self::assertSame($level, ob_get_level());
        } finally {
            ob_end_clean();
        }
    }

    public function testAggregatesIncludesAndLayoutWithoutCountingTransfersInFinal(): void
    {
        $this->template('page', "@extends('layout')@section('one')AA@endsection@section('two')@include('middle')@endsection");
        $this->template('middle', "@include('leaf')CD");
        $this->template('leaf', 'B');
        $this->template('layout', "[@yield('one')@yield('two')]");
        $expected = '[AABCD]';
        $data = new RenderLimits(strlen($expected), 12, 16);
        self::assertSame($expected, $this->engine->renderBounded('page', $data));
        $failure = $this->failure('page', new RenderLimits(7, 12, 15));
        self::assertSame('aggregate', $this->cause($failure)->limit);
        self::assertStringContainsString('While applying Razor layouts [page -> layout]', $failure->getMessage());
    }

    public function testPerCaptureLimitAppliesInsideASectionBeforeAnUnusedSectionCanBeDiscarded(): void
    {
        $path = $this->template('page', "@extends('layout')\n@section('unused')\n{!! str_repeat('z', 128) !!}\n@endsection");
        $this->template('layout', 'ok');
        $error = $this->failure('page', new RenderLimits(2, 32, 512));
        self::assertSame('buffer', $this->cause($error)->limit);
        self::assertStringContainsString('While rendering Razor section [unused]', $error->getMessage());
        self::assertStringContainsString("at [{$path}:3]", $error->getMessage());
    }

    public function testNamedAndDefaultSlotsStayLazyAndRepeatedComponentsAreCharged(): void
    {
        $this->components->registerPrefix('test', [
            'both' => new class () implements ComponentInterface {
                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    return RenderedHtml::fromTrustedString($context->slot('title')->value() . $context->slot('default')->value());
                }
            },
            'lazy' => new class () implements ComponentInterface {
                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    return $context->slot('title');
                }
            },
        ]);
        $this->template('slots', '<test-both><razor-slot name="title">A</razor-slot>B</test-both>'
            . '<test-lazy><razor-slot name="title">C</razor-slot>{{ throw new \\RuntimeException("unused") }}</test-lazy>'
            . '<test-both><razor-slot name="title">D</razor-slot>E</test-both>');
        self::assertSame('ABCDE', $this->engine->renderBounded('slots', new RenderLimits(5, 8, 10)));
        self::assertSame('aggregate', $this->limit('slots', new RenderLimits(5, 8, 9))->limit);

        $path = $this->template('bad-slot', "<test-both>\n<razor-slot name=\"title\">\n{!! str_repeat('x', 64) !!}\n</razor-slot>ok</test-both>");
        $error = $this->failure('bad-slot', new RenderLimits(10, 16, 128));
        self::assertStringContainsString('While rendering Razor slot [title]', $error->getMessage());
        self::assertStringContainsString('While rendering Razor component [test-both]', $error->getMessage());
        self::assertStringContainsString("at [{$path}:3]", $error->getMessage());
    }

    public function testOrdinaryNestedEngineInheritsBudgetAndAdjacentRendersAreIndependent(): void
    {
        $nested = new RazorEngine(new DefaultLocator($this->root . '/views'), cachePath: $this->root . '/inner');
        $leaf = $this->template('leaf', '<?php for ($i=0; $i < 6; $i++) echo "x"; ?>');
        $this->template('outer', '{{ $nested->render("leaf") }}');
        self::assertSame('xxxxxx', $this->engine->renderBounded('outer', new RenderLimits(6, 8, 12), ['nested' => $nested]));
        $error = $this->failure('outer', new RenderLimits(6, 5, 12), ['nested' => $nested]);
        self::assertSame('buffer', $this->cause($error)->limit);
        self::assertStringContainsString("at [{$leaf}:1]", $error->getMessage());
        self::assertSame('aggregate', $this->limit('outer', new RenderLimits(6, 8, 11), ['nested' => $nested])->limit);
        self::assertSame('xxxxxx', $nested->render('leaf'));
        self::assertSame('xxxxxx', $this->engine->renderBounded('outer', new RenderLimits(6, 8, 12), ['nested' => $nested]));
    }

    public function testExplicitNestedRenderHasItsOwnFinalLimitAndContributesToParentAggregate(): void
    {
        $this->template('leaf', '1234');
        $this->template('outer', '{{ $engine->renderBounded("leaf", $inner) }}');
        $data = ['engine' => $this->engine, 'inner' => new RenderLimits(3, 5, 10)];
        self::assertSame('final', $this->limit('outer', new RenderLimits(4, 5, 10), $data)->limit);
        $data['inner'] = new RenderLimits(4, 5, 10);
        self::assertSame('aggregate', $this->limit('outer', new RenderLimits(4, 5, 7), $data)->limit);
        self::assertSame('1234', $this->engine->renderBounded('outer', new RenderLimits(4, 5, 8), $data));
    }

    public function testCatchingNestedFailureCannotClearAnExceededOuterBudget(): void
    {
        $this->template('leaf', '123456');
        $this->template('outer', <<<'RAZOR'
<?php
echo 'p';
try {
    $engine->renderBounded('leaf', $inner);
} catch (\Codemonster\Razor\Exceptions\RazorException) {
    $probe->caught = true;
}
echo 'ok';
RAZOR);
        $this->template('recovery', '123456');
        $inner = new RenderLimits(100, 100, 100);

        ob_start();
        try {
            echo 'caller';
            $level = ob_get_level();
            foreach (['buffer' => new RenderLimits(10, 5, 100), 'aggregate' => new RenderLimits(10, 100, 6)] as $kind => $outer) {
                $probe = (object) ['caught' => false];
                $error = $this->limit('outer', $outer, ['engine' => $this->engine, 'inner' => $inner, 'probe' => $probe]);

                self::assertTrue($probe->caught);
                self::assertSame($kind, $error->limit);
                self::assertSame($kind === 'buffer' ? $outer->bufferBytes : $outer->aggregateBytes, $error->maxBytes);
                self::assertSame($level, ob_get_level());
                self::assertSame('caller', ob_get_contents());
                self::assertSame('123456', $this->engine->renderBounded('recovery', new RenderLimits(6, 6, 6)));
            }
        } finally {
            ob_end_clean();
        }
    }

    public function testRejectsInvalidRenderLimits(): void
    {
        foreach ([[-1, 1, 1], [0, 0, 1], [0, -1, 1], [0, 1, 0], [0, 1, -1]] as [$final, $buffer, $aggregate]) {
            try {
                new RenderLimits($final, $buffer, $aggregate);
                self::fail('Expected invalid byte limits to be rejected.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Razor final bytes must be nonnegative, and capture limits must be positive.', $error->getMessage());
            }
        }
    }

    public function testOrdinaryExceptionClosesNestedBuffersAndPreservesCauseAndSource(): void
    {
        $this->template('outer', "@include('failing')");
        $path = $this->template('failing', "@section('open')\n{{ throw \$cause }}");
        $cause = new RuntimeException('original trusted exception');
        $level = ob_get_level();
        $error = $this->failure('outer', new RenderLimits(100, 100, 100), ['cause' => $cause]);
        self::assertSame($cause, $error->getPrevious());
        self::assertStringContainsString($path, $error->getMessage());
        self::assertSame($level, ob_get_level());
        $this->template('ok', 'OK');
        self::assertSame('OK', $this->engine->renderBounded('ok', new RenderLimits(2, 2, 2)));
    }

    /** @param array<string, mixed> $data */
    private function limit(string $view, RenderLimits $limits, array $data = []): OutputLimitExceeded
    {
        return $this->cause($this->failure($view, $limits, $data));
    }

    /** @param array<string, mixed> $data */
    private function failure(string $view, RenderLimits $limits, array $data = []): RazorException
    {
        try {
            $this->engine->renderBounded($view, $limits, $data);
        } catch (RazorException $error) {
            return $error;
        }
        self::fail('Expected bounded rendering to fail.');
    }

    private function cause(Throwable $error): OutputLimitExceeded
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof OutputLimitExceeded) {
                return $cause;
            }
        }
        self::fail('Expected an output-limit cause: ' . $error->getMessage());
    }

    private function template(string $name, string $source): string
    {
        $file = $this->root . '/views/' . $name . '.razor.php';
        file_put_contents($file, $source);

        return $file;
    }
}
