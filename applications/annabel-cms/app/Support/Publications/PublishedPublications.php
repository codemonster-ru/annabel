<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Publications;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Modules\Settings\Services\SiteCalendar;
use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Database\Query\QueryBuilder;
use Codemonster\DateTime\DateTime;

/**
 * @phpstan-type Rubric array{name: string, url: string}
 * @phpstan-type Cover array{url: string, alt: string, width: int, height: int}
 * @phpstan-type Details array{kind: string, excerpt: string, author: string, date: string|null, dateLabel: string|null, cover: Cover|null}
 * @phpstan-type Card array{title: string, url: string, kind: string, excerpt: string, author: string, date: string|null, dateLabel: string|null, cover: Cover|null, rubrics: list<Rubric>}
 * @phpstan-type Listing array{allUrl: string, canonicalPath: string, rubric: Rubric|null, rubrics: list<Rubric>, cards: list<Card>, page: int, previous: string|null, next: string|null}
 */
final readonly class PublishedPublications
{
    public const FEED = 'annabel/publications-feed';

    private const PAGE_SIZE = 12;
    private const MAX_NAVIGATION_RUBRICS = 100;
    private const EFFECTIVE_DATE = 'CASE WHEN pages.active_from IS NOT NULL AND (pages.activated_at IS NULL OR pages.active_from > pages.activated_at) THEN pages.active_from ELSE COALESCE(pages.activated_at, pages.created_at) END';

    public function __construct(private MediaLibrary $media)
    {
    }

    /** @return Listing|null */
    public function listing(string $landingSlug, ?string $rubricSlug, mixed $rawPage, SiteCalendar $calendar): ?array
    {
        if ($rawPage !== null && (!is_string($rawPage) || !preg_match('/\A[1-9][0-9]{0,8}\z/', $rawPage))) {
            return null;
        }

        $page = $rawPage === null ? 1 : (int) $rawPage;
        if ($page > intdiv(PHP_INT_MAX, self::PAGE_SIZE)) {
            return null;
        }
        $root = PageResolver::canonicalPath($landingSlug);
        $rubricsPath = '/pages/' . rawurlencode($landingSlug) . '/rubrics/';
        // All visibility queries in one response share the same publication timestamp.
        $atUtc = gmdate('Y-m-d H:i:s');
        $rubric = null;
        $list = $this->visible($atUtc);
        if ($rubricSlug !== null) {
            $category = $this->joinRubrics($this->visible($atUtc))->where('publication_categories.slug', $rubricSlug)
                ->select('publication_categories.id', 'publication_categories.name', 'publication_categories.slug')->first();
            if ($category === null) {
                return null;
            }
            $rubric = $this->rubric($rubricsPath, $category);
            $list->join('page_publication_categories', 'page_publication_categories.page_id', '=', 'pages.id')
                ->where('page_publication_categories.category_id', $category['id']);
        }

        $rows = $this->columns($list)->orderBy('publication_date', 'desc')->orderBy('pages.id', 'desc')
            ->limit(self::PAGE_SIZE + 1)->offset(($page - 1) * self::PAGE_SIZE)->get();
        if ($rows === [] && ($page > 1 || $rubric !== null)) {
            return null;
        }

        $hasNext = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);
        $rubrics = $this->joinRubrics($this->visible($atUtc))->select('publication_categories.name', 'publication_categories.slug')
            ->distinct()->orderBy('publication_categories.name')->orderBy('publication_categories.slug')
            ->limit(self::MAX_NAVIGATION_RUBRICS)->get();
        $cardRubrics = [];
        if ($rows !== []) {
            $memberships = db()->table('page_publication_categories')
                ->join('publication_categories', 'publication_categories.id', '=', 'page_publication_categories.category_id')
                ->whereIn('page_publication_categories.page_id', array_column($rows, 'id'))
                ->select('page_publication_categories.page_id', 'publication_categories.name', 'publication_categories.slug')
                ->orderBy('publication_categories.name')->orderBy('publication_categories.slug')->get();
            foreach ($memberships as $membership) {
                $cardRubrics[(int) $membership['page_id']][] = $this->rubric($rubricsPath, $membership);
            }
        }

        $covers = $this->covers($rows);
        $cards = [];
        foreach ($rows as $row) {
            $cards[] = $this->details($row, $covers, $calendar) + [
                'url' => PageResolver::canonicalPath((string) $row['slug']),
                'title' => (string) $row['title'],
                'rubrics' => $cardRubrics[(int) $row['id']] ?? [],
            ];
        }

        $path = $rubric['url'] ?? $root;
        $navigation = array_map(fn (array $row): array => $this->rubric($rubricsPath, $row), $rubrics);
        if ($rubric !== null && !in_array($rubric['url'], array_column($navigation, 'url'), true)) {
            $navigation[] = $rubric;
        }

        return [
            'allUrl' => $root,
            'canonicalPath' => $this->pagePath($path, $page),
            'rubric' => $rubric,
            'rubrics' => $navigation,
            'cards' => $cards,
            'page' => $page,
            'previous' => $page > 1 ? $this->pagePath($path, $page - 1) : null,
            'next' => $hasNext ? $this->pagePath($path, $page + 1) : null,
        ];
    }

    /** @return Details|null */
    public function detail(int|string $pageId, SiteCalendar $calendar): ?array
    {
        $row = $this->columns($this->visible())->where('pages.id', $pageId)->first();

        return $row === null ? null : $this->details($row, $this->covers([$row]), $calendar);
    }

    private function visible(?string $atUtc = null): QueryBuilder
    {
        return Page::published($atUtc)->getBuilder()->join('page_publications', 'page_publications.page_id', '=', 'pages.id');
    }

    private function joinRubrics(QueryBuilder $query): QueryBuilder
    {
        return $query->join('page_publication_categories', 'page_publication_categories.page_id', '=', 'pages.id')
            ->join('publication_categories', 'publication_categories.id', '=', 'page_publication_categories.category_id');
    }

    private function columns(QueryBuilder $query): QueryBuilder
    {
        return $query->select(
            'pages.id',
            'pages.title',
            'pages.slug',
            'page_publications.kind',
            'page_publications.author',
            'page_publications.excerpt',
            'page_publications.cover_media_id',
        )
            ->selectRaw(self::EFFECTIVE_DATE . ' AS publication_date');
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string, array{url: string, name: string, alt: string, width: int|null, height: int|null}>
     */
    private function covers(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'cover_media_id'), is_string(...))));

        return $this->media->renderItems($ids);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string, array{url: string, name: string, alt: string, width: int|null, height: int|null}> $covers
     * @return Details
     */
    private function details(array $row, array $covers, SiteCalendar $calendar): array
    {
        $media = $covers[(string) $row['cover_media_id']] ?? null;
        $storedDate = $row['publication_date'];
        $date = is_string($storedDate) && $storedDate !== '' ? DateTime::fromFormat(DateTime::DATABASE_FORMAT, $storedDate) : null;

        return [
            'kind' => (string) $row['kind'],
            'author' => (string) $row['author'],
            'excerpt' => (string) $row['excerpt'],
            'date' => $date?->format(DATE_ATOM),
            'dateLabel' => $date === null ? null : $calendar->format($date),
            'cover' => $media !== null && $media['width'] !== null && $media['height'] !== null
                ? ['url' => $media['url'], 'alt' => $media['alt'], 'width' => $media['width'], 'height' => $media['height']]
                : null,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return Rubric
     */
    private function rubric(string $path, array $row): array
    {
        return ['name' => (string) $row['name'], 'url' => $path . rawurlencode((string) $row['slug'])];
    }

    private function pagePath(string $path, int $page): string
    {
        return $page > 1 ? $path . '?page=' . $page : $path;
    }
}
