<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Assets;

use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetScope;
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

final class AssetRazorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/annabel-asset-razor-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root));
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testChildIncludeAndNestedLazySlotCollectOnceBeforeHead(): void
    {
        $counter = new class () {
            public int $calls = 0;
        };
        file_put_contents($this->root . '/child.razor.php', <<<'RAZOR'
@extends('layout')
@section('content')
@include('nested')
@endsection
RAZOR);
        file_put_contents($this->root . '/nested.razor.php', <<<'RAZOR'
<probe-wrap><probe-wrap><?php $counter->calls++; $collector->require('core/pages:style'); ?><p>Body</p></probe-wrap></probe-wrap>
RAZOR);
        file_put_contents($this->root . '/layout.razor.php', <<<'RAZOR'
<head><?= count($collector->freeze()->entries) ?></head><body>@yield('content')</body>
RAZOR);
        $collector = $this->collector();
        $html = $this->engine()->render('child', ['collector' => $collector, 'counter' => $counter]);
        self::assertStringContainsString('<head>1</head>', $html);
        self::assertStringContainsString('<p>Body</p>', $html);
        self::assertSame(1, $counter->calls);
    }

    public function testLateLazySlotAbortsWithoutOutput(): void
    {
        file_put_contents($this->root . '/late.razor.php', <<<'RAZOR'
<head><?= count($collector->freeze()->entries) ?></head>
<probe-wrap><?php $collector->require('core/pages:style'); ?></probe-wrap>
RAZOR);
        $level = ob_get_level();
        ob_start();
        try {
            $this->engine()->render('late', ['collector' => $this->collector()]);
            self::fail('Expected the late requirement to fail.');
        } catch (RazorException $failure) {
            self::assertSame($level + 1, ob_get_level());
            self::assertSame('', ob_get_contents());
            self::assertInstanceOf(AssetFailure::class, $failure->getPrevious());
            self::assertSame('asset_requirement_late', $failure->getPrevious()->getMessage());
        } finally {
            ob_end_clean();
        }
    }

    private function engine(): RazorEngine
    {
        $registry = new ComponentRegistry();
        $registry->registerPrefix('probe', ['wrap' => new class () implements ComponentInterface {
            public function render(ComponentRenderContext $context): RenderedHtml
            {
                return $context->slot('default');
            }
        }]);

        return new RazorEngine(new DefaultLocator([$this->root]), cachePath: $this->root . '/cache', components: $registry);
    }

    private function collector(): AssetCollector
    {
        $generation = str_repeat('a', 64);
        $scope = AssetScope::Public;
        $slice = AssetCatalogue::slice($generation, $scope, [[
            'id' => 'core/pages:style', 'owner' => 'core/pages', 'version' => '1', 'artifact' => str_repeat('b', 64),
            'path' => 'core/style.css', 'mime' => 'text/css', 'sha256' => str_repeat('c', 64),
            'kind' => 'stylesheet', 'scope' => 'public', 'requires' => [],
        ]]);

        return new AssetCollector(AssetCatalogue::load($slice, $generation, $scope));
    }
}
