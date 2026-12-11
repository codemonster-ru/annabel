<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Components;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Pages\Controllers\PageController;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Cms\Support\Components\ComponentLocator;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRenderer;
use Codemonster\Cms\Support\Components\ComponentSchema;
use Codemonster\Cms\Support\Components\ComponentTexts;
use Codemonster\Cms\Support\Components\ComponentTransport;
use Codemonster\Cms\Support\Components\ContentPreview;
use Codemonster\Cms\Support\Components\RichText;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Cms\Support\Publications\PublishedPublications;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Cms\Tests\Support\IndependentParticipation;
use Codemonster\Database\DatabaseManager;
use Codemonster\Env\Env;
use Codemonster\Http\Request;
use Codemonster\Razor\Components\RenderedHtml;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ComponentContractsTest extends TestCase
{
    private string $sandbox;
    private string $temporary;
    private string $generation;
    private string $registryHash;
    private ComponentRegistry $registry;

    protected function setUp(): void
    {
        $this->sandbox = realpath(sys_get_temp_dir()) . '/annabel-components-' . bin2hex(random_bytes(8));
        $this->temporary = $this->sandbox . '/release';
        self::assertTrue(mkdir($this->temporary . '/resources/components', 0700, true));
        $base = dirname(__DIR__, 4);
        $source = $base . '/resources/components';
        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($tree as $entry) {
            $path = $this->temporary . '/resources/components/' . substr($entry->getPathname(), strlen($source) + 1);
            if ($entry->isDir()) {
                mkdir($path);
            } else {
                copy($entry->getPathname(), $path);
            }
        }
        $this->generation = str_repeat('a', 64);
        $entries = [
            $this->asset('ui/codemonster', 'styles', 'ui/styles.css'),
            $this->asset('core/pages', 'components', 'core/components.css'),
            $this->asset('core/pages', 'disclosure', 'core/disclosure.mjs', 'module-script'),
        ];
        $catalogue = AssetCatalogue::load(AssetCatalogue::slice($this->generation, AssetScope::Public, $entries), $this->generation, AssetScope::Public);
        $moduleRoot = $base . '/tests/fixtures/modules/content-reference';
        $ownerDigest = ArtifactIntegrity::digest($moduleRoot);
        $owner = ModuleManifest::read($moduleRoot, false, $ownerDigest);
        $componentDigest = ArtifactIntegrity::digest($moduleRoot . '/components/faq');
        file_put_contents($this->temporary . '/component-enrollment.json', ComponentDocument::encode([
            'version' => 1, 'components' => [['id' => 'example/faq', 'version' => '1.0.0', 'digest' => $componentDigest,
                'owner' => $owner->name, 'ownerVersion' => $owner->version, 'ownerDigest' => $ownerDigest, 'root' => 'components/faq']],
        ]));
        $index = $this->prepareRegistry($base, $catalogue, $ownerDigest, $owner);
        file_put_contents($this->temporary . '/component-registry.json', $index);
        $this->registryHash = hash('sha256', $index);
        $this->registry = ComponentRegistry::load($this->temporary, $this->generation, $this->registryHash, [$owner->name => $owner]);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->sandbox, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->sandbox);
    }

    private function prepareRegistry(string $source, AssetCatalogue $catalogue, string $ownerDigest, ModuleDefinition $owner): string
    {
        foreach ([$this->temporary . '/config', $this->temporary . '/storage/app/setup'] as $directory) {
            self::assertTrue(mkdir($directory, 0700, true));
        }
        foreach (['composer.lock', 'package-lock.json', 'config/cms.php'] as $file) {
            self::assertTrue(copy($source . '/' . $file, $this->temporary . '/' . $file));
        }
        $installation = bin2hex(random_bytes(16));
        (new InstallationState($this->temporary . '/storage/app/setup/installed.json'))->write([
            'version' => 1,
            'id' => $installation,
            'target' => ['host' => 'localhost', 'port' => 3306, 'database' => 'component_fixture'],
            'server' => '00000000-0000-4000-8000-000000000001',
            'plan' => hash('sha256', 'component fixture'),
            'revision' => 1,
            'generation' => 1,
            'phase' => 'installed',
        ]);

        return IndependentParticipation::provision(
            $this->temporary,
            IndependentParticipation::prepare($this->sandbox),
            fn (ModuleOperationLock $lock): string => ComponentRegistry::prepare($this->temporary, $catalogue, '1.1.0', [$ownerDigest => $owner], $lock),
        );
    }

    public function testRegistryIncludesMediaFeedAndExactOptionalComponent(): void
    {
        $definition = $this->registry->get('example/faq');
        self::assertSame(['core/pages:components', 'core/pages:disclosure'], $definition->requirements);
        $names = array_column($this->registry->editor('ru'), 'name', 'id');
        self::assertCount(11, $names);
        self::assertSame('Частые вопросы', $names['example/faq']);
        self::assertSame('Медиафайл', $names['annabel/media']);
        self::assertSame('Лента публикаций', $names['annabel/publications-feed']);

        $disabled = ComponentRegistry::load($this->temporary, $this->generation, $this->registryHash, []);
        self::assertCount(10, $disabled->editor('en'));
        $this->expectExceptionMessage('component_definition_unavailable');
        $disabled->get('example/faq');
    }

    public function testOriginalBuiltInConformanceFixtureRemainsValid(): void
    {
        $json = file_get_contents(dirname(__DIR__, 4) . '/tests/fixtures/components/built-ins.json');
        self::assertIsString($json);
        $document = ComponentDocument::validate($json, $this->registry);
        self::assertCount(8, $document->blocks);
        $projection = ComponentDocument::projection($document, $this->registry);
        self::assertStringContainsString('Home' . "\n" . '/', $projection);
        self::assertStringContainsString('Read more' . "\n" . '/pages/docs', $projection);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPublicationFeedUsesAnEscapedUiCardAndRestrictsPreview(): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 4) . '/bootstrap/app.php';
        $renderer = $app->make(ComponentRenderer::class);
        $document = ComponentDocument::validate($this->document(PublishedPublications::FEED, []), $this->registry);
        $rubric = ['name' => 'Latest <news>', 'url' => '/pages/blog/rubrics/latest'];
        $listing = [
            'allUrl' => '/pages/blog', 'canonicalPath' => '/pages/blog/rubrics/latest',
            'rubric' => $rubric, 'rubrics' => [$rubric], 'page' => 1,
            'previous' => null, 'next' => '/pages/blog/rubrics/latest?page=2',
            'cards' => [[
                'title' => 'News <test>', 'url' => '/pages/news-test', 'kind' => 'news',
                'author' => 'Author & editor', 'excerpt' => '<Summary>', 'date' => '2000-02-01T20:45:00+00:00',
                'dateLabel' => '02.02.2000 2:45 AM',
                'cover' => ['url' => '/media/' . str_repeat('a', 32), 'alt' => 'A <cover>', 'width' => 80, 'height' => 40],
                'rubrics' => [$rubric],
            ]],
        ];

        $html = $renderer->render($document, $this->registry, 'en', null, publications: $listing)->value();
        self::assertStringContainsString('cm-card', $html);
        self::assertStringContainsString('href="/pages/news-test">News &lt;test&gt;', $html);
        self::assertStringContainsString('Author &amp; editor', $html);
        self::assertStringContainsString('<time datetime="2000-02-01T20:45:00+00:00">02.02.2000 2:45 AM</time>', $html);
        self::assertStringContainsString('&lt;Summary&gt;', $html);
        self::assertStringContainsString('alt="A &lt;cover&gt;"', $html);
        self::assertStringContainsString('href="/pages/blog/rubrics/latest" aria-current="true">Latest &lt;news&gt;', $html);
        self::assertStringContainsString('rel="next" href="/pages/blog/rubrics/latest?page=2"', $html);
        self::assertStringNotContainsString('<cm-card>', $html);

        $preview = $renderer->render($document, $this->registry, 'en', null, 'content-preview', publications: $listing)->value();
        self::assertSame('<p lang="en">Published articles and news appear here.</p>', trim($preview));

        foreach (['ru', 'ru-RU'] as $locale) {
            $russian = $renderer->render($document, $this->registry, $locale, null, publications: $listing)->value();
            self::assertStringContainsString('<nav lang="ru" aria-label="Рубрики публикаций">', $russian);
            self::assertStringContainsString('<span lang="ru">Новость</span>', $russian);
            self::assertStringContainsString('lang="ru">Далее</a>', $russian);
            self::assertStringContainsString('<li lang="ru">Страница 1</li>', $russian);
        }

        $listing['previous'] = '/pages/blog/rubrics/latest';
        $listing['page'] = 2;
        $listing['cards'][] = [
            'kind' => 'article', 'title' => 'Second title', 'url' => '/pages/second', 'cover' => null,
        ] + $listing['cards'][0];
        $fallback = $renderer->render($document, $this->registry, 'ar', null, publications: $listing)->value();
        self::assertStringContainsString('<nav lang="en" aria-label="Publication rubrics">', $fallback);
        self::assertStringContainsString('<ul class="annabel-publications__links" lang="ar">', $fallback);
        self::assertStringContainsString('lang="en">All publications</a>', $fallback);
        self::assertStringContainsString('href="/pages/blog/rubrics/latest" aria-current="true">Latest &lt;news&gt;', $fallback);
        self::assertStringContainsString('<h2><a href="/pages/news-test">News &lt;test&gt;</a></h2>', $fallback);
        self::assertStringContainsString('<span>Author &amp; editor</span>', $fallback);
        self::assertStringContainsString('<p class="annabel-content-text">&lt;Summary&gt;</p>', $fallback);
        self::assertStringContainsString('<span lang="en">News</span>', $fallback);
        self::assertStringContainsString('<span lang="en">Article</span>', $fallback);
        self::assertStringContainsString('<nav lang="en" aria-label="Publication pages">', $fallback);
        self::assertStringContainsString('lang="en">Previous</a>', $fallback);
        self::assertStringContainsString('lang="en">Next</a>', $fallback);
        self::assertStringContainsString('<li lang="en">Page 2</li>', $fallback);

        $listing['cards'] = [];
        $empty = $renderer->render($document, $this->registry, 'ar', null, publications: $listing)->value();
        self::assertStringContainsString('<p lang="en">No publications yet.</p>', $empty);
        $preview = $renderer->render($document, $this->registry, 'ar', null, 'content-preview', publications: $listing)->value();
        self::assertSame('<p lang="en">Published articles and news appear here.</p>', trim($preview));
    }

    public function testComponentTextReportsTheLocaleThatSuppliesTheTranslation(): void
    {
        $definition = (object) ['texts' => (object) [
            'default' => 'en',
            'catalogues' => (object) [
                'en' => (object) ['same' => 'Default', 'default-only' => 'Welcome, {name}.'],
                'ru' => (object) ['same' => 'Основной', 'base-only' => 'Базовый'],
                'ru-ru' => (object) ['same' => 'Точный'],
            ],
        ]];
        $texts = ComponentTexts::for($definition, 'ru-RU');

        self::assertSame('ru-ru', $texts->localeFor('same'));
        self::assertSame('Точный', $texts->get('same'));
        self::assertSame('ru', $texts->localeFor('base-only'));
        self::assertSame('Базовый', $texts->get('base-only'));
        self::assertSame('en', $texts->localeFor('default-only'));
        self::assertSame('Welcome, Annabel.', $texts->get('default-only', ['name' => 'Annabel']));
        self::assertNull($texts->localeFor('missing'));
        self::assertSame('Literal fallback', $texts->get('missing', fallback: 'Literal fallback'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPublicationDetailPreservesThemeContentContractAndProjectionLimit(): void
    {
        $modern = $this->renderThemeFixture(ThemeMetadata::SYSTEM, ['content.components-v1']);
        $legacy = $this->renderThemeFixture('example/legacy', []);
        $directory = $this->sandbox . '/generations/' . $this->generation;
        self::assertTrue(mkdir($directory, 0700, true));
        $themes = AssetRules::encode(['schemaVersion' => 1, 'themes' => [$modern['id'] => $modern, $legacy['id'] => $legacy]]);
        $records = [
            $this->asset('core/pages', 'icon', 'core/icon.svg', 'icon'),
            $this->asset('core/pages', 'components', 'core/components.css'),
        ];
        $catalogue = AssetCatalogue::slice($this->generation, AssetScope::Public, $records, hash('sha256', $themes));
        file_put_contents($directory . '/themes.json', $themes);
        file_put_contents($directory . '/public.json', AssetRules::encode($catalogue));
        file_put_contents($directory . '/ready', '');
        Env::loadString("CMS_ASSET_STORE={$this->sandbox}\nCMS_ASSET_GENERATION={$this->generation}\nCMS_COMPONENT_REGISTRY_SHA256={$this->registryHash}\n");

        $app = new Application($this->temporary);
        $app->getView()->addNamespace('pages', dirname(__DIR__, 4) . '/app/Modules/Pages/views');
        $app->getContainer()->instance(ModuleManager::class, new ModuleManager($app));
        $manager = new DatabaseManager(['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']]]);
        $app->getContainer()->instance(DatabaseManager::class, $manager);
        Page::setConnectionResolver(static fn () => $manager->connection());

        db()->statement('CREATE TABLE site_settings (id INTEGER PRIMARY KEY, site_name TEXT, locale TEXT, timezone TEXT, date_format TEXT, time_format TEXT)');
        db()->statement('CREATE TABLE pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, content_document TEXT, meta_title TEXT, meta_description TEXT, is_active INTEGER, created_at TEXT, activated_at TEXT, active_from TEXT, active_until TEXT)');
        db()->statement('CREATE TABLE page_publications (page_id INTEGER PRIMARY KEY, kind TEXT, author TEXT, excerpt TEXT, cover_media_id TEXT)');
        db()->statement('CREATE TABLE theme_selection (id INTEGER PRIMARY KEY, theme_id TEXT, artifact_version TEXT, artifact_digest TEXT, asset_generation TEXT, settings_revision INTEGER, activation_revision INTEGER)');
        db()->statement('CREATE TABLE theme_setting_revisions (theme_id TEXT, artifact_digest TEXT, revision INTEGER, schema_digest TEXT, settings TEXT, created_at TEXT)');
        db()->table('site_settings')->insert([
            'id' => 1, 'site_name' => 'Fixture', 'locale' => 'en',
            'timezone' => 'Asia/Novosibirsk', 'date_format' => 'd.m.Y', 'time_format' => 'g:i A',
        ]);
        db()->table('pages')->insert([
            'id' => 1, 'slug' => 'article', 'title' => 'Article', 'content' => 'Article body', 'is_active' => 1,
            'activated_at' => '2000-02-01 20:45:00',
        ]);
        db()->table('page_publications')->insert(['page_id' => 1, 'kind' => 'article', 'author' => 'Public byline', 'excerpt' => 'An excerpt']);

        $state = $app->make(ThemeState::class);
        foreach ([$modern, $legacy] as $theme) {
            $state->save(db(), $theme, 1, []);
        }
        db()->table('theme_selection')->insert(['id' => 1] + $state->selection($modern, $this->generation, 1, 1));
        $controller = $app->make(PageController::class);
        $request = new Request('GET', '/pages/article');

        $response = $controller->show($request, 'article');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<p data-content="plain-text">Article body</p>', (string) $response->getBody());
        self::assertStringNotContainsString('Public byline', (string) $response->getBody());

        $document = $this->document('annabel/plain-text', ['text' => 'Article body']);
        db()->table('pages')->where('id', 1)->update(['content_document' => $document]);
        $response = $controller->show($request, 'article');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('annabel-publication-heading', (string) $response->getBody());
        self::assertStringContainsString('Public byline', (string) $response->getBody());
        self::assertStringContainsString('<time datetime="2000-02-01T20:45:00+00:00">02.02.2000 2:45 AM</time>', (string) $response->getBody());
        self::assertStringContainsString('Article body', (string) $response->getBody());

        db()->table('theme_selection')->where('id', 1)->update($state->selection($legacy, $this->generation, 1, 2));
        $response = $controller->show($request, 'article');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<p data-content="plain-text">Article body</p>', (string) $response->getBody());
        self::assertStringNotContainsString('Public byline', (string) $response->getBody());

        db()->table('pages')->where('id', 1)->update(['slug' => 'projection-limit']);
        ini_set('error_log', $this->sandbox . '/render.log');
        $response = $controller->show(new Request('GET', '/pages/projection-limit'), 'projection-limit');
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('The page could not be rendered.', (string) $response->getBody());
        self::assertSame('theme_render_failed', $response->getHeaderLine('X-Annabel-Error-Code'));
    }

    /**
     * @param list<string> $requires
     * @return array<string,mixed>
     */
    private function renderThemeFixture(string $id, array $requires): array
    {
        $system = $id === ThemeMetadata::SYSTEM;
        $root = $this->temporary . ($system ? '/resources/themes/system' : '/legacy-theme');
        self::assertTrue(mkdir($root . '/views', 0700, true));
        file_put_contents($root . '/theme.json', AssetRules::encode([
            'schemaVersion' => 1, 'id' => $id, 'name' => 'Publication fixture', 'version' => '1.0.0', 'requires' => $requires,
            'compatibility' => ['cmsThemeApi' => 1, 'uiRazor' => '2.0.0'],
            'templates' => ['root' => 'views', 'layout' => 'layout.razor.php', 'page' => 'page.razor.php', 'notFound' => 'not-found.razor.php'],
        ]));
        file_put_contents($root . '/views/layout.razor.php', "{{ \$assets->head() }}\n@yield('content')");
        file_put_contents($root . '/views/not-found.razor.php', '<p>Page not found</p>');
        file_put_contents($root . '/views/page.razor.php', <<<'RAZOR'
@extends('layout.default')
@section('content')
    @if ($page->content->kind === 'components-v1')
        {{ $page->content->html }}
    @else
        <p data-content="plain-text">{{ $page->content->text }}</p>
        @if ($page->slug === 'projection-limit')
            {{ str_repeat('x', 1048576) }}
        @endif
    @endif
@endsection
RAZOR);
        $definition = ThemeArtifact::prepare($root, $system);
        if (!$system) {
            $admitted = $this->temporary . '/theme-artifacts/admitted';
            self::assertTrue(mkdir($admitted, 0700, true));
            self::assertTrue(rename($root, $admitted . '/' . $definition['digest']));
        }

        return $definition;
    }

    public function testBuiltInMediaValidatesOpaqueReferenceWithTheExistingSchema(): void
    {
        $id = str_repeat('a', 32);
        $document = ComponentDocument::validate($this->document('annabel/media', ['mediaId' => $id]), $this->registry);
        self::assertSame([$id], MediaLibrary::references($document));
        self::assertSame($id, ComponentDocument::projection($document, $this->registry));
        $this->expectExceptionMessage('media_invalid_reference');
        ComponentDocument::validate($this->document('annabel/media', ['mediaId' => str_repeat('A', 32)]), $this->registry);
    }

    public function testRegistryRejectsMismatchedGeneration(): void
    {
        $this->expectExceptionMessage('component_registry_unavailable');
        ComponentRegistry::load($this->temporary, str_repeat('b', 64), $this->registryHash, []);
    }

    public function testProjectionKeepsPlainTextBytesAndRejectsDrift(): void
    {
        $plain = " \tfirst\rsecond\r\nthird\n fourth\t ";
        $input = $this->document('annabel/plain-text', ['text' => $plain]);
        $document = ComponentDocument::validate($input, $this->registry);
        self::assertSame($plain, ComponentDocument::projection($document, $this->registry));
        self::assertEquals($document, ComponentDocument::persisted(ComponentDocument::encode($document), $plain, $this->registry));
        $this->expectExceptionMessage('persisted_representation_mismatch');
        ComponentDocument::persisted(ComponentDocument::encode($document), trim($plain), $this->registry);
    }

    public function testMissingDefaultsAreValidationErrors(): void
    {
        $this->expectExceptionMessage('field_required');
        ComponentDocument::validate($this->document('annabel/heading', ['text' => 'Title']), $this->registry);
    }

    public function testHeroAndFeatureActionsMustBePaired(): void
    {
        $input = $this->document('annabel/features', ['items' => [(object) ['title' => 'Docs', 'actionLabel' => 'Read']]]);
        try {
            ComponentDocument::validate($input, $this->registry);
            self::fail('Incomplete feature action was accepted');
        } catch (ComponentFailure $error) {
            self::assertStringEndsWith('.data.items.0.actionUrl', $error->field);
        }
        $this->expectExceptionMessage('action_pair_required');
        ComponentDocument::validate($this->document('annabel/hero', ['heading' => 'Docs', 'actionUrl' => '/'], ['variant' => 'default']), $this->registry);
    }

    public function testRichTextPresenterAndProjection(): void
    {
        $rich = (object) ['nodes' => [(object) ['type' => 'p', 'children' => [
            (object) ['type' => 'text', 'text' => '<example> '], (object) ['type' => 'link', 'text' => 'Docs', 'url' => '/pages/docs'],
        ]]]];
        $input = $this->document('annabel/rich-text', ['body' => $rich]);
        $document = ComponentDocument::validate($input, $this->registry);
        self::assertSame('<example> Docs /pages/docs', ComponentDocument::projection($document, $this->registry));
        self::assertSame('<p>&lt;example&gt; <a href="/pages/docs">Docs</a></p>', RichText::html($rich, false)->value());
        self::assertSame('<p>&lt;example&gt; Docs</p>', RichText::html($rich, true)->value());
    }

    public function testLiteralIncludesAndRequestResolutionBudget(): void
    {
        $definition = $this->registry->get('annabel/plain-text');
        $locator = new ComponentLocator();
        $locator->begin($this->registry->root($definition), $definition->templates);
        for ($i = 0; $i < 16; $i++) {
            self::assertFileExists($locator->resolve('component.main', 'razor.php'));
        }
        $this->expectExceptionMessage('component_resolution_limit');
        $locator->resolve('component.main', 'razor.php');
    }

    public function testDecimalAndUrlTypeRules(): void
    {
        $schema = ComponentSchema::definition((object) ['fields' => [
            (object) ['key' => 'precise', 'type' => 'decimal', 'scale' => 3, 'required' => true, 'min' => '-1.000', 'max' => '1.101'],
        ]], false);
        $nodes = 0;
        self::assertSame('1.101', ComponentSchema::object($schema->fields, (object) ['precise' => '1.101'], 'data', $nodes)->precise);
        self::assertTrue(ComponentSchema::url('https://docs.example.com:443/path?a=1'));
        self::assertTrue(ComponentSchema::url('#section-2'));
        self::assertFalse(ComponentSchema::url('http://docs.example.com/path'));
        self::assertFalse(ComponentSchema::url('/pages/newline' . "\n"));
        $this->expectExceptionMessage('invalid_value');
        ComponentSchema::object($schema->fields, (object) ['precise' => 1.101], 'data', $nodes);
    }

    public function testStructuredTransportLimitIsCheckedBeforeCapture(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/pages/structured/101?x=1',
            'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '524288'];
        self::assertNull(ComponentTransport::rejection($server));
        $server['CONTENT_LENGTH'] = '524289';
        self::assertSame(413, ComponentTransport::rejection($server));
        unset($server['CONTENT_LENGTH']);
        self::assertSame(411, ComponentTransport::rejection($server));
        $server['REQUEST_URI'] = '/admin/pages/data/101';
        self::assertNull(ComponentTransport::rejection($server));
    }

    public function testPreviewChecksTheFinalHtml(): void
    {
        if (!class_exists(\Dom\HTMLDocument::class)) {
            self::markTestSkipped('The qualified preview uses the PHP HTML5 DOM.');
        }
        $response = ContentPreview::response('<Title>', 'en', RenderedHtml::fromTrustedString('<p>Text</p>'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1>&lt;Title&gt;</h1>', (string) $response->getBody());
        $this->expectExceptionMessage('content_preview_markup_forbidden');
        ContentPreview::response('Title', 'en', RenderedHtml::fromTrustedString('<a href="/pages/docs">Docs</a>'));
    }

    public function testPreviewFailsClosedWithoutTheHtml5Dom(): void
    {
        if (class_exists(\Dom\HTMLDocument::class)) {
            self::markTestSkipped('This checks the unavailable response without the PHP HTML5 DOM.');
        }

        try {
            ContentPreview::response('Title', 'en', RenderedHtml::fromTrustedString('<p>Text</p>'));
            self::fail('Expected Preview to require the HTML5 DOM.');
        } catch (ComponentFailure $failure) {
            self::assertSame('content_preview_html5_unavailable', $failure->getMessage());
            self::assertSame(503, $failure->status);
        }
    }

    public function testEscapedRichTextChecksRemainingOutputBytes(): void
    {
        $ast = (object) ['nodes' => [(object) ['type' => 'p', 'children' => [(object) ['type' => 'text', 'text' => '<&']]]]];
        $expected = '<p>&lt;&amp;</p>';
        self::assertSame($expected, RichText::html($ast, false, strlen($expected))->value());

        $this->expectExceptionMessage('rich_text_output_limit');
        RichText::html($ast, false, strlen($expected) - 1);
    }

    public function testPreviewAccountsForItsEscapedShellBeforeAssembly(): void
    {
        if (!class_exists(\Dom\HTMLDocument::class)) {
            self::markTestSkipped('The qualified preview uses the PHP HTML5 DOM.');
        }
        $title = 'Title <&>';
        $budget = ContentPreview::fragmentBudget($title, 'en');
        $html = '<p>' . str_repeat('x', $budget - 7) . '</p>';
        $response = ContentPreview::response($title, 'en', RenderedHtml::fromTrustedString($html));
        self::assertSame(ComponentDocument::HTML_BYTES, strlen((string) $response->getBody()));

        $this->expectExceptionMessage('content_preview_output_limit');
        ContentPreview::response($title, 'en', RenderedHtml::fromTrustedString($html . 'x'));
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $settings
     */
    private function document(string $type, array $data, array $settings = []): string
    {
        return ComponentDocument::encode(['version' => 1, 'blocks' => [[
            'id' => 'd089bc5c-b664-48fd-8e3f-bc9e6c5b9459',
            'type' => $type, 'schemaVersion' => 1, 'data' => (object) $data, 'settings' => (object) $settings,
        ]]]);
    }

    /** @return array<string,mixed> */
    private function asset(string $owner, string $name, string $path, string $kind = 'stylesheet'): array
    {
        return ['id' => $owner . ':' . $name, 'owner' => $owner, 'path' => $path,
            'scope' => 'public', 'version' => '1', 'artifact' => $this->generation, 'sha256' => $this->generation,
            'mime' => AssetRules::mime($path), 'kind' => $kind, 'requires' => []];
    }
}
