<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Support\Components\ComponentOutput;
use Codemonster\Cms\Support\FailureDiagnostics;
use Codemonster\Cms\Support\RuntimeDirectory;
use Codemonster\Http\Response;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\RazorEngine;
use Composer\InstalledVersions;
use RuntimeException;
use Throwable;

final readonly class ThemeRenderer
{
    public function __construct(private AssetRuntime $assets, private ComponentRegistry $components)
    {
    }

    /**
     * @param array<string,mixed> $theme
     * @param array<string,mixed> $data
     */
    public function render(
        AssetCatalogue $catalogue,
        array $theme,
        string $entry,
        array $data,
        bool $preview = false,
        ?AssetCollector $collector = null,
        ?int $maxBytes = null,
    ): string {
        $base = base_path();
        $root = (new ThemeRegistry($base))->root($theme);
        $locator = new ThemeLocator($root, $theme['views']);
        $identity = hash('sha256', implode("\0", [
            $base, $catalogue->generation, $theme['digest'], 'theme-lookup-v1',
            InstalledVersions::getReference('codemonster-ru/razor'), $this->components->cacheSignature(),
        ]));
        try {
            $cache = RuntimeDirectory::prepare($base, 'storage/cache/' . ($preview ? 'theme-preview/' : 'themes/') . $identity);
        } catch (RuntimeException $error) {
            throw new ThemeFailure('theme_private_cache_unavailable', previous: $error);
        }
        $collector ??= $this->assets->collector(AssetScope::Public, $theme, $catalogue);
        $collector->require('core/pages:icon');
        $data['assets'] = new ThemeAssets('theme/' . $theme['id'], $collector);

        try {
            $engine = new RazorEngine($locator, 'razor.php', $cache, $this->components);

            return $maxBytes === null ? $engine->render($entry, $data)
                : $engine->renderBounded($entry, ComponentOutput::limits($maxBytes), $data);
        } catch (Throwable $error) {
            $reference = bin2hex(random_bytes(8));
            $status = self::status($error);
            $cause = $error;
            while ($cause->getPrevious() !== null) {
                $cause = $cause->getPrevious();
            }
            $boundaries = array_map(static fn (array $boundary): array => [
                'name' => $boundary['file'] === null ? null : $boundary['name'],
                'file' => $boundary['file'],
            ], $locator->boundaries());
            FailureDiagnostics::record('Annabel theme render', $reference, $status, $error, [
                'theme' => $theme['id'], 'version' => $theme['version'], 'digest' => $theme['digest'],
                'entry' => isset($theme['views'][$entry]) ? $entry : null, 'boundaries' => $boundaries,
                'source' => FailureDiagnostics::templateLocation($error, $locator->sources()),
                'exceptionLine' => $cause->getLine(), 'cause' => get_debug_type($cause),
            ]);
            throw new ThemeResponseFailure($status, $reference, $error);
        }
    }

    private static function status(Throwable $error): int
    {
        do {
            if ($error instanceof AssetFailure || ($error instanceof ThemeFailure && $error->getMessage() === 'theme_file_unavailable')) {
                return 503;
            }
        } while ($error = $error->getPrevious());

        return 500;
    }

    /** @param array<string,string> $headers */
    public static function failure(Throwable $error, array $headers): Response
    {
        $status = $error instanceof ThemeResponseFailure ? $error->status : ($error instanceof RazorException ? 500 : 503);
        $reference = $error instanceof ThemeResponseFailure ? $error->reference : bin2hex(random_bytes(8));
        if (!$error instanceof ThemeResponseFailure) {
            FailureDiagnostics::record('Annabel theme unavailable', $reference, $status, $error);
        }

        return new Response($status === 500 ? 'The page could not be rendered.' : 'The public site is temporarily unavailable.', $status, [
            'Cache-Control' => 'private, no-store', 'X-Annabel-Reference' => $reference,
            'X-Annabel-Error-Code' => $status === 500 ? 'theme_render_failed' : 'theme_unavailable',
        ] + $headers);
    }
}
