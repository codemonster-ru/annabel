<?php

namespace Codemonster\Cms\Modules\Pages\Controllers;

use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRenderer;
use Codemonster\Cms\Support\Publications\PublishedPublications;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeFailure;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemeRenderer;
use Codemonster\Cms\Support\Themes\ThemeResponseFailure;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Cms\Support\Themes\ThemeTexts;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Razor\Components\RenderedHtml;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\RenderScope;
use Codemonster\View\View;

class PageController
{
    public const PUBLIC_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'none'; object-src 'none'; base-uri 'none'; form-action 'self'",
    ];

    public function __construct(
        private PageResolver $pages,
        private SiteSettings $settings,
        private View $view,
        private AssetRuntime $assets,
        private ThemeDeployment $deployment,
        private ThemeState $themes,
        private ThemeRenderer $renderer,
        private PublishedPublications $publications,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->render($this->pages->home(), 'home', listingPage: $request->query('page'));
    }

    public function show(Request $request, string $slug): Response
    {
        return $this->render($this->pages->bySlug($slug), 'page', listingPage: $request->query('page'));
    }

    public function rubric(Request $request, string $slug, string $rubric): Response
    {
        return $this->render($this->pages->bySlug($slug), 'page', listingPage: $request->query('page'), rubric: $rubric);
    }

    /** @param array<string,mixed>|null $preview */
    public function render(
        ?Page $page,
        string $surface,
        ?array $preview = null,
        mixed $listingPage = null,
        ?string $rubric = null,
    ): Response {
        if ($preview === null && !$this->assets->configured()) {
            if ($rubric !== null) {
                return $this->renderLocalDevelopment(null);
            }

            return $page?->content_document === null ? $this->renderLocalDevelopment($page)
                : ComponentRenderer::failure(new ComponentFailure('structured_local_generation_required', status: 503), self::PUBLIC_HEADERS, $page->id);
        }

        return RenderScope::run(fn (): Response => $this->renderInstalled($page, $surface, $preview, $listingPage, $rubric));
    }

    /** @param array<string,mixed>|null $preview */
    private function renderInstalled(?Page $page, string $surface, ?array $preview, mixed $listingPage, ?string $rubric): Response
    {
        $headers = $preview === null ? self::PUBLIC_HEADERS : [
            'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => self::PUBLIC_HEADERS['Content-Security-Policy'] . "; frame-ancestors 'none'",
        ];
        try {
            $deployment = $preview['deployment'] ?? $this->deployment->snapshot();
            $selection = $preview['selection'] ?? $this->themes->active();
            if ($selection['asset_generation'] !== $deployment['catalogue']->generation) {
                throw new ThemeFailure('theme_generation_changed');
            }
            $theme = $this->deployment->target($deployment, $selection['theme_id'], $selection['artifact_version'], $selection['artifact_digest']);
            $settings = $preview['settings'] ?? $this->themes->values($theme, $selection);
            $site = $this->settings->current();
            $locale = ThemeMetadata::locale($site->locale) === null ? 'en' : (string) $site->locale;
            $origin = (string) config('cms.origin');
            $home = $origin . '/';
            $texts = new ThemeTexts($locale, $theme['localization']['default'], $theme['localization']['catalogues']);
            $supportsComponents = in_array('content.components-v1', $theme['requires'], true);
            $registry = null;
            $document = null;
            if ($page?->content_document !== null) {
                $registry = ComponentRegistry::active(app(ModuleManager::class), $deployment['catalogue']->generation);
                $document = ComponentDocument::persisted($page->content_document, $page->content, $registry);
            }
            $hasFeed = $page !== null && $document !== null && $preview === null && $supportsComponents
                && in_array(PublishedPublications::FEED, array_column($document->blocks, 'type'), true);
            $listing = $hasFeed ? $this->publications->listing($page->slug, $rubric, $listingPage) : null;
            if (($hasFeed || $rubric !== null) && $listing === null) {
                $page = null;
            }
            $surface = $page === null ? 'not-found' : $surface;
            $url = $page === null ? null : $origin . ($listing['canonicalPath'] ?? PageResolver::canonicalPath($page->slug));
            $rubricTitle = $listing['rubric']['name'] ?? null;
            $title = $page === null ? ($texts->localeFor('error.not-found') === null ? 'Page not found' : $texts->get('error.not-found'))
                : ($rubricTitle ?? ($page->meta_title ?: $page->title));
            $entry = match ($surface) {
                'not-found' => 'error.not-found',
                'home' => isset($theme['views']['page.home']) ? 'page.home' : 'page.content',
                default => 'page.content',
            };
            $collector = null;
            $content = (object) ['kind' => 'plain-text', 'text' => $page?->content];
            $publication = $page?->id !== null && $preview === null && $supportsComponents
                ? $this->publications->detail($page->id)
                : null;
            if ($page !== null && $supportsComponents && ($document !== null || $publication !== null)) {
                $collector = $this->assets->collector(AssetScope::Public, $theme, $deployment['catalogue']);
                $heading = '';
                if ($publication !== null) {
                    $collector->require('core/pages:components');
                    $heading = $this->view->render('pages::publication-heading', ['publication' => $publication]);
                }
                $fragment = $document === null || $registry === null
                    ? '<p class="annabel-content-text">' . htmlspecialchars($page->content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
                    : app(ComponentRenderer::class)->render(
                        $document,
                        $registry,
                        $locale,
                        $collector,
                        $preview === null ? 'public' : 'theme-preview',
                        maxBytes: ComponentDocument::HTML_BYTES - strlen($heading),
                        publications: $listing,
                    )->value();
                if (strlen($heading) + strlen($fragment) > ComponentDocument::HTML_BYTES) {
                    throw new ComponentFailure('component_output_limit', status: 503);
                }
                $content = (object) ['kind' => 'components-v1', 'html' => RenderedHtml::fromTrustedString($heading . $fragment)];
            }
            $data = [
                'site' => (object) ['name' => (string) $site->site_name, 'locale' => $locale, 'homeUrl' => $home],
                'page' => $page === null ? null : (object) ['title' => $rubricTitle ?? $page->title, 'slug' => $page->slug, 'url' => $url,
                    'content' => $content],
                'meta' => (object) ['title' => $title . ' | ' . $site->site_name, 'canonicalUrl' => $url,
                    'description' => $rubricTitle !== null || trim((string) $page?->meta_description) === '' ? null : $page->meta_description],
                'context' => (object) ['surface' => $surface, 'themeId' => $theme['id'], 'isPreview' => $preview !== null],
                'settings' => $settings,
                'texts' => $texts,
                'uiMode' => in_array($settings['colorModeDefault'] ?? null, ['light', 'dark', 'system'], true) ? $settings['colorModeDefault'] : 'system',
            ];

            $html = $this->renderer->render(
                $deployment['catalogue'],
                $theme,
                $entry,
                $data,
                $preview !== null,
                $collector,
                $content->kind === 'components-v1' ? ComponentDocument::HTML_BYTES : null,
            );

            return new Response($html, $page === null ? 404 : 200, $headers);
        } catch (ComponentFailure $error) {
            return ComponentRenderer::failure($error, $headers, $page?->id);
        } catch (ThemeFailure|ThemeResponseFailure|AssetFailure|QueryException $error) {
            return ThemeRenderer::failure($error, $headers);
        }
    }

    private function renderLocalDevelopment(?Page $page): Response
    {
        $site = $this->settings->current();

        if (!$page instanceof Page) {
            return new Response($this->view->render('pages::not-found', [
                'title' => 'Page not found',
                'site' => $site,
            ]), 404, self::PUBLIC_HEADERS);
        }

        try {
            $collector = $this->assets->configured() ? $this->assets->collector(AssetScope::Public) : null;
            $collector?->require('core/pages:styles', 'core/pages:icon');

            return new Response($this->view->render('pages::show', [
                'title' => $page->title,
                'meta_title' => $page->meta_title ?: $page->title,
                'meta_description' => $page->meta_description,
                'content' => $page->content,
                'site' => $site,
                'asset_collector' => $collector,
            ]), 200, self::PUBLIC_HEADERS);
        } catch (AssetFailure $failure) {
            return AssetRuntime::failure($failure, self::PUBLIC_HEADERS);
        } catch (RazorException $failure) {
            if ($failure->getPrevious() instanceof AssetFailure) {
                return AssetRuntime::failure($failure->getPrevious(), self::PUBLIC_HEADERS);
            }
            throw $failure;
        }
    }
}
