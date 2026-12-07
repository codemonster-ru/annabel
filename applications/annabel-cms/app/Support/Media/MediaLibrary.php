<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Media;

use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Support\Components\ComponentFailure;
use Codemonster\Http\Response;
use Psr\Clock\ClockInterface;
use stdClass;

final readonly class MediaLibrary
{
    public const COMPONENT = 'annabel/media';
    public const NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(private MediaStorage $storage, private ClockInterface $clock)
    {
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int} */
    public function browse(string $search, int $page, bool $images): array
    {
        $perPage = 25;
        $query = db()->table('media_files');
        if ($search !== '') {
            $query->where('name', 'like', '%' . $search . '%');
        }
        if ($images) {
            $query->whereNotNull('width');
        }
        $total = $query->count();
        $page = min($page, max(1, (int) ceil($total / $perPage)));
        $rows = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->limit($perPage)->offset(($page - 1) * $perPage)->get();

        return ['items' => array_map(self::item(...), $rows), 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** @return array<string, mixed> */
    public function upload(mixed $input, mixed $alt): array
    {
        if (!is_array($input)) {
            throw new MediaFailure('media_invalid_upload');
        }
        $status = $input['error'] ?? null;
        if (in_array($status, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new MediaFailure('media_invalid_size');
        }
        $name = $input['name'] ?? null;
        $temporary = $input['tmp_name'] ?? null;
        if ($status !== UPLOAD_ERR_OK || !is_string($name) || !is_string($temporary) || !is_uploaded_file($temporary)) {
            throw new MediaFailure('media_invalid_upload');
        }
        $file = MediaStorage::inspect($temporary, $name);
        $id = bin2hex(random_bytes(16));
        $row = $file + [
            'id' => $id,
            'name' => $name,
            'alt' => self::alt($alt, MediaStorage::image($file['mime'])),
            'revision' => 1,
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
        $this->storage->store($temporary, $id);
        // Keep private bytes if the database outcome is uncertain. Only a committed row can expose them.
        if (!db()->table('media_files')->insert($row)) {
            throw new MediaFailure('media_unavailable', 503);
        }

        return self::item($row);
    }

    /** @return array<string, mixed> */
    public function metadata(string $id, int $revision, mixed $alt): array
    {
        $row = $this->expectedFile($id, $revision);
        if (!is_string($alt)) {
            throw new MediaFailure('media_invalid_alt');
        }
        $changes = ['alt' => self::alt($alt, MediaStorage::image((string) $row['mime'])), 'revision' => $revision + 1];
        if (db()->table('media_files')->where('id', $id)->where('revision', $revision)->update($changes) !== 1) {
            throw new MediaFailure('revision_conflict', 409);
        }

        return self::item(array_replace($row, $changes));
    }

    public function delete(string $id, int $revision): void
    {
        $this->expectedFile($id, $revision);
        if (db()->table('page_media')->where('media_id', $id)->exists()
            || db()->table('page_draft_media')->where('media_id', $id)->exists()
        ) {
            throw new MediaFailure('media_in_use', 409);
        }
        if (db()->table('media_files')->where('id', $id)->where('revision', $revision)->delete() !== 1) {
            throw new MediaFailure('revision_conflict', 409);
        }
    }

    public function removeBytes(string $id): void
    {
        try {
            $this->storage->remove($id);
        } catch (MediaFailure) {
            // Metadata has already been committed. The remaining bytes have no serving route.
            error_log('Annabel could not remove private media bytes for ' . $id);
        }
    }

    public function serve(string $id, bool $published): Response
    {
        try {
            $row = $this->file($id);
            if ($row === null || ($published && !Page::published()->getBuilder()
                ->join('page_media', 'pages.id', '=', 'page_media.page_id')
                ->where('page_media.media_id', $id)->exists())
            ) {
                return new Response('', 404, self::NO_STORE);
            }
            $mime = (string) $row['mime'];
            $size = (int) $row['size'];
            $content = MediaStorage::supports($mime) ? $this->storage->read($id, $size) : null;
            if ($content === null) {
                return new Response('', 404, self::NO_STORE);
            }

            return new Response($content, 200, self::NO_STORE + [
                'Content-Type' => $mime,
                'Content-Length' => (string) $size,
                'Content-Disposition' => MediaStorage::image($mime)
                    ? 'inline'
                    : "attachment; filename=\"download\"; filename*=UTF-8''" . rawurlencode((string) $row['name']),
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
        } catch (MediaFailure $error) {
            return new Response('', $error->status, self::NO_STORE);
        }
    }

    /** @return list<string> */
    public static function references(stdClass $document): array
    {
        $ids = [];
        foreach ($document->blocks as $block) {
            if ($block->type !== self::COMPONENT) {
                continue;
            }
            $id = $block->data->mediaId ?? null;
            if (!is_string($id) || !MediaStorage::validId($id)) {
                throw new ComponentFailure('media_invalid_reference', 'content_document.blocks.' . $block->id . '.data.mediaId');
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /** @param list<string> $ids */
    public function verifyReferences(array $ids): void
    {
        if ($ids !== [] && db()->table('media_files')->whereIn('id', $ids)->count() !== count($ids)) {
            throw new ComponentFailure('media_missing_reference');
        }
    }

    /**
     * @param list<string> $attached
     * @param list<string> $detached
     */
    public function syncReferences(int|string|null $pageId, array $attached, array $detached): void
    {
        if ($pageId === null) {
            throw new MediaFailure('media_unavailable', 503);
        }
        if ($detached !== []) {
            db()->table('page_media')->where('page_id', $pageId)->whereIn('media_id', $detached)->delete();
        }
        foreach ($attached as $id) {
            if (!db()->table('page_media')->insert(['page_id' => $pageId, 'media_id' => $id])) {
                throw new MediaFailure('media_unavailable', 503);
            }
        }
    }

    /**
     * @param list<string> $ids
     * @return array<string, array{url: string, name: string, alt: string, width: int|null, height: int|null}>
     */
    public function renderItems(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $items = [];
        foreach (db()->table('media_files')->whereIn('id', $ids)->get() as $row) {
            $id = (string) $row['id'];
            $items[$id] = [
                'url' => '/media/' . $id,
                'name' => (string) $row['name'],
                'alt' => (string) $row['alt'],
                'width' => $row['width'] === null ? null : (int) $row['width'],
                'height' => $row['height'] === null ? null : (int) $row['height'],
            ];
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function file(string $id): ?array
    {
        return MediaStorage::validId($id) ? db()->table('media_files')->where('id', $id)->first() : null;
    }

    /** @return array<string, mixed> */
    private function expectedFile(string $id, int $revision): array
    {
        $row = $this->file($id) ?? throw new MediaFailure('media_not_found', 404);
        if ((int) $row['revision'] !== $revision) {
            throw new MediaFailure('revision_conflict', 409);
        }

        return $row;
    }

    private static function alt(mixed $input, bool $image): string
    {
        if ($input === null) {
            return '';
        }
        if (!is_string($input) || strlen($input) > 1020 || preg_match('/\A[^\p{Cc}]{0,255}\z/u', $input) !== 1
            || (!$image && $input !== '')
        ) {
            throw new MediaFailure('media_invalid_alt');
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function item(array $row): array
    {
        $id = (string) $row['id'];

        return [
            'id' => $id,
            'name' => (string) $row['name'],
            'mime' => (string) $row['mime'],
            'size' => (int) $row['size'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
            'height' => $row['height'] === null ? null : (int) $row['height'],
            'alt' => (string) $row['alt'],
            'revision' => (int) $row['revision'],
            'uploadedAt' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            'previewUrl' => '/admin/media/' . $id . '/preview',
        ];
    }
}
