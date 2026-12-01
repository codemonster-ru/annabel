<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Themes;

use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeFailure;
use Codemonster\Cms\Support\Themes\ThemeLocator;
use Codemonster\Cms\Support\Themes\ThemeSettings;
use Codemonster\Cms\Support\Themes\ThemeTexts;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\RazorEngine;
use PHPUnit\Framework\TestCase;

final class ThemeContractsTest extends TestCase
{
    public function testFixturesUseIndependentExactRootsAndCompatibleDefaults(): void
    {
        $base = dirname(__DIR__, 3) . '/fixtures/themes';
        $minimal = ThemeArtifact::prepare($base . '/minimal');
        $fieldnotes = ThemeArtifact::prepare($base . '/fieldnotes');
        self::assertTrue(ThemeArtifact::compatible($minimal, '1.1.0'));
        self::assertSame('example/minimal', $minimal['id']);
        self::assertArrayNotHasKey('page.home', $minimal['views']);
        self::assertSame('example/fieldnotes', $fieldnotes['id']);
        self::assertArrayHasKey('page.home', $fieldnotes['views']);
        self::assertArrayHasKey('partials.header', $fieldnotes['views']);
        self::assertNotSame($minimal['digest'], $fieldnotes['digest']);
        self::assertSame('paper', ThemeSettings::values($fieldnotes['schema'], [])['palette']);

        $catalogues = $fieldnotes['localization']['catalogues'];
        $ru = new ThemeTexts('ru-Cyrl-RU', 'en', $catalogues);
        self::assertSame('ru', $ru->localeFor('error.not-found'));
        self::assertSame('Страница не найдена', $ru->get('error.not-found'));
        self::assertSame('en', (new ThemeTexts('de-DE', 'en', $catalogues))->localeFor('error.not-found'));
        self::assertSame('Вы читаете сайт «{other}».', $ru->get('home.about-text', ['name' => '{other}', 'other' => 'ignored']));
    }

    public function testDuplicateDecodedJsonKeyIsRejected(): void
    {
        $this->expectExceptionMessage('duplicate_metadata_key');
        StrictJson::decode('{"schemaVersion": 1, "schemaVersi\u006fn": 1}', 16);
    }

    public function testLongJsonStringsStillAllowExactDuplicateKeyDetection(): void
    {
        $plain = str_repeat('x', 98304);
        $escaped = str_repeat('"\\{}[]:', 12000);
        $json = json_encode(['plain' => $plain, 'escaped' => $escaped], JSON_THROW_ON_ERROR);
        self::assertSame($escaped, StrictJson::decode($json, 16)->escaped);

        $this->expectExceptionMessage('duplicate_metadata_key');
        StrictJson::decode(substr($json, 0, -1) . ', "\u0070lain": null}', 16);
    }

    public function testUnknownThemeSettingsAreRejected(): void
    {
        $theme = ThemeArtifact::prepare(dirname(__DIR__, 3) . '/fixtures/themes/fieldnotes');
        $this->expectExceptionMessage('theme_settings_key_unknown');
        ThemeSettings::values($theme['schema'], ['valueOutsideSchema' => 'invalid']);
    }

    public function testThemeLocatorChecksExactFileBytes(): void
    {
        $root = dirname(__DIR__, 3) . '/fixtures/themes/minimal';
        $locator = new ThemeLocator($root, ['page.content' => ['path' => 'views/page.razor.php', 'sha256' => str_repeat('0', 64)]]);
        $this->expectExceptionMessage('theme_file_unavailable');
        $locator->resolve('page.content', 'razor.php');
    }

    public function testThemeLocatorRejectsGlobalNamespaceAndBoundsIncludes(): void
    {
        $base = sys_get_temp_dir() . '/annabel-theme-' . bin2hex(random_bytes(8));
        mkdir($base, 0700);
        $root = realpath($base);
        self::assertIsString($root);
        $file = $root . '/cycle.razor.php';
        $data = "@include('partials.cycle')";
        file_put_contents($file, $data);
        $locator = new ThemeLocator($root, ['partials.cycle' => ['path' => 'cycle.razor.php', 'sha256' => hash('sha256', $data)]]);
        try {
            try {
                $locator->resolve('admin::cycle', 'razor.php');
                self::fail('Namespaced lookup succeeded.');
            } catch (ThemeFailure $error) {
                self::assertSame('theme_template_undeclared', $error->getMessage());
            }
            $engine = new RazorEngine($locator, cachePath: $root);
            try {
                $engine->render('partials.cycle');
                self::fail('Recursive include did not terminate.');
            } catch (RazorException $error) {
                self::assertSame('theme_render_resolution_limit', $error->getPrevious()?->getMessage());
                self::assertCount(64, $locator->boundaries());
            }
        } finally {
            foreach (glob($root . '/*.php') ?: [] as $temporaryFile) {
                unlink($temporaryFile);
            }
            rmdir($root);
        }
    }

    public function testOnlyExactSelectedOwnerCanRequestItsAssets(): void
    {
        $gen = str_repeat('1', 64);
        $digest = str_repeat('2', 64);
        $a = $this->entry('theme/vendor/alpha', $digest);
        $b = $this->entry('theme/vendor/bravo', $digest);
        $catalogue = AssetCatalogue::load(AssetCatalogue::slice($gen, AssetScope::Public, [$a, $b], $digest), $gen, AssetScope::Public);
        $owners = [$a['owner'] => ['version' => $a['version'], 'digest' => $digest]];
        $collector = new AssetCollector($catalogue, $owners);
        $collector->require($a['id'], $a['id']);
        self::assertCount(1, $collector->freeze()->entries);
        $other = new AssetCollector($catalogue, $owners);
        $other->require($b['id']);
        $this->expectException(AssetFailure::class);
        $other->freeze();
    }

    public function testCrossThemeDependencyCannotEnterCatalogue(): void
    {
        $digest = str_repeat('a', 64);
        $owner = $this->entry('theme/vendor/alpha', $digest);
        $other = $this->entry('theme/vendor/bravo', $digest);
        $owner['requires'] = [$other['id']];
        $this->expectExceptionMessage('asset_theme_dependency_forbidden');
        AssetCatalogue::load(AssetCatalogue::slice($digest, AssetScope::Public, [$owner, $other], $digest), $digest, AssetScope::Public);
    }

    /**
     * @return array{id:string,owner:string,path:string,scope:string,version:string,artifact:string,mime:string,sha256:string,kind:string,requires:list<string>,cohort:string}
     */
    private function entry(string $owner, string $digest): array
    {
        return ['id' => $owner . ':style', 'owner' => $owner, 'path' => $owner . '/style.css',
            'scope' => 'public', 'version' => '1.0.0', 'artifact' => $digest, 'mime' => 'text/css', 'sha256' => $digest,
            'kind' => 'stylesheet', 'requires' => [], 'cohort' => 'ui-razor/2.0.0'];
    }
}
