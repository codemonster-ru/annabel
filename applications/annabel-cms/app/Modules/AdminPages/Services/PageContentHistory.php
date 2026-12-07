<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminPages\Services;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Settings\Services\SiteCalendar;
use Codemonster\Database\Contracts\QueryBuilderInterface;
use Codemonster\DateTime\DateTime;
use DateTimeInterface;
use RuntimeException;

/** @phpstan-import-type Draft from PageDraftStore */
final class PageContentHistory
{
    private const PER_PAGE = 20;

    /**
     * @param array<string,mixed>|null $publication
     * @param Draft|null $draft
     */
    public function captureBaseline(Page $page, ?array $publication, ?array $draft, string $state): void
    {
        $id = $this->pageId($page);
        if (db()->table('page_content_revisions')->where('page_id', $id)->exists()) {
            return;
        }

        $this->append($page, [
            'title' => $page->title,
            'slug' => $page->slug,
            'sort_order' => $page->sort_order,
            'meta_title' => $page->meta_title,
            'meta_description' => $page->meta_description,
            'content' => $page->content,
            'content_document' => $page->content_document,
            'updated_by' => $page->updated_by ?? $page->created_by,
        ], $publication, $state, $page->updated_at ?? $page->created_at);
        if ($draft !== null) {
            // Older pending versions did not store their last editorial save time.
            $this->append($page, $draft['attributes'], $draft['publication'], 'draft', null);
        }
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed>|null $publication
     */
    public function append(Page $page, array $fields, ?array $publication, string $state, ?DateTimeInterface $saved): void
    {
        if (!db()->table('page_content_revisions')->insert([
            'page_id' => $this->pageId($page),
            'revision' => $page->revision,
            'state' => $state,
            'actor_id' => $fields['updated_by'] ?? null,
            'saved_at' => $saved === null ? null : DateTime::fromInterface($saved)->toTimezone('UTC')->format(DateTime::DATABASE_FORMAT),
            'title' => $fields['title'],
            'editorial_fields' => json_encode([
                'slug' => $fields['slug'],
                'sort_order' => $fields['sort_order'],
                'meta_title' => $fields['meta_title'],
                'meta_description' => $fields['meta_description'],
                'publication' => $publication === null ? null : array_diff_key($publication, ['categories' => true]),
            ], JSON_THROW_ON_ERROR),
            'content' => $fields['content'],
            'content_document' => $fields['content_document'] ?? null,
        ])) {
            throw new RuntimeException('Unable to record the page content revision.');
        }
    }

    /** @return array{data: list<array<string,mixed>>,total: int,current_page: int,per_page: int} */
    public function list(Page $page, int $number, SiteCalendar $calendar): array
    {
        $rows = $this->entries($page)->orderBy('page_content_revisions.id', 'desc')
            ->limit(self::PER_PAGE)->offset(($number - 1) * self::PER_PAGE)->get();

        return [
            'data' => array_map(fn (array $row): array => $this->summary($row, $calendar), $rows),
            'total' => $this->forPage($page)->count(),
            'current_page' => $number,
            'per_page' => self::PER_PAGE,
        ];
    }

    /** @return array<string,mixed>|null */
    public function find(Page $page, string $entry): ?array
    {
        $row = $this->entries($page)
            ->selectRaw('page_content_revisions.editorial_fields, page_content_revisions.content, page_content_revisions.content_document')
            ->where('page_content_revisions.id', $entry)->first();
        if ($row === null) {
            return null;
        }

        $fields = json_decode((string) $row['editorial_fields'], true, 6, JSON_THROW_ON_ERROR);

        return $row + [
            'slug' => $fields['slug'],
            'sort_order' => $fields['sort_order'],
            'meta_title' => $fields['meta_title'],
            'meta_description' => $fields['meta_description'],
            'publication' => $fields['publication'],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function preview(array $row, SiteCalendar $calendar): array
    {
        return $this->summary($row, $calendar) + [
            'slug' => $row['slug'],
            'sort_order' => $row['sort_order'],
            'meta_title' => $row['meta_title'],
            'meta_description' => $row['meta_description'],
            'content' => $row['content'],
            'content_mode' => $row['content_document'] === null ? 'plain-text' : 'components-v1',
            'publication' => $row['publication'],
        ];
    }

    private function forPage(Page $page): QueryBuilderInterface
    {
        return db()->table('page_content_revisions')
            ->where('page_content_revisions.page_id', $this->pageId($page))
            // Use the Page revision against which the editor's ownership was checked.
            ->where('page_content_revisions.revision', '<=', $page->revision);
    }

    private function entries(Page $page): QueryBuilderInterface
    {
        return $this->forPage($page)
            ->leftJoin('users', 'users.id', '=', 'page_content_revisions.actor_id')
            ->select(
                'page_content_revisions.id',
                'page_content_revisions.revision',
                'page_content_revisions.state',
                'page_content_revisions.actor_id',
                'page_content_revisions.saved_at',
                'page_content_revisions.title',
            )
            ->selectRaw('users.username AS actor_label');
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function summary(array $row, SiteCalendar $calendar): array
    {
        $saved = $row['saved_at'] === null ? null : DateTime::parse((string) $row['saved_at']);

        return [
            'id' => (int) $row['id'],
            'revision' => (int) $row['revision'],
            'state' => $row['state'],
            'title' => $row['title'],
            'actor' => $row['actor_id'] === null ? null : [
                'id' => (int) $row['actor_id'], 'label' => $row['actor_label'] ?? (string) $row['actor_id'],
            ],
            'saved_at' => $saved?->format(DATE_ATOM),
            'saved_display' => $saved === null ? null : $calendar->format($saved),
        ];
    }

    private function pageId(Page $page): int|string
    {
        return $page->id ?? throw new RuntimeException('Content history requires a persisted page.');
    }
}
