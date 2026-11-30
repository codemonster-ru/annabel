<?php

declare(strict_types=1);

namespace Codemonster\Razor\Tests;

use Codemonster\Razor\Compiler;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Components\ComponentRenderContext;
use Codemonster\Razor\Components\Contracts\ComponentInterface;
use Codemonster\Razor\Components\RenderedHtml;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\RazorEngine;
use Codemonster\View\Locator\DefaultLocator;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use TypeError;

final class SourceDiagnosticsTest extends TestCase
{
    private string $root;
    private RazorEngine $engine;

    protected function setUp(): void
    {
        $this->root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . '/razor-source-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/views', 0700, true);

        $components = new ComponentRegistry();
        $components->registerPrefix('cm', [
            'card' => new class () implements ComponentInterface {
                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    return RenderedHtml::fromTrustedString($context->slot('header')->value() . $context->slot('default')->value());
                }
            },
            'lazy' => new class () implements ComponentInterface {
                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    return $context->slot('header');
                }
            },
        ]);
        $this->engine = new RazorEngine(new DefaultLocator($this->root . '/views'), cachePath: $this->root . '/compiled', components: $components);
    }

    protected function tearDown(): void
    {
        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($paths as $path) {
            if (!$path instanceof SplFileInfo) {
                throw new RuntimeException('Expected a fixture file.');
            }

            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }

        rmdir($this->root);
    }

    public function testCompilerReportsOriginalLineInEveryComponentFragment(): void
    {
        $templates = [
            'plain' => ["1\n2\n3\n4\n@include()\n", 5],
            'before' => ["1\n@include()\n<cm-card>body</cm-card>", 2],
            'after' => ["<cm-card>\n2\n</cm-card>\n4\n@include()\n", 5],
            'multiline-tag' => ["1\n<cm-card\n label=\"card\">\n4\n@include()\n</cm-card>", 5],
            'inside' => ["1\n<cm-card>\n3\n4\n@include()\n</cm-card>", 5],
            'nested-named' => ["<cm-card>\n<cm-card>\n<razor-slot name=\"header\">\n4\n@if()\n</razor-slot>\n</cm-card>\n</cm-card>", 5],
            'default-after-slot' => ["<cm-card>\n<razor-slot name=\"header\">\n3\n</razor-slot>\n@if()\n</cm-card>", 5],
            'crlf' => ["<cm-card>\r\n2\r\n</cm-card>\r\n@if()", 4],
        ];

        foreach ($templates as $name => [$source, $line]) {
            $path = $this->template($name, $source);
            $error = $this->failure($name);
            self::assertStringContainsString("[{$path}:{$line}]", $error->getMessage(), $name);
            self::assertStringContainsString("Unable to compile Razor view [{$name}]", $error->getMessage());
            self::assertInstanceOf(RazorException::class, $error->getPrevious());
        }
    }

    public function testMapsMultilineRuntimeExpressionAndKeepsTheOriginalExceptionWhenCached(): void
    {
        $path = $this->template('expression', "line 1\n{{\n    strlen([])\n}}");

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $error = $this->failure('expression');
            self::assertStringContainsString("at [{$path}:3]", $error->getMessage());
            self::assertInstanceOf(TypeError::class, $error->getPrevious());
        }

        $cache = glob($this->root . '/compiled/*.php');
        self::assertIsArray($cache);
        self::assertCount(1, $cache);
    }

    public function testKeepsLayoutIncludeComponentAndLazySlotBoundaries(): void
    {
        $this->template('page', "@extends('layout')\n@section('content')Content@endsection");
        $this->template('layout', "<main>@include('wrapper')@yield('content')</main>");
        $this->template('wrapper', <<<'RAZOR'
<cm-card>
<cm-lazy>
<razor-slot name="header">
@include('leaf')
</razor-slot>
<?php throw new \LogicException('must remain lazy'); ?>
</cm-lazy>
</cm-card>
RAZOR);
        $leaf = $this->template('leaf', "One\nTwo\n<?php throw new \\RuntimeException('original'); ?>");

        $error = $this->failure('page');
        self::assertStringContainsString("Razor view [leaf]. Source at [{$leaf}:3]", $error->getMessage());
        foreach (['Razor slot [header]', 'Razor slot [default]', 'Razor component [cm-lazy]', 'Razor component [cm-card]',
            'Razor view [wrapper]', 'Razor view [layout]', 'Razor layouts [page -> layout]'] as $boundary) {
            self::assertStringContainsString($boundary, $error->getMessage());
        }
        self::assertInstanceOf(RuntimeException::class, $error->getPrevious());
        self::assertSame('original', $error->getPrevious()->getMessage());
    }

    public function testDoesNotPresentAnExternalExceptionAsAnExactSourceLocation(): void
    {
        $path = $this->template('callback', "One\n{{ \$callback() }}");
        $call = new class () {
            public ?RuntimeException $exception = null;

            public function __invoke(): never
            {
                throw $this->exception = new RuntimeException('external');
            }
        };
        $error = $this->failure('callback', ['callback' => $call]);
        self::assertInstanceOf(RuntimeException::class, $call->exception);
        self::assertSame($call->exception, $error->getPrevious());
        self::assertStringContainsString("near [{$path}:2]", $error->getMessage());
        self::assertStringNotContainsString("at [{$path}:2]", $error->getMessage());
    }

    public function testOriginalExceptionWithoutATemplateFrameKeepsTheKnownFileOnly(): void
    {
        $path = $this->template('saved-error', '{{ $callback() }}');
        $original = new RuntimeException('constructed outside the template');
        $error = $this->failure('saved-error', ['callback' => static function () use ($original): never {
            throw $original;
        }]);
        self::assertSame($original, $error->getPrevious());
        self::assertStringContainsString("Razor view [saved-error]. Source [{$path}]", $error->getMessage());
        self::assertStringNotContainsString("[{$path}:", $error->getMessage());
    }

    public function testDistinguishesGeneratedPhpSyntaxErrorsFromRuntimeErrors(): void
    {
        $path = $this->template('invalid-php', "One\n<cm-card>\nBefore\n{{ 1 + }}\n</cm-card>");
        $error = $this->failure('invalid-php');
        self::assertStringContainsString("Unable to parse generated PHP for Razor view [invalid-php]. Source at [{$path}:4]", $error->getMessage());
        self::assertInstanceOf(\ParseError::class, $error->getPrevious());
    }

    public function testAmbiguousGeneratedLineReportsOnlyABoundary(): void
    {
        $path = $this->template(
            'ambiguous',
            '<cm-card>prefix<razor-slot name="header">' . "\nHeader\n" . '</razor-slot><?php strlen([]); ?></cm-card>',
        );
        $error = $this->failure('ambiguous');
        self::assertStringContainsString("near [{$path}:", $error->getMessage());
        self::assertStringNotContainsString("at [{$path}:", $error->getMessage());
        self::assertInstanceOf(TypeError::class, $error->getPrevious());
    }

    public function testMissingIncludeNamesTheMissingTemplateAndTheCallingView(): void
    {
        $path = $this->template('calling', "Line one\n@include('missing')");
        $error = $this->failure('calling');
        self::assertStringContainsString('Unable to resolve Razor view [missing].', $error->getMessage());
        self::assertStringContainsString("Razor view [calling]. Source near [{$path}:2]", $error->getMessage());
        self::assertInstanceOf(Throwable::class, $error->getPrevious());
    }

    public function testSourceEditsKeepOldAndNewGeneratedPathsSeparate(): void
    {
        $path = $this->template('versioned', "<?php echo 'before'; ?>");
        $compiler = new Compiler($this->root . '/generation');
        $before = $compiler->compile($path);
        self::assertSame('before', $this->engine->render('versioned'));

        file_put_contents($path, "<?php echo 'after'; ?>");

        $after = $compiler->compile($path);
        self::assertNotSame($before, $after);
        self::assertSame($after, $compiler->compile($path));
        self::assertSame('after', $this->engine->render('versioned'));
        self::assertFileExists($before);
    }

    private function template(string $name, string $source): string
    {
        $path = $this->root . '/views/' . $name . '.razor.php';
        file_put_contents($path, $source);

        return $path;
    }

    /** @param array<string, mixed> $data */
    private function failure(string $name, array $data = []): RazorException
    {
        $level = ob_get_level();
        ob_start();
        try {
            $this->engine->render($name, $data);
            self::fail('Expected Razor failure.');
        } catch (RazorException $error) {
            self::assertSame($level + 1, ob_get_level());
            self::assertSame('', ob_get_contents());

            return $error;
        } finally {
            ob_end_clean();
        }
    }
}
