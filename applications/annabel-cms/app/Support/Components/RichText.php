<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Closure;
use Codemonster\Razor\Components\RenderedHtml;
use stdClass;

final class RichText
{
    private const INLINE = ['text', 'em', 'strong', 'code', 'link'];

    public static function validate(mixed $value, string $path, int &$nodes): stdClass
    {
        $value = ComponentSchema::shape($value, ['nodes'], [], $path);
        if (!is_array($value->nodes)) {
            throw new ComponentFailure('invalid_rich_text', $path);
        }
        $result = [];
        foreach ($value->nodes as $index => $node) {
            $at = $path . '.nodes.' . $index;
            self::countNode($nodes, $at);
            $type = $node instanceof stdClass ? ($node->type ?? null) : null;
            $checked = match ($type) {
                'p', 'h2', 'h3', 'quote' => self::container($node, $at, $nodes),
                'ul', 'ol' => self::list($node, $at, $nodes),
                'codeBlock' => self::code($node, $at),
                default => throw new ComponentFailure('invalid_rich_text_node', $at),
            };
            $result[] = (object) (['type' => $type] + $checked);
        }

        return (object) ['nodes' => $result];
    }

    /** @return array{children:list<stdClass>} */
    private static function container(stdClass $node, string $path, int &$nodes): array
    {
        ComponentSchema::shape($node, ['type', 'children'], [], $path);

        return ['children' => self::inline($node->children, $path . '.children', $nodes)];
    }

    /** @return array{items:list<list<stdClass>>} */
    private static function list(stdClass $node, string $path, int &$nodes): array
    {
        ComponentSchema::shape($node, ['type', 'items'], [], $path);
        if (!is_array($node->items) || $node->items === [] || count($node->items) > 32) {
            throw new ComponentFailure('invalid_rich_text_list', $path);
        }
        $items = [];
        foreach ($node->items as $index => $item) {
            self::countNode($nodes, $path);
            $items[] = self::inline($item, $path . '.items.' . $index, $nodes);
        }

        return ['items' => $items];
    }

    /** @return array{text:string} */
    private static function code(stdClass $node, string $path): array
    {
        ComponentSchema::shape($node, ['type', 'text'], [], $path);
        if (!ComponentSchema::text($node->text, 0, 16384, true)) {
            throw new ComponentFailure('invalid_rich_text_code', $path);
        }

        return ['text' => $node->text];
    }

    /** @return list<stdClass> */
    private static function inline(mixed $items, string $path, int &$nodes): array
    {
        if (!is_array($items) || $items === [] || count($items) > 32) {
            throw new ComponentFailure('invalid_rich_text_inline', $path);
        }
        $result = [];
        foreach ($items as $index => $item) {
            $at = $path . '.' . $index;
            self::countNode($nodes, $at);
            $type = $item instanceof stdClass ? ($item->type ?? null) : null;
            if (!in_array($type, self::INLINE, true)) {
                throw new ComponentFailure('invalid_rich_text_inline', $at);
            }
            ComponentSchema::shape($item, $type === 'link' ? ['type', 'text', 'url'] : ['type', 'text'], [], $at);
            if (!ComponentSchema::text($item->text, 0, 4096) || ($type === 'link' && !ComponentSchema::url($item->url))) {
                throw new ComponentFailure('invalid_rich_text_value', $at);
            }
            $result[] = $type === 'link'
                ? (object) ['type' => $type, 'text' => $item->text, 'url' => $item->url]
                : (object) ['type' => $type, 'text' => $item->text];
        }

        return $result;
    }

    private static function countNode(int &$nodes, string $path): void
    {
        if (++$nodes > 200) {
            throw new ComponentFailure('rich_text_node_limit', $path);
        }
    }

    public static function html(stdClass $value, bool $preview, int $maxBytes = ComponentDocument::HTML_BYTES): RenderedHtml
    {
        $html = '';
        $write = static function (string $part) use (&$html, $maxBytes): void {
            if (strlen($part) > $maxBytes - strlen($html)) {
                throw new ComponentFailure('rich_text_output_limit', status: 500);
            }

            $html .= $part;
        };
        foreach ($value->nodes as $node) {
            $tag = $node->type;
            if ($tag === 'codeBlock') {
                $write('<pre><code>');
                $write(self::escape($node->text));
                $write('</code></pre>');
                continue;
            }

            $write($tag === 'quote' ? '<blockquote><p>' : '<' . $tag . '>');
            if ($tag === 'ul' || $tag === 'ol') {
                foreach ($node->items as $item) {
                    $write('<li>');
                    self::writeInline($item, $preview, $write);
                    $write('</li>');
                }
            } else {
                self::writeInline($node->children, $preview, $write);
            }
            $write($tag === 'quote' ? '</p></blockquote>' : '</' . $tag . '>');
        }

        return RenderedHtml::fromTrustedString($html);
    }

    /**
     * @param list<stdClass> $items
     * @param Closure(string): void $write
     */
    private static function writeInline(array $items, bool $preview, Closure $write): void
    {
        foreach ($items as $item) {
            $text = self::escape($item->text);
            $tag = $item->type;
            $write(match ($tag) {
                'text' => $text,
                'link' => $preview ? $text : '<a href="' . self::escape($item->url) . '">' . $text . '</a>',
                default => '<' . $tag . '>' . $text . '</' . $tag . '>',
            });
        }
    }

    public static function plain(stdClass $value): string
    {
        $inline = static fn (array $items): string => implode('', array_map(
            static fn (stdClass $item): string => $item->text . ($item->type === 'link' ? ' ' . $item->url : ''),
            $items,
        ));
        $result = [];
        foreach ($value->nodes as $node) {
            $result[] = match ($node->type) {
                'ul', 'ol' => implode("\n", array_map($inline, $node->items)),
                'codeBlock' => $node->text,
                default => $inline($node->children),
            };
        }

        return implode("\n", $result);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
