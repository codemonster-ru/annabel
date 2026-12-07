<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminPages\Services;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Support\Publications\PublicationStore;
use RuntimeException;

/**
 * @phpstan-import-type Metadata from PublicationStore
 * @phpstan-import-type Category from PublicationStore
 * @phpstan-type Draft array{revision: int, attributes: array<string, mixed>, publication: Metadata|null,
 *     scheduled_at: string|null, scheduled_by: int|string|null, schedule_error: string|null}
 */
final readonly class PageDraftStore
{
    private const MAX_DUE = 20;

    public function __construct(private PublicationStore $publications)
    {
    }

    /** @return Draft|null */
    public function find(int|string $pageId): ?array
    {
        $row = db()->table('page_drafts')->where('page_id', $pageId)->first();
        if ($row === null) {
            return null;
        }
        $editorial = json_decode((string) $row['editorial_fields'], true, 6, JSON_THROW_ON_ERROR);
        $publication = $editorial['publication'];
        unset($editorial['publication']);

        return [
            'revision' => (int) $row['revision'],
            'attributes' => $editorial + [
                'content' => (string) $row['content'],
                'content_document' => $row['content_document'],
            ],
            'publication' => $this->publications->decode($publication),
            'scheduled_at' => $row['scheduled_at'] === null ? null : (string) $row['scheduled_at'],
            'scheduled_by' => $row['scheduled_by'],
            'schedule_error' => $row['schedule_error'] === null ? null : (string) $row['schedule_error'],
        ];
    }

    /**
     * @param array<string,mixed> $attributes
     * @param Metadata|null $publication
     * @param list<string> $media
     */
    public function save(Page $page, array $attributes, ?array $publication, array $media): bool
    {
        if (!$this->advance($page)) {
            return false;
        }
        $id = $this->pageId($page);
        $this->discard($page);
        $content = $attributes['content'];
        $document = $attributes['content_document'] ?? null;
        unset($attributes['content'], $attributes['content_document']);
        if (!db()->table('page_drafts')->insert([
            'page_id' => $id,
            'revision' => $page->revision,
            'content' => $content,
            'content_document' => $document,
            'editorial_fields' => json_encode($attributes + ['publication' => $publication], JSON_THROW_ON_ERROR),
        ])) {
            throw new RuntimeException('Unable to persist the page draft.');
        }
        foreach ($media as $mediaId) {
            if (!db()->table('page_draft_media')->insert(['page_id' => $id, 'media_id' => $mediaId])) {
                throw new RuntimeException('Unable to retain draft media.');
            }
        }
        foreach ($publication['category_ids'] ?? [] as $categoryId) {
            if (!db()->table('page_draft_categories')->insert(['page_id' => $id, 'category_id' => $categoryId])) {
                throw new RuntimeException('Unable to retain draft categories.');
            }
        }

        return true;
    }

    public function advance(Page $page): bool
    {
        $revision = $page->revision + 1;
        if (db()->table('pages')->where('id', $this->pageId($page))->where('revision', $page->revision)
            ->update(['revision' => $revision]) !== 1
        ) {
            return false;
        }
        $page->revision = $revision;

        return true;
    }

    public function discard(Page $page): void
    {
        db()->table('page_drafts')->where('page_id', $this->pageId($page))->delete();
    }

    public function schedule(Page $page, ?string $at, int|string|null $actor, ?string $error = null): void
    {
        if (db()->table('page_drafts')->where('page_id', $this->pageId($page))
            ->where('revision', $page->revision - 1)->update([
                'revision' => $page->revision,
                'scheduled_at' => $at,
                'scheduled_by' => $actor,
                'schedule_error' => $error,
            ]) !== 1
        ) {
            throw new RuntimeException('Unable to update draft scheduling.');
        }
    }

    /** @return list<array<string,mixed>> */
    public function due(string $now): array
    {
        return db()->table('page_drafts')->select(['page_id', 'revision'])->where('scheduled_at', '<=', $now)
            ->orderBy('scheduled_at')->orderBy('page_id')->limit(self::MAX_DUE)->get();
    }

    /**
     * @param list<int> $ids
     * @return list<Category>
     */
    public function categories(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = db()->table('publication_categories')->select(['id', 'name', 'slug'])
            ->whereIn('id', $ids)->orderBy('id')->get();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'slug' => (string) $row['slug'],
        ], $rows);
    }

    private function pageId(Page $page): int|string
    {
        return $page->id ?? throw new RuntimeException('A draft requires a persisted page.');
    }
}
