<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminPages\Controllers;

use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRenderer;
use Codemonster\Cms\Support\Components\ComponentSchema;
use Codemonster\Cms\Support\Components\ContentPreview;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\WriteRevision;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Razor\RenderScope;

final readonly class ContentPreviewController
{
    public function __construct(
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private ModuleManager $modules,
        private SiteSettings $settings,
        private ComponentRenderer $renderer,
    ) {
    }

    public function show(Request $request, ?string $id = null): Response
    {
        if (config('cms.content_preview_qualified') !== true) {
            return ContentPreview::unavailable(404);
        }
        $origin = config('cms.origin');
        $user = $this->users->current(forceRefresh: true);
        if (!is_string($origin) || $origin === '' || $request->header('Origin') !== $origin
            || $user === null || $this->authorization->denies($user, 'admin.access')) {
            return ContentPreview::unavailable(403);
        }
        $page = $id === null ? null : Page::find($id);
        if ($id !== null && !$page instanceof Page) {
            return ContentPreview::unavailable(404);
        }
        if ($page === null ? $this->authorization->denies($user, 'pages.create')
            : $this->authorization->denies($user, 'pages.update', $page)) {
            return ContentPreview::unavailable(403);
        }
        if ($page !== null) {
            $revision = WriteRevision::expected($request);
            if ($revision === null || $revision !== $page->revision) {
                return ContentPreview::unavailable($revision === null ? 422 : 409);
            }
        }
        $title = $request->input('title');
        $raw = $request->input('content_document');
        if (!ComponentSchema::text($title, 1, 1020) || !is_string($raw)) {
            return ContentPreview::unavailable(422);
        }
        try {
            $registry = ComponentRegistry::active($this->modules);
            $document = ComponentDocument::validate($raw, $registry);
            ComponentDocument::projection($document, $registry);
            $locale = ThemeMetadata::locale($this->settings->current()->locale) ?? 'en';
            $fragment = RenderScope::run(fn () => $this->renderer->render(
                $document,
                $registry,
                $locale,
                null,
                'content-preview',
                ContentPreview::fragmentBudget($title, $locale),
            ));

            return ContentPreview::response($title, $locale, $fragment);
        } catch (ComponentFailure $error) {
            return $error->status === 422 ? ContentPreview::unavailable(422)
                : ComponentRenderer::failure($error, ContentPreview::headers(), $page?->id);
        }
    }
}
