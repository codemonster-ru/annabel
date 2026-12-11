<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\View\Locator\LocatorInterface;

final class ThemeLocator implements LocatorInterface
{
    /** @var list<array{name:string,file:?string}> */
    private array $boundaries = [];

    /** @var array<string,string> */
    private array $sources = [];

    /** @param array<string,array{path:string,sha256:string}> $map */
    public function __construct(private readonly string $root, private readonly array $map)
    {
    }

    /** @param string|list<string> $extensions */
    public function resolve(string $name, string|array $extensions): string
    {
        if (count($this->boundaries) >= 64) {
            throw new ThemeFailure('theme_render_resolution_limit');
        }
        $template = $this->map[$name] ?? null;
        $this->boundaries[] = ['name' => $name, 'file' => $template['path'] ?? null];
        if ((array) $extensions !== ['razor.php'] || $template === null) {
            throw new ThemeFailure('theme_template_undeclared');
        }

        $path = ThemeArtifact::verify($this->root, $template['path'], $template['sha256'], template: true);
        $this->sources[$path] = $template['path'];

        return $path;
    }

    /** @return list<array{name:string,file:?string}> */
    public function boundaries(): array
    {
        return $this->boundaries;
    }

    /** @return array<string,string> */
    public function sources(): array
    {
        return $this->sources;
    }
}
