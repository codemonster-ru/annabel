<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Cms\Support\Components\ComponentRenderer;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemeRenderer;
use Codemonster\Cms\Support\Themes\ThemeResponseFailure;
use Codemonster\Http\Response;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Components\ComponentRenderContext;
use Codemonster\Razor\Components\Contracts\ComponentInterface;
use Codemonster\Razor\Components\RenderedHtml;
use Codemonster\View\View;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class FailureDiagnosticsTest extends TestCase
{
    public function testAssetAndComponentResponsesCorrelateWithoutRawDetails(): void
    {
        $this->capture(function (string $log): void {
            $marker = '/private/local/diagnostic-only';
            $asset = AssetRuntime::failure(new AssetFailure('asset_failure ' . $marker), ['Retry-After' => '60']);
            $component = ComponentRenderer::failure(new ComponentFailure(
                $marker,
                status: 503,
                previous: new RuntimeException($marker),
                diagnostics: [
                    'component' => 'example/card', 'version' => '1.0.0', 'digest' => str_repeat('a', 64),
                    'source' => ['file' => $marker, 'line' => 42, 'precision' => 'at'],
                    'boundary' => $marker, 'additional' => $marker,
                ],
            ), [], 'private-page-fixture');
            $records = file_get_contents($log);
            self::assertIsString($records);
            $assetRecord = $this->correlate($asset, 'Required frontend resources are unavailable.', 503, 'asset_generation_unavailable', $records, 'Annabel asset resolution');
            $componentRecord = $this->correlate($component, 'Page content is unavailable.', 503, 'content_unavailable', $records, 'Annabel component');
            self::assertSame('60', $asset->getHeaderLine('Retry-After'));
            self::assertSame(AssetFailure::class, $assetRecord['class']);
            self::assertSame('example/card', $componentRecord['component']);
            self::assertSame(RuntimeException::class, $componentRecord['cause']);
            self::assertNull($componentRecord['source']);
            self::assertNull($componentRecord['boundary']);
            self::assertStringNotContainsString($marker, $records);
            self::assertStringNotContainsString('private-page-fixture', $records);
        });
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testThemeRenderingKeepsD5SourceLinesWithoutAbsolutePaths(): void
    {
        $this->capture(function (string $log): void {
            $root = dirname($log);
            new Application($root, new View());
            $relative = 'views/page.razor.php';
            $themeRoot = $root . '/resources/themes/system';
            mkdir($themeRoot . '/views', 0700, true);
            $generation = str_repeat('a', 64);
            $catalogue = AssetCatalogue::load(AssetCatalogue::slice($generation, AssetScope::Public, []), $generation, AssetScope::Public);
            $components = new ComponentRegistry();
            $components->registerPrefix('cm', [
                'card' => new class () implements ComponentInterface {
                    public function render(ComponentRenderContext $context): RenderedHtml
                    {
                        return RenderedHtml::fromTrustedString($context->slot('header')->value() . $context->slot('default')->value());
                    }
                },
            ]);
            $renderer = new ThemeRenderer(new AssetRuntime($this->createStub(ModuleManager::class)), $components);

            foreach ([
                ["<cm-card>\n2\n</cm-card>\n4\n@include()\n", 5],
                ["1\n<cm-card>\n3\n4\n@include()\n</cm-card>", 5],
                ["<cm-card>\n<cm-card>\n<razor-slot name=\"header\">\n4\n@if()\n</razor-slot>\n</cm-card>\n</cm-card>", 5],
                ["line 1\n{{\n    strlen([])\n}}", 3],
            ] as [$source, $line]) {
                file_put_contents($themeRoot . '/' . $relative, $source);
                $digest = hash('sha256', $source);
                $definition = [
                    'id' => ThemeMetadata::SYSTEM, 'version' => '1.0.0', 'digest' => $digest,
                    'views' => ['page.content' => ['path' => $relative, 'sha256' => $digest]],
                ];
                try {
                    $renderer->render($catalogue, $definition, 'page.content', []);
                    self::fail('Expected theme render failure');
                } catch (ThemeResponseFailure $error) {
                    $response = ThemeRenderer::failure($error, []);
                }
                $records = file_get_contents($log);
                self::assertIsString($records);
                $record = $this->correlate($response, 'The page could not be rendered.', 500, 'theme_render_failed', $records, 'Annabel theme render');
                self::assertSame('page.content', $record['entry']);
                self::assertSame([['name' => 'page.content', 'file' => $relative]], $record['boundaries']);
                self::assertSame(['file' => $relative, 'line' => $line, 'precision' => 'at'], $record['source']);
                self::assertStringNotContainsString($root, $records);
            }
        });
    }

    /** @param callable(string):void $check */
    private function capture(callable $check): void
    {
        $base = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();
        $root = $base . '/annabel-private-diagnostics-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $log = $root . '/php-error.log';
        $previousLog = ini_set('error_log', $log);
        try {
            $check($log);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            $fixture = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            /** @var SplFileInfo $entry */
            foreach ($fixture as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    /** @return array<string,mixed> */
    private function correlate(Response $response, string $body, int $status, string $code, string $records, string $event): array
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($body, $response->getContent());
        self::assertSame($code, $response->getHeaderLine('X-Annabel-Error-Code'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        $reference = $response->getHeaderLine('X-Annabel-Reference');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $reference);
        self::assertSame(1, preg_match('~' . preg_quote($event, '~') . ' (\{"ref":"' . $reference . '"[^\r\n]*\})~', $records, $match));
        $entry = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($entry);
        self::assertSame($status, $entry['status']);

        return $entry;
    }
}
