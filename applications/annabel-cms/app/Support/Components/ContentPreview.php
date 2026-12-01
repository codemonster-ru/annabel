<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Http\Response;
use Codemonster\Razor\Components\RenderedHtml;
use Dom\Element;
use Dom\HTMLDocument;

final class ContentPreview
{
    private const TYPOGRAPHY = 'body{font:1rem/1.5 system-ui,sans-serif;padding:1rem;margin:auto;max-width:48rem}pre,.annabel-content-text{white-space:pre-wrap;overflow-wrap:anywhere}summary{cursor:pointer}';
    private const SUFFIX = '</article></body></html>';
    private const CONTENT_TAGS = [
        'article', 'section', 'div', 'span', 'p', 'h1', 'h2', 'h3', 'pre', 'code', 'blockquote',
        'ul', 'ol', 'li', 'em', 'strong', 'hr', 'details', 'summary', 'br',
    ];
    private const CONTENT_ATTRIBUTES = ['class', 'id', 'aria-labelledby', 'open', 'data-annabel-disclosure', 'data-annabel-disclosure-native'];

    /** @return array<string,string> */
    public static function headers(): array
    {
        $hash = base64_encode(hash('sha256', self::TYPOGRAPHY, true));

        return [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'sha256-$hash'; style-src-attr 'none'; "
                . "base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        ];
    }

    public static function response(string $title, string $locale, RenderedHtml $fragment): Response
    {
        if (!class_exists(HTMLDocument::class)) {
            throw new ComponentFailure('content_preview_html5_unavailable', status: 503);
        }
        $prefix = self::prefix($title, $locale);
        if (strlen($fragment->value()) > self::fragmentBudgetFromPrefix($prefix)) {
            throw new ComponentFailure('content_preview_output_limit', status: 500);
        }
        $html = $prefix . $fragment->value() . self::SUFFIX;
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $headStyle = $document->head?->getElementsByTagName('style')->item(0);
        $meta = $document->head?->getElementsByTagName('meta')->item(0);
        foreach ($document->getElementsByTagName('*') as $node) {
            if ($node->namespaceURI !== 'http://www.w3.org/1999/xhtml'
                || !self::allowed($node, $headStyle, $meta)) {
                throw new ComponentFailure('content_preview_markup_forbidden', status: 500);
            }
        }

        return new Response($html, 200, self::headers());
    }

    public static function fragmentBudget(string $title, string $locale): int
    {
        return self::fragmentBudgetFromPrefix(self::prefix($title, $locale));
    }

    private static function fragmentBudgetFromPrefix(string $prefix): int
    {
        return ComponentDocument::HTML_BYTES - strlen($prefix) - strlen(self::SUFFIX);
    }

    private static function prefix(string $title, string $locale): string
    {
        $title = self::escape($title);

        return '<!doctype html><html lang="' . self::escape($locale) . '"><head><meta charset="utf-8"><title>'
            . $title . '</title><style>' . self::TYPOGRAPHY . '</style></head><body><article><h1>' . $title . '</h1>';
    }

    public static function unavailable(int $status): Response
    {
        return new Response('<!doctype html><meta charset="utf-8"><p>Content preview is unavailable.</p>', $status, self::headers());
    }

    private static function allowed(Element $element, ?Element $headStyle, ?Element $meta): bool
    {
        $tag = $element->localName;
        $allowed = match ($tag) {
            'html' => ['lang'],
            'head', 'body', 'title' => [],
            'style' => $headStyle !== null && $element->isSameNode($headStyle) && $element->textContent === self::TYPOGRAPHY ? [] : null,
            'meta' => $meta !== null && $element->isSameNode($meta) && $element->getAttribute('charset') === 'utf-8' ? ['charset'] : null,
            default => in_array($tag, self::CONTENT_TAGS, true) ? self::CONTENT_ATTRIBUTES : null,
        };
        if ($allowed === null) {
            return false;
        }
        foreach ($element->attributes as $attribute) {
            if (!in_array($attribute->localName, $allowed, true) || $attribute->namespaceURI !== null) {
                return false;
            }
        }

        return true;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
