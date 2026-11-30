<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

final class AssetRenderer
{
    public function __construct(private readonly bool $anonymous = false)
    {
    }

    /**
     * @param array{script: string, styles: list<string>, favicon: string|null} $assets
     *
     * @return array{head: string, body: string}
     */
    public static function legacyVite(array $assets): array
    {
        $head = [];
        if ($assets['favicon'] !== null) {
            $head[] = '<link rel="icon" href="' . self::escape($assets['favicon']) . '" type="image/svg+xml">';
        }
        foreach ($assets['styles'] as $url) {
            $head[] = '<link rel="stylesheet" href="' . self::escape($url) . '">';
        }

        return ['head' => implode("\n", $head), 'body' => '<script type="module" src="' . self::escape($assets['script']) . '"></script>'];
    }

    /** @param array<string, mixed> $boot */
    public static function bootJson(array $boot): string
    {
        return json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
            | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    public function head(AssetPlan $plan): string
    {
        return $this->render($plan, false);
    }

    public function body(AssetPlan $plan): string
    {
        return $this->render($plan, true);
    }

    private function render(AssetPlan $plan, bool $scripts): string
    {
        $tags = [];
        foreach ($plan->entries as $entry) {
            if ($scripts !== $entry->isScript()) {
                continue;
            }
            $url = self::escape('/_assets/' . $plan->generation . '/' . $entry->path);
            $mime = self::escape($entry->mime);
            $bytes = hex2bin($entry->sha256);
            if ($bytes === false) {
                throw new AssetFailure('asset_integrity_invalid');
            }
            $integrity = ' integrity="sha256-' . base64_encode($bytes) . '"';
            $crossorigin = $this->anonymous ? ' crossorigin="anonymous"' : '';
            $media = $entry->media === null ? '' : ' media="' . self::escape($entry->media) . '"';
            $as = match ($entry->mime) {
                'text/css' => 'style',
                'text/javascript' => 'script',
                'font/woff2' => 'font',
                default => 'image',
            };
            $tags[] = match ($entry->kind) {
                'stylesheet' => '<link rel="stylesheet" href="' . $url . '"' . $integrity . $media . $crossorigin . '>',
                'classic-script' => '<script src="' . $url . '"' . ($entry->independent ? ' async' : ' defer') . $integrity . $crossorigin . '></script>',
                'module-script' => '<script type="module" src="' . $url . '"' . $integrity . $crossorigin . '></script>',
                'icon' => '<link rel="icon" href="' . $url . '" type="' . $mime . '">',
                'modulepreload' => '<link rel="modulepreload" href="' . $url . '"' . $integrity . $crossorigin . '>',
                'preload', 'font', 'image' => '<link rel="preload" href="' . $url . '" as="' . $as . '" type="' . $mime . '"'
                    . ($as === 'font' ? ' crossorigin="anonymous"' : $crossorigin) . '>',
                default => throw new AssetFailure('asset_kind_invalid'),
            };
        }

        return implode("\n", array_unique($tags));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
