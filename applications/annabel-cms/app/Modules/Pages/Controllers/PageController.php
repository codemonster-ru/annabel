<?php

namespace Codemonster\Cms\Modules\Pages\Controllers;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Http\Response;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\View\View;

class PageController
{
    private const PUBLIC_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'none'; object-src 'none'; base-uri 'none'; form-action 'self'",
    ];

    public function __construct(
        private PageResolver $pages,
        private SiteSettings $settings,
        private View $view,
        private AssetRuntime $assets,
    ) {
    }

    public function index(): Response
    {
        return $this->render($this->pages->home());
    }

    public function show(string $slug): Response
    {
        return $this->render($this->pages->bySlug($slug));
    }

    private function render(?Page $page): Response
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
