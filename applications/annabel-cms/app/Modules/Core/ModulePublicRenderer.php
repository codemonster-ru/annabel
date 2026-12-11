<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Modules\Core\Contracts\ModulePublicPage;
use Codemonster\Cms\Modules\Pages\Controllers\PageController;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentOutput;
use Codemonster\Cms\Support\FailureDiagnostics;
use Codemonster\Cms\Support\RuntimeDirectory;
use Codemonster\Http\Response;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\RazorEngine;
use Codemonster\Razor\RenderScope;
use Codemonster\View\Locator\LocatorInterface;
use Composer\InstalledVersions;
use RuntimeException;
use Throwable;

/** @internal The shell is a CMS presentation choice, independent of Module Author API. */
final readonly class ModulePublicRenderer implements ModulePublicPage
{
    private const SHARED = [
        'ui/codemonster:tokens', 'ui/codemonster:styles', 'ui/codemonster:fonts', 'ui/codemonster:utilities',
    ];

    public function __construct(
        private ModuleRequestScope $route,
        private AssetRuntime $assets,
        private ComponentRegistry $components,
        private SiteSettings $settings,
    ) {
    }

    public function render(string $view, string $title, array $data, array $assetIds = []): Response
    {
        $owner = $this->route->owner('public');
        $prefix = ModuleDefinition::permissionNamespace($owner->name) . '::';
        $entry = substr($view, strlen($prefix));
        $file = null;
        try {
            if ($owner->views === null || !str_starts_with($view, $prefix)
                || !preg_match('/\A[a-z][a-z0-9_-]*\z/D', $entry)
                || !ModuleManifestV2::label($title, 512)
            ) {
                throw new RuntimeException('module_view_invalid');
            }
            $file = ArtifactIntegrity::path($owner->path, $owner->views . '/' . $entry . '.razor.php');
            foreach ($assetIds as $id) {
                if (!is_string($id) || (!str_starts_with($id, 'module/' . $owner->name . ':') && !in_array($id, self::SHARED, true))) {
                    throw new AssetFailure('module_asset_owner_invalid');
                }
            }
            $tags = $this->assets->tags(AssetScope::Public, ...$assetIds);
            $locale = ModuleMessageCatalog::publicLocale($this->settings);
            $head = '<!doctype html><html lang="' . self::escape($locale) . '"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . self::escape($title)
                . '</title>' . $tags['head'] . '</head><body><main>';
            $foot = '</main>' . $tags['body'] . '</body></html>';
            $limit = ComponentDocument::HTML_BYTES - strlen($head) - strlen($foot);
            if ($limit < 1) {
                throw new RuntimeException('module_page_output_limit');
            }
            $identity = hash('sha256', implode("\0", [
                base_path(), $owner->name, (string) $owner->digest, $tags['generation'], 'module-view-v1',
                (string) InstalledVersions::getReference('codemonster-ru/razor'), $this->components->cacheSignature(),
            ]));
            $cache = RuntimeDirectory::prepare(base_path(), 'storage/cache/module-views/' . $identity);
            $locator = new class ($entry, $file) implements LocatorInterface {
                public function __construct(private readonly string $entry, private readonly string $file)
                {
                }

                /** @param string|array<string> $extensions */
                public function resolve(string $name, string|array $extensions): string
                {
                    if ($name !== $this->entry || (array) $extensions !== ['razor.php']) {
                        throw new RuntimeException('module_view_undeclared');
                    }

                    return $this->file;
                }
            };
            $engine = new RazorEngine($locator, 'razor.php', $cache, $this->components);
            $fragment = RenderScope::run(fn (): string => $engine->renderBounded($entry, ComponentOutput::limits($limit), $data));

            return new Response($head . $fragment . $foot, 200, PageController::PUBLIC_HEADERS);
        } catch (AssetFailure $error) {
            return AssetRuntime::failure($error, PageController::PUBLIC_HEADERS);
        } catch (Throwable $error) {
            $reference = bin2hex(random_bytes(8));
            FailureDiagnostics::record('Annabel module render', $reference, 500, $error, [
                'owner' => $owner->name, 'version' => $owner->version, 'digest' => $owner->digest,
                'entry' => $file === null ? null : $entry,
                'source' => $file === null ? null : FailureDiagnostics::templateLocation($error, [$file => $owner->views . '/' . $entry . '.razor.php']),
            ]);

            return new Response('The module page could not be rendered.', 500, [
                'X-Annabel-Reference' => $reference, 'X-Annabel-Error-Code' => 'module_render_failed',
            ] + PageController::PUBLIC_HEADERS);
        }
    }

    private static function escape(string $string): string
    {
        return htmlspecialchars($string, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
