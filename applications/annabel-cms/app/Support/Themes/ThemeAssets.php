<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRenderer;
use Codemonster\Razor\Components\RenderedHtml;

final readonly class ThemeAssets
{
    public function __construct(private string $owner, private AssetCollector $collector)
    {
    }

    public function require(string ...$ids): void
    {
        foreach ($ids as $id) {
            if (!str_starts_with($id, $this->owner . ':')
                && !in_array($id, ['ui/codemonster:tokens', 'ui/codemonster:styles', 'ui/codemonster:fonts', 'ui/codemonster:utilities'], true)) {
                throw new AssetFailure('asset_theme_requirement_forbidden');
            }
        }
        $this->collector->require(...$ids);
    }

    public function head(): RenderedHtml
    {
        return RenderedHtml::fromTrustedString((new AssetRenderer())->head($this->collector->freeze()));
    }

    public function body(): RenderedHtml
    {
        return RenderedHtml::fromTrustedString((new AssetRenderer())->body($this->collector->freeze()));
    }
}
