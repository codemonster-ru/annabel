<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeFailure;
use Codemonster\View\Locator\LocatorInterface;
use stdClass;

final class ComponentLocator implements LocatorInterface
{
    /** @var array<string, string> */
    private array $verified = [];
    private int $total = 0;
    private int $instance = 0;
    private string $root;
    private stdClass $templates;
    public ?string $boundary = null;

    public function begin(string $root, stdClass $templates): void
    {
        $this->instance = 0;
        $this->root = $root;
        $this->templates = $templates;
        $this->boundary = null;
    }

    /** @param string|list<string> $extensions */
    public function resolve(string $name, string|array $extensions): string
    {
        if (++$this->total > 512 || ++$this->instance > 16) {
            throw new ComponentFailure('component_resolution_limit', status: 500);
        }
        $template = $this->templates->{$name} ?? null;
        if ((array) $extensions !== ['razor.php'] || $template === null) {
            throw new ComponentFailure('component_template_undeclared', status: 500);
        }
        $this->boundary = $template->path;
        $key = $this->root . '/' . $template->path . '#' . $template->digest;
        try {
            return $this->verified[$key] ??= ThemeArtifact::verify($this->root, $template->path, $template->digest, template: true);
        } catch (ThemeFailure $error) {
            throw new ComponentFailure('component_template_unavailable', status: 503, previous: $error);
        }
    }

    /** @param array<string, array{path:string,digest:string}> $templates */
    public static function inspect(string $root, array $templates): void
    {
        $graph = [];
        foreach ($templates as $name => $template) {
            $source = file_get_contents($root . '/' . $template['path']);
            if ($source === false || preg_match('/(?<!@)@(?:extends|section|yield|startsection|endsection)\b/i', $source)) {
                throw new ComponentFailure('component_layout_forbidden');
            }
            preg_match_all('/(?<!@)@include\b/i', $source, $includes, PREG_OFFSET_CAPTURE);
            $edges = [];
            foreach ($includes[0] as [$word, $offset]) {
                $include = substr($source, $offset + strlen($word));
                if (!preg_match('~\A\s*\(\s*([\'"])(partials(?:\.[a-z][a-z0-9-]*)+)\1\s*[,)]~D', $include, $match)
                    || !isset($templates[$match[2]])) {
                    throw new ComponentFailure('component_include_not_literal');
                }
                $edges[] = $match[2];
            }
            $graph[$name] = $edges;
        }
        foreach (array_keys($graph) as $name) {
            self::depth($graph, $name, []);
        }
    }

    /**
     * @param array<string, list<string>> $graph
     * @param array<string, true> $path
     */
    private static function depth(array $graph, string $name, array $path): void
    {
        if (isset($path[$name]) || count($path) > 8) {
            throw new ComponentFailure('component_include_depth');
        }
        $path[$name] = true;
        foreach ($graph[$name] as $next) {
            self::depth($graph, $next, $path);
        }
    }
}
