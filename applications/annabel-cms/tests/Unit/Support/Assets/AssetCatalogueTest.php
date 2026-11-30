<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Assets;

use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRenderer;
use Codemonster\Cms\Support\Assets\AssetScope;
use PHPUnit\Framework\TestCase;

final class AssetCatalogueTest extends TestCase
{
    private const GENERATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OWNER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const CSS = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public function testDiamondOrderingFreezeAndSequentialIsolation(): void
    {
        $catalogue = $this->catalogue([
            $this->entry('core/pages:base'),
            $this->entry('core/pages:first', ['core/pages:base']),
            $this->entry('core/pages:second', ['core/pages:base']),
            $this->entry('core/pages:top', ['core/pages:first', 'core/pages:second']),
        ]);
        $collector = new AssetCollector($catalogue);
        $collector->require('core/pages:top', 'core/pages:second', 'core/pages:top');
        $plan = $collector->freeze();
        self::assertSame($plan, $collector->freeze());
        self::assertSame(
            ['core/pages:base', 'core/pages:first', 'core/pages:second', 'core/pages:top'],
            array_map(static fn ($entry) => $entry->id, $plan->entries),
        );
        self::assertSame([], (new AssetCollector($catalogue))->freeze()->entries);
        $html = (new AssetRenderer())->head($plan);
        self::assertSame(4, substr_count($html, '<link '));
        self::assertStringContainsString('integrity="sha256-', $html);
        self::assertSame('', (new AssetRenderer())->body($plan));

        $this->expectExceptionMessage('asset_requirement_late');
        $collector->require('core/pages:base');
    }

    public function testDuplicateIdAndCatalogueTamperingAreRejected(): void
    {
        $entry = $this->entry('core/pages:base');
        try {
            $this->catalogue([$entry, $entry]);
            self::fail('Expected a duplicate ID error.');
        } catch (AssetFailure $failure) {
            self::assertStringContainsString('asset_id_duplicate', $failure->getMessage());
        }

        $slice = AssetCatalogue::slice(self::GENERATION, AssetScope::Public, [$entry]);
        $slice['entries'] = [];
        $this->expectExceptionMessage('asset_catalogue_invalid');
        AssetCatalogue::load($slice, self::GENERATION, AssetScope::Public);
    }

    public function testCycleAndMissingDependencyFailClosed(): void
    {
        $catalogue = $this->catalogue([
            $this->entry('core/pages:first', ['core/pages:second']),
            $this->entry('core/pages:second', ['core/pages:first']),
            $this->entry('core/pages:missing', ['core/pages:unknown']),
        ]);
        $collector = new AssetCollector($catalogue);
        $collector->require('core/pages:first');
        try {
            $collector->freeze();
            self::fail('Expected a cycle error.');
        } catch (AssetFailure $failure) {
            self::assertSame('asset_dependency_cycle core/pages:first -> core/pages:second -> core/pages:first', $failure->getMessage());
        }

        $collector = new AssetCollector($catalogue);
        $collector->require('core/pages:missing');
        $this->expectExceptionMessage('asset_missing_or_wrong_scope core/pages:unknown');
        $collector->freeze();
    }

    public function testOptionalAssetRequiresExactActiveOwner(): void
    {
        $id = 'module/example/demo:style';
        $catalogue = $this->catalogue([$this->entry($id)]);
        $eligible = ['module/example/demo' => ['version' => '1.0.0', 'digest' => self::OWNER]];
        $collector = new AssetCollector($catalogue, $eligible);
        $collector->require($id);
        self::assertSame($id, $collector->freeze()->entries[0]->id);

        $collector = new AssetCollector($catalogue);
        $collector->require($id);
        $this->expectExceptionMessage('asset_owner_ineligible');
        $collector->freeze();
    }

    public function testOptionalAssetCannotEnterSetup(): void
    {
        $entry = $this->entry('module/example/demo:style');
        $entry['scope'] = 'setup';
        $this->expectExceptionMessage('asset_definition_invalid');
        AssetCatalogue::load(AssetCatalogue::slice(self::GENERATION, AssetScope::Setup, [$entry]), self::GENERATION, AssetScope::Setup);
    }

    public function testTypedPreloadsAndScriptsAreEmittedOnlyWhenRequested(): void
    {
        $script = array_replace($this->entry('core/pages:module'), ['path' => 'core/main.mjs', 'mime' => 'text/javascript', 'kind' => 'module-script']);
        $scriptHint = array_replace($script, ['id' => 'core/pages:module-hint', 'kind' => 'modulepreload']);
        $font = array_replace($this->entry('core/pages:font'), ['path' => 'core/main.woff2', 'mime' => 'font/woff2', 'kind' => 'font']);
        $classic = array_replace($script, ['id' => 'core/pages:classic', 'kind' => 'classic-script']);
        $catalogue = $this->catalogue([$script, $scriptHint, $font, $classic]);
        $collector = new AssetCollector($catalogue);
        $collector->require('core/pages:module-hint', 'core/pages:font', 'core/pages:module', 'core/pages:classic');
        $renderer = new AssetRenderer();
        $plan = $collector->freeze();
        self::assertStringContainsString('rel="modulepreload"', $renderer->head($plan));
        self::assertStringContainsString('as="font" type="font/woff2" crossorigin="anonymous"', $renderer->head($plan));
        self::assertStringContainsString('<script type="module"', $renderer->body($plan));
        self::assertStringContainsString(' defer integrity=', $renderer->body($plan));
        self::assertSame('', $renderer->head((new AssetCollector($catalogue))->freeze()));
    }

    public function testBootJsonIsInertAndLossless(): void
    {
        $input = ['name' => '</script><script>alert(1)</script>', 'locale' => 'Русский', 'csrfToken' => 'a&b'];
        $json = AssetRenderer::bootJson($input);
        self::assertStringNotContainsString('<', $json);
        self::assertStringNotContainsString('&', $json);
        self::assertSame($input, json_decode($json, true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $requires
     *
     * @return array<string, mixed>
     */
    private function entry(string $id, array $requires = []): array
    {
        return [
            'id' => $id, 'owner' => strstr($id, ':', true), 'version' => '1.0.0', 'artifact' => self::OWNER,
            'path' => 'core/' . substr($id, strpos($id, ':') + 1) . '.css', 'mime' => 'text/css',
            'sha256' => self::CSS, 'kind' => 'stylesheet', 'scope' => 'public', 'requires' => $requires,
        ];
    }

    /** @param list<array<string, mixed>> $entries */
    private function catalogue(array $entries): AssetCatalogue
    {
        return AssetCatalogue::load(AssetCatalogue::slice(self::GENERATION, AssetScope::Public, $entries), self::GENERATION, AssetScope::Public);
    }
}
