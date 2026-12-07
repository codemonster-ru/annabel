<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Publications;

use Codemonster\Cms\Support\Media\MediaStorage;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * @phpstan-type Category array{id: int, name: string, slug: string}
 * @phpstan-type Metadata array{kind: string, excerpt: string, author: string, cover_media_id: string|null, category_ids: list<int>}
 * @phpstan-type Publication array{kind: string, excerpt: string, author: string, cover_media_id: string|null, category_ids: list<int>, categories: list<Category>}
 */
final class PublicationStore
{
    public const KINDS = ['article', 'news'];

    /**
     * @param list<int|string> $pageIds
     * @return array<int|string, Publication>
     */
    public function forPages(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        $publications = [];
        foreach (db()->table('page_publications')->whereIn('page_id', $pageIds)->get() as $row) {
            $publications[(string) $row['page_id']] = [
                'kind' => (string) $row['kind'],
                'excerpt' => (string) $row['excerpt'],
                'author' => (string) $row['author'],
                'cover_media_id' => $row['cover_media_id'] === null ? null : (string) $row['cover_media_id'],
                'category_ids' => [],
                'categories' => [],
            ];
        }
        if ($publications === []) {
            return [];
        }

        $categories = db()->table('page_publication_categories')
            ->join('publication_categories', 'publication_categories.id', '=', 'page_publication_categories.category_id')
            ->select('page_publication_categories.page_id', 'publication_categories.id', 'publication_categories.name', 'publication_categories.slug')
            ->whereIn('page_publication_categories.page_id', array_keys($publications))
            ->orderBy('publication_categories.id', 'asc')
            ->get();
        foreach ($categories as $row) {
            $pageId = (string) $row['page_id'];
            $categoryId = (int) $row['id'];
            $publications[$pageId]['category_ids'][] = $categoryId;
            $publications[$pageId]['categories'][] = ['id' => $categoryId, 'name' => (string) $row['name'], 'slug' => (string) $row['slug']];
        }

        return $publications;
    }

    /** @return Publication|null */
    public function find(int|string $pageId): ?array
    {
        return $this->forPages([$pageId])[$pageId] ?? null;
    }

    /** @return Metadata|null */
    public function decode(mixed $input): ?array
    {
        if (is_string($input)) {
            try {
                $input = json_decode(strlen($input) <= 12288 ? $input : '', false, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new PublicationValidation('publication.kind', 'Choose a valid publication type.');
            }
        }
        if ($input === null) {
            return null;
        }
        if ($input instanceof stdClass) {
            $input = (array) $input;
        }
        if (!is_array($input) || array_diff(array_keys($input), ['kind', 'excerpt', 'author', 'cover_media_id', 'category_ids']) !== []) {
            throw new PublicationValidation('publication.kind', 'Choose a valid publication type.');
        }

        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            throw new PublicationValidation('publication.kind', 'Choose Article or News.');
        }
        $cover = $input['cover_media_id'] ?? null;
        if ($cover !== null && (!is_string($cover) || !MediaStorage::validId($cover))) {
            throw new PublicationValidation('publication.cover_media_id', 'Choose an image from the media library.');
        }
        $categoryIds = $input['category_ids'] ?? [];
        if (!is_array($categoryIds) || !array_is_list($categoryIds) || count($categoryIds) > 32) {
            throw new PublicationValidation('publication.category_ids', 'Choose up to 32 categories.');
        }
        $ids = [];
        foreach ($categoryIds as $value) {
            $id = is_int($value) || is_string($value)
                ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]])
                : false;
            if ($id === false) {
                throw new PublicationValidation('publication.category_ids', 'Choose existing categories.');
            }
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);

        return [
            'kind' => $kind,
            'excerpt' => self::text($input['excerpt'] ?? '', 'excerpt', 500),
            'author' => self::text($input['author'] ?? '', 'author', 120),
            'cover_media_id' => $cover,
            'category_ids' => $ids,
        ];
    }

    /** @param Metadata $publication */
    public function validateReferences(array $publication): void
    {
        $cover = $publication['cover_media_id'];
        if ($cover !== null) {
            $file = db()->table('media_files')->where('id', $cover)->first();
            if ($file === null || !MediaStorage::image((string) $file['mime'])
                || (int) $file['width'] < 1 || (int) $file['height'] < 1
            ) {
                throw new PublicationValidation('publication.cover_media_id', 'Choose an image from the media library.');
            }
        }

        $ids = $publication['category_ids'];
        if ($ids !== [] && db()->table('publication_categories')->whereIn('id', $ids)->count() !== count($ids)) {
            throw new PublicationValidation('publication.category_ids', 'Choose existing categories.');
        }
    }

    /**
     * @param Publication|null $previous
     * @param Metadata|null $publication
     */
    public function replace(int|string $pageId, ?array $previous, ?array $publication): void
    {
        $table = db()->table('page_publications');
        if ($publication === null) {
            if ($previous !== null) {
                $table->where('page_id', $pageId)->delete();
            }

            return;
        }

        $attributes = [
            'kind' => $publication['kind'],
            'excerpt' => $publication['excerpt'],
            'author' => $publication['author'],
            'cover_media_id' => $publication['cover_media_id'],
        ];
        if ($previous === null) {
            if (!$table->insert(['page_id' => $pageId] + $attributes)) {
                throw new RuntimeException('Unable to store publication metadata.');
            }
        } elseif (array_intersect_key($previous, $attributes) !== $attributes) {
            $table->where('page_id', $pageId)->update($attributes);
        }

        $currentIds = $publication['category_ids'];
        $previousIds = $previous['category_ids'] ?? [];
        $removed = array_values(array_diff($previousIds, $currentIds));
        if ($removed !== []) {
            db()->table('page_publication_categories')->where('page_id', $pageId)->whereIn('category_id', $removed)->delete();
        }
        foreach (array_diff($currentIds, $previousIds) as $categoryId) {
            if (!db()->table('page_publication_categories')->insert(['page_id' => $pageId, 'category_id' => $categoryId])) {
                throw new RuntimeException('Unable to store publication category.');
            }
        }
    }

    private static function text(mixed $value, string $field, int $maxLength): string
    {
        if (!is_string($value) || strlen($value) > $maxLength * 4
            || preg_match('/\A[^\p{Cc}]{0,' . $maxLength . '}\z/u', $value) !== 1
        ) {
            throw new PublicationValidation('publication.' . $field, 'Enter text up to ' . $maxLength . ' characters.');
        }

        return trim($value);
    }
}
