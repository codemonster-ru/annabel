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
use Codemonster\Razor\RenderScope;
use Codemonster\View\Locator\DefaultLocator;
use Fiber;
use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class RenderScopeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/razor-source-scope-' . bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                throw new LogicException('Expected a fixture file.');
            }
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testVerifiedBytesAreSharedAcrossBoundedCallsAndIndependentScopes(): void
    {
        $path = $this->template('public', 'page', '<em>{{ $text }}</em>');
        $engine = $this->engine('public');
        $limits = new RenderLimits(64, 64, 256);
        $first = hash_file('sha256', $path);
        self::assertIsString($first);

        RenderScope::run(static function () use ($engine, $limits, $path, $first): void {
            self::assertTrue(RenderScope::verifySource($path, $first));
            file_put_contents($path, '<strong>{{ $text }}</strong>');
            self::assertFalse(RenderScope::verifySource($path, hash('sha256', '<strong>{{ $text }}</strong>')));
            self::assertSame('<em>one</em>', $engine->renderBounded('page', $limits, ['text' => 'one']));
            self::assertSame('<em>two</em>', $engine->renderBounded('page', $limits, ['text' => 'two']));
        });

        self::assertSame('<strong>new</strong>', RenderScope::run(
            static fn (): string => $engine->renderBounded('page', $limits, ['text' => 'new']),
        ));
        self::assertFalse(RenderScope::run(static fn (): bool => RenderScope::verifySource($path, $first)));
        file_put_contents($path, '<b>{{ $text }}</b>');
        self::assertSame('<b>ordinary</b>', $engine->render('page', ['text' => 'ordinary']));
    }

    public function testIncludesLayoutsSectionsSlotsAndANestedEngineShareOnlySource(): void
    {
        $leaf = $this->template('ui', 'leaf', '<small>{{ $text }}</small>');
        $nested = $this->engine('ui');
        $registry = new ComponentRegistry();
        $registry->registerPrefix('test', [
            'box' => new class ($nested) implements ComponentInterface {
                public function __construct(private readonly RazorEngine $nested)
                {
                }

                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    $text = $context->slot('title')->value() . $context->slot('default')->value();

                    return RenderedHtml::fromTrustedString($this->nested->render('leaf', ['text' => $text]));
                }
            },
            'lazy' => new class () implements ComponentInterface {
                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    return $context->slot('title');
                }
            },
        ]);
        $this->template('public', 'page', "@extends('inner')@section('payload')@include('nested')@endsection");
        $this->template('public', 'nested', "@include('slots')@include('slots')");
        $this->template('public', 'slots', '<test-box><razor-slot name="title">T</razor-slot>{{ $body }}</test-box>'
            . '<test-lazy><razor-slot name="title">+</razor-slot>{{ throw new \LogicException("unused") }}</test-lazy>');
        $this->template('public', 'inner', "@extends('outer')@section('frame')<aside>@yield('payload')</aside>@endsection");
        $this->template('public', 'outer', "<main>@yield('frame')</main>");
        $engine = $this->engine('public', $registry);
        $limits = new RenderLimits(256, 256, 4096);

        RenderScope::run(static function () use ($leaf, $engine, $limits): void {
            self::assertSame('<main><aside><small>TA</small>+<small>TA</small>+</aside></main>', $engine->renderBounded('page', $limits, ['body' => 'A']));
            file_put_contents($leaf, '<i>{{ $text }}</i>');
            self::assertSame('<main><aside><small>TB</small>+<small>TB</small>+</aside></main>', $engine->renderBounded('page', $limits, ['body' => 'B']));
        });
        self::assertSame('<main><aside><i>TC</i>+<i>TC</i>+</aside></main>', $engine->render('page', ['body' => 'C']));
    }

    public function testSeparateRootsAndNestedExplicitScopesCannotShareAnApproval(): void
    {
        $first = $this->template('public', 'page', 'public');
        $preview = $this->template('preview', 'page', 'preview');
        $engine = $this->engine('public');
        RenderScope::run(static function () use ($first, $preview, $engine): void {
            $public = hash('sha256', 'public');
            self::assertTrue(RenderScope::verifySource($first, $public));
            self::assertFalse(RenderScope::verifySource($preview, $public));
            self::assertTrue(RenderScope::verifySource($preview, hash('sha256', 'preview')));
            file_put_contents($first, 'next');
            self::assertSame('next', RenderScope::run(static fn (): string => $engine->render('page')));
            self::assertSame('public', $engine->render('page'));
        });
        self::assertSame('preview', $this->engine('preview')->render('page'));
    }

    public function testCacheMarkerIsRecheckedWithinAScope(): void
    {
        $this->template('public', 'page', '<p>fresh</p>');
        $engine = $this->engine('public');
        $compile = RenderScope::run(fn (): array => [$engine->render('page'), glob($this->root . '/cache-public/*.php')]);
        self::assertSame('<p>fresh</p>', $compile[0]);
        self::assertIsArray($compile[1]);
        self::assertCount(1, $compile[1]);

        $rendered = RenderScope::run(static function () use ($engine, $compile): array {
            $before = $engine->render('page');
            file_put_contents($compile[1][0], '<?php echo "invalid marker";');

            return [$before, $engine->render('page')];
        });
        self::assertSame(['<p>fresh</p>', '<p>fresh</p>'], $rendered);
        self::assertStringStartsWith('<?php /* razor-cache:', (string) file_get_contents($compile[1][0]));
    }

    public function testFailurePreservesSourceDiagnosticsAndReleasesTheScope(): void
    {
        $file = $this->template('public', 'page', "prefix\nplain\n{!! str_repeat('x', 90) !!}");
        $engine = $this->engine('public');
        $limits = new RenderLimits(64, 64, 256);

        try {
            RenderScope::run(static fn (): string => $engine->renderBounded('page', $limits));
            self::fail('Expected bounded overflow.');
        } catch (RazorException $error) {
            self::assertStringContainsString($file . ':3', $error->getMessage());
            $root = $error;
            while ($root->getPrevious() !== null) {
                $root = $root->getPrevious();
            }
            self::assertInstanceOf(OutputLimitExceeded::class, $root);
        }

        file_put_contents($file, 'recovered');
        self::assertSame('recovered', RenderScope::run(static fn (): string => $engine->renderBounded('page', $limits)));
        unlink($file);
        self::assertFalse(RenderScope::run(static fn (): bool => RenderScope::verifySource($file, hash('sha256', 'recovered'))));
        $this->expectException(RazorException::class);
        RenderScope::run(static fn (): string => $engine->render('page'));
    }

    public function testSharedSourceDoesNotReuseAnotherCompilerPolicy(): void
    {
        $this->template('public', 'page', '<test-tag/>');
        $registry = new ComponentRegistry();
        $registry->registerPrefix('test', [
            'tag' => new class () implements ComponentInterface {
                public function render(ComponentRenderContext $context): RenderedHtml
                {
                    return RenderedHtml::fromTrustedString('known');
                }
            },
        ]);
        $trusted = $this->engine('public', $registry);
        $other = $this->engine('public');
        RenderScope::run(static function () use ($trusted, $other): void {
            self::assertSame('known', $trusted->render('page'));
            self::assertSame('<test-tag/>', $other->render('page'));
        });
    }

    public function testScopePreservesFinalAndAggregateAccounting(): void
    {
        $this->template('public', 'page', "@include('part')@include('part')");
        $this->template('public', 'part', 'abc');
        $engine = $this->engine('public');
        RenderScope::run(static function () use ($engine): void {
            self::assertSame('abcabc', $engine->renderBounded('page', new RenderLimits(6, 6, 12)));

            foreach (['final' => new RenderLimits(5, 6, 12), 'aggregate' => new RenderLimits(6, 6, 11)] as $kind => $limits) {
                try {
                    $engine->renderBounded('page', $limits);
                    self::fail('Expected ' . $kind . ' output limit.');
                } catch (RazorException $error) {
                    while ($error->getPrevious() instanceof RazorException) {
                        $error = $error->getPrevious();
                    }
                    self::assertInstanceOf(OutputLimitExceeded::class, $error);
                    self::assertSame($kind, $error->limit);
                }
            }

            self::assertSame('abcabc', $engine->renderBounded('page', new RenderLimits(6, 6, 12)));
        });
    }

    public function testFiberCannotStartAScopeOrUseTheMainSnapshot(): void
    {
        $file = $this->template('public', 'page', 'before');
        $engine = $this->engine('public');

        RenderScope::run(static function () use ($engine, $file): void {
            self::assertSame('before', $engine->render('page'));
            file_put_contents($file, 'changed');
            $fiber = new Fiber(static fn (): string => $engine->render('page'));
            $fiber->start();
            self::assertSame('changed', $fiber->getReturn());
            self::assertSame('before', $engine->render('page'));
        });

        $fiber = new Fiber(static fn (): mixed => RenderScope::run(static fn (): string => 'invalid'));
        $this->expectException(LogicException::class);
        $fiber->start();
    }

    private function template(string $root, string $name, string $source): string
    {
        $directory = $this->root . '/' . $root;
        if (!is_dir($directory)) {
            mkdir($directory);
        }
        $path = $directory . '/' . $name . '.razor.php';
        file_put_contents($path, $source);

        return $path;
    }

    private function engine(string $root, ?ComponentRegistry $registry = null): RazorEngine
    {
        return new RazorEngine(
            new DefaultLocator($this->root . '/' . $root),
            cachePath: $this->root . '/cache-' . $root,
            components: $registry,
        );
    }
}
