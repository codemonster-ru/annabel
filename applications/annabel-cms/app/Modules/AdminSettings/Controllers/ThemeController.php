<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminSettings\Controllers;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Cms\Support\Lifecycle\ExtensionLifecycleCoordinator;
use Codemonster\Cms\Support\SessionRequestLock;
use Codemonster\Cms\Support\Themes\ThemeAdministration;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeAuthority;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeFailure;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemePreview;
use Codemonster\Cms\Support\Themes\ThemeRegistry;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Cms\Support\Themes\ThemeTexts;
use Codemonster\Cms\Support\WriteRevision;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

final readonly class ThemeController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];
    private const PAGE_PICKER_SIZE = 20;

    public function __construct(
        private AdminScreenRendererInterface $admin,
        private ThemeAuthority $authority,
        private ThemeAdministration $administration,
        private ThemeDeployment $deployment,
        private ThemeState $state,
        private ThemePreview $preview,
    ) {
    }

    public function index(): Response
    {
        return $this->admin->renderAuthenticated('admin.appearance.themes');
    }

    public function data(): Response
    {
        $actor = $this->authority->actor('themes.view');
        $locale = InterfaceLocale::admin($actor->adminLocale);
        try {
            $deployment = $this->deployment->snapshot();
            $current = $this->state->active();
            $themes = [];
            foreach ($deployment['themes'] as $theme) {
                $id = $theme['id'];
                $image = $theme['preview'];
                $available = ThemeArtifact::compatible($theme, (string) config('cms.version'));
                $status = $available ? 'available' : 'incompatible';
                $snapshot = null;
                $values = [];
                if ($available) {
                    try {
                        $this->deployment->target($deployment, $id, $theme['version'], $theme['digest']);
                        $snapshot = $this->state->snapshot($theme);
                        $values = $this->state->values($theme, $snapshot);
                    } catch (ThemeFailure) {
                        $status = 'unavailable';
                    }
                }
                $texts = new ThemeTexts($locale, $theme['localization']['default'], $theme['localization']['catalogues']);
                $metadata = $theme['metadata'];
                foreach (['name', 'description'] as $key) {
                    if ($texts->localeFor('theme.' . $key) !== null) {
                        $metadata[$key] = $texts->get('theme.' . $key);
                    }
                }
                $schema = [];
                foreach ($theme['schema'] as $field) {
                    $label = $field['labelKey'] ?? null;
                    if ($label !== null && $texts->localeFor($label) !== null) {
                        $field['label'] = $texts->get($label);
                    }
                    $schema[] = $field;
                }
                $themes[] = [
                    'structuredContent' => in_array('content.components-v1', $theme['requires'], true),
                    'id' => $id, 'version' => $theme['version'], 'digest' => $theme['digest'],
                    'system' => $id === ThemeMetadata::SYSTEM, 'status' => $status,
                    'active' => $id === $current['theme_id'] && $theme['digest'] === $current['artifact_digest'],
                    'metadata' => $metadata, 'schema' => $schema, 'settings' => (object) $values,
                    'settingsRevision' => (int) ($snapshot['revision'] ?? 0),
                    'image' => $image === null || $status !== 'available' ? null : '/admin/settings/themes/image?' . http_build_query([
                        'id' => $id, 'version' => $theme['version'], 'digest' => $theme['digest'],
                        'generation' => $deployment['catalogue']->generation,
                    ]),
                ];
            }

            return Response::json([
                'themes' => $themes, 'currentTheme' => (string) $current['theme_id'],
                'generation' => $deployment['catalogue']->generation, 'revision' => (int) $current['activation_revision'],
                'previewEnabled' => ThemePreview::origin() !== null, 'csrfToken' => csrf_token(),
                'activationPlan' => $actor->superadministrator && ExtensionLifecycleCoordinator::configured(),
            ], 200, self::HEADERS);
        } catch (AssetFailure|ThemeFailure|QueryException) {
            return Response::json(['code' => 'theme_unavailable'], 503, self::HEADERS);
        }
    }

    public function publishedPages(Request $request): Response
    {
        $this->authority->actor('themes.settings.update');
        $number = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1_000_000],
        ]) ?: 1;
        $input = $request->query('q');
        $term = is_string($input) && mb_check_encoding($input, 'UTF-8')
            ? mb_substr(trim($input), 0, 120, 'UTF-8') : '';

        try {
            $query = Page::published();
            $builder = $query->getBuilder()
                ->select('pages.title', 'pages.slug')
                ->orderBy('pages.title')
                ->orderBy('pages.id');
            if ($term !== '') {
                $pattern = '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $builder->whereRaw("(pages.title LIKE ? ESCAPE '!' OR pages.slug LIKE ? ESCAPE '!')", [$pattern, $pattern]);
            }
            $page = $query->paginate(self::PAGE_PICKER_SIZE, $number);
        } catch (QueryException) {
            return Response::json(['code' => 'published_pages_unavailable'], 503, self::HEADERS);
        }

        $data = [];
        foreach ($page['data'] as $entry) {
            $data[] = ['title' => $entry->title, 'path' => PageResolver::canonicalPath($entry->slug)];
        }

        return Response::json([
            'data' => $data, 'current_page' => $page['current_page'],
            'per_page' => $page['per_page'], 'total' => $page['total'],
        ], 200, self::HEADERS);
    }

    public function image(Request $request): Response
    {
        try {
            $identity = $this->identity($request, query: true);
            $deployment = $this->deployment->snapshot();
            $theme = $this->deployment->target($deployment, $identity['id'], $identity['version'], $identity['digest']);
            if ($theme['preview'] === null || $identity['generation'] !== $deployment['catalogue']->generation) {
                return new Response('', 404, self::HEADERS);
            }
            $path = ThemeArtifact::verify((new ThemeRegistry(base_path()))->root($theme), $theme['preview']['path'], $theme['preview']['sha256']);
            $type = ThemeArtifact::preview($path);
            $contents = file_get_contents($path);
            if (!is_string($contents)) {
                return new Response('', 404, self::HEADERS);
            }

            return new Response($contents, 200, self::HEADERS + ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox"]);
        } catch (AssetFailure|ThemeFailure|HttpException) {
            return new Response('', 404, self::HEADERS);
        }
    }

    public function activationPlan(Request $request): Response
    {
        try {
            return Response::json(
                app(ExtensionLifecycleCoordinator::class)->previewTheme($this->identity($request, query: true)),
                200,
                self::HEADERS,
            );
        } catch (AssetFailure|ThemeFailure|QueryException) {
            return Response::json(['code' => 'theme_unavailable'], 503, self::HEADERS);
        }
    }

    public function write(Request $request, string $operation): Response
    {
        $this->requireOrigin($request, '/admin/settings/themes/' . $operation);
        $revision = WriteRevision::expected($request);
        $settingsRevision = $this->revision($request->input('settings_revision'));
        $restoreRevision = $request->input('restore_revision') === null ? null : $this->revision($request->input('restore_revision'), 1);
        if ($revision === null || $settingsRevision === null || ($request->input('restore_revision') !== null && $restoreRevision === null)) {
            return WriteRevision::required();
        }
        try {
            if ($operation === 'activate' && ExtensionLifecycleCoordinator::configured()) {
                $confirmation = $request->input('confirmation');
                if (!is_string($confirmation) || $restoreRevision !== null) {
                    return Response::json(['code' => 'extension_plan_required'], 409, self::HEADERS);
                }

                return Response::json(app(ExtensionLifecycleCoordinator::class)->applyTheme(
                    $this->identity($request),
                    $revision,
                    $settingsRevision,
                    $confirmation,
                ), 200, self::HEADERS);
            }
            $this->administration->write(
                $operation,
                $this->identity($request),
                $revision,
                $settingsRevision,
                $operation === 'save' ? $this->settings($request) : [],
                in_array($operation, ['activate', 'restore'], true) ? $restoreRevision : null,
            );

            return Response::json(['code' => 'theme_operation_complete'], 200, self::HEADERS);
        } catch (AssetFailure|QueryException) {
            return Response::json(['code' => 'theme_unavailable'], 503, self::HEADERS);
        } catch (ThemeFailure $error) {
            $invalid = in_array($error->getMessage(), ['theme_settings_key_unknown', 'theme_settings_value_invalid',
                'theme_settings_snapshot_limit', 'theme_metadata_text_invalid'], true);

            return Response::json(['code' => $invalid ? 'theme_settings_invalid' : 'theme_unavailable'], $invalid ? 422 : 503, self::HEADERS);
        }
    }

    public function handoff(Request $request): Response
    {
        $this->requireOrigin($request, '/admin/settings/themes/preview');
        $origin = ThemePreview::origin();
        $revision = $this->revision($request->input('settings_revision'));
        if ($origin === null || $revision === null) {
            throw new HttpException(422);
        }
        try {
            $token = $this->preview->issue(
                $this->identity($request),
                $revision,
                $this->settings($request),
                $request->getCookieParams()[SessionRequestLock::COOKIE_NAME] ?? null,
            );
        } catch (ThemeFailure|AssetFailure) {
            throw new HttpException(422, 'The theme preview is unavailable.');
        }
        $locale = InterfaceLocale::admin($this->authority->actor('themes.preview')->adminLocale);
        $label = $locale === 'ru' ? 'Открыть предварительный просмотр' : 'Open interactive preview';
        $action = htmlspecialchars($origin . '/preview/handoff', ENT_QUOTES, 'UTF-8');
        $body = '<!doctype html><html lang="' . $locale . '"><meta charset="utf-8"><title>' . $label . '</title><main><h1>' . $label
            . '</h1><form method="post" action="' . $action . '"><input type="hidden" name="handoff" value="' . $token
            . '"><button type="submit">' . $label . '</button></form></main></html>';

        // This credential-free bridge must send an Origin header with the cross-origin form POST.
        return new Response($body, 200, self::HEADERS + [
            'Content-Type' => 'text/html; charset=UTF-8', 'Referrer-Policy' => 'origin', 'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action " . $origin,
        ]);
    }

    /** @return array{id:string,version:string,digest:string,generation:string} */
    private function identity(Request $request, bool $query = false): array
    {
        $id = $query ? $request->query('id') : $request->input('id');
        $version = $query ? $request->query('version') : $request->input('version');
        $digest = $query ? $request->query('digest') : $request->input('digest');
        $generation = $query ? $request->query('generation') : $request->input('generation');
        if (!ThemeMetadata::id($id) || !ThemeMetadata::version($version) || !AssetRules::validDigest($digest) || !AssetRules::validDigest($generation)) {
            throw new HttpException(422, 'The theme identity is invalid.');
        }

        return compact('id', 'version', 'digest', 'generation');
    }

    /** @return array<string,mixed> */
    private function settings(Request $request): array
    {
        $value = $request->input('settings', '{}');
        if (!is_string($value) || strlen($value) > 16384 || !str_starts_with(ltrim($value), '{')) {
            throw new HttpException(422, 'The theme settings are invalid.');
        }
        try {
            return \Codemonster\Cms\Support\StrictJson::decode($value, 16, associative: true);
        } catch (\RuntimeException) {
            throw new HttpException(422, 'The theme settings are invalid.');
        }
    }

    private function revision(mixed $value, int $minimum = 0): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);

        return $parsed === false ? null : $parsed;
    }

    private function requireOrigin(Request $request, string $path): void
    {
        $expected = Ingress::authority(config('cms.origin'));
        if ($expected === null || Ingress::authority($request->header('Origin')) !== $expected || $request->uri() !== $path) {
            throw new HttpException(403);
        }
    }
}
