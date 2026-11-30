<?php

namespace Codemonster\Cms\Modules\Pages\Controllers;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Http\Response;
use Codemonster\View\View;

class PageController
{
    private const PUBLIC_HEADERS = [
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'none'; object-src 'none'; base-uri 'none'; form-action 'self'",
    ];

    public function __construct(
        private PageResolver $pages,
        private SiteSettings $settings,
        private View $view,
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

        return new Response($this->view->render('pages::show', [
            'title' => $page->title,
            'meta_title' => $page->meta_title ?: $page->title,
            'meta_description' => $page->meta_description,
            'content' => $page->content,
            'site' => $site,
        ]), 200, self::PUBLIC_HEADERS);
    }
}
