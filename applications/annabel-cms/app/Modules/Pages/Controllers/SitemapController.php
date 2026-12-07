<?php

namespace Codemonster\Cms\Modules\Pages\Controllers;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

final class SitemapController
{
    private const PAGE_SIZE = 5_000;
    private const MAX_PARTS = 50_000;
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function index(Request $request): Response
    {
        $origin = config('cms.origin');
        if (!is_string($origin) || Ingress::authority($origin) === null) {
            return new Response('', 503, self::HEADERS);
        }

        $part = $request->query('part');
        if ($part !== null && (!is_string($part) || !preg_match('/\A[1-9][0-9]{0,4}\z/', $part) || (int) $part > self::MAX_PARTS)) {
            return new Response('', 404, self::HEADERS);
        }

        try {
            $query = Page::published()->getBuilder()->select('pages.slug')->orderBy('pages.id')->limit(self::PAGE_SIZE);
            $rows = $part === null
                ? $query->selectRaw('COUNT(*) OVER() AS sitemap_total')->get()
                : $query->offset(((int) $part - 1) * self::PAGE_SIZE)->get();
        } catch (QueryException) {
            return new Response('', 503, self::HEADERS);
        }

        $parts = (int) ceil((int) ($rows[0]['sitemap_total'] ?? 0) / self::PAGE_SIZE);
        if ($parts > self::MAX_PARTS) {
            return new Response('', 503, self::HEADERS);
        }
        if ($parts > 1) {
            $urls = [];
            for ($number = 1; $number <= $parts; $number++) {
                $urls[] = $origin . '/sitemap.xml?part=' . $number;
            }

            return $this->xml('sitemapindex', 'sitemap', $urls);
        }
        if ($part !== null && $rows === []) {
            return new Response('', 404, self::HEADERS);
        }
        $urls = [];
        foreach (array_column($rows, 'slug') as $slug) {
            if (is_string($slug) && Page::validSlug($slug)) {
                $urls[] = $origin . PageResolver::canonicalPath($slug);
            }
        }

        return $this->xml('urlset', 'url', $urls);
    }

    /** @param list<string> $urls */
    private function xml(string $root, string $entry, array $urls): Response
    {
        $body = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<' . $root . ' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $url) {
            $body .= '<' . $entry . '><loc>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</loc></' . $entry . ">\n";
        }

        return new Response($body . '</' . $root . ">\n", 200, self::HEADERS + ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
