<?php

namespace Codemonster\Cms\Modules\Pages\Models;

use Codemonster\Database\ORM\Model;
use Codemonster\Database\ORM\ModelQuery;

/**
 * @property int|string|null $id
 * @property int $revision
 * @property int|string|null $created_by
 * @property int|string|null $owner_id
 * @property int|string|null $updated_by
 * @property string $slug
 * @property string $title
 * @property int $sort_order
 * @property string|null $meta_title
 * @property string|null $meta_description
 * @property string $content
 * @property string|null $content_document
 * @property bool $is_active
 * @property \DateTimeInterface|null $created_at
 * @property \DateTimeInterface|null $activated_at
 * @property \DateTimeInterface|null $active_from
 * @property \DateTimeInterface|null $active_until
 * @property \DateTimeInterface|null $updated_at
 */
class Page extends Model
{
    protected string $table = 'pages';

    /** @var list<string> */
    protected array $fillable = [
        'id',
        'created_by',
        'owner_id',
        'updated_by',
        'slug',
        'title',
        'sort_order',
        'meta_title',
        'meta_description',
        'content',
        'content_document',
        'is_active',
        'activated_at',
        'active_from',
        'active_until',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'revision' => 'integer',
        'created_by' => 'integer',
        'owner_id' => 'integer',
        'updated_by' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'created_at' => 'datetime',
        'activated_at' => 'datetime',
        'active_from' => 'datetime',
        'active_until' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public static function findActiveBySlug(string $slug): ?self
    {
        return self::published()->where('pages.slug', self::normalizeSlug($slug))->first();
    }

    /** @return ModelQuery<static> */
    public static function published(?string $atUtc = null): ModelQuery
    {
        $now = $atUtc ?? gmdate('Y-m-d H:i:s');

        return static::query()
            ->where('pages.is_active', 1)
            ->where(static function ($query) use ($now): void {
                $query->whereNull('pages.active_from')
                    ->orWhere('pages.active_from', '<=', $now);
            })
            ->where(static function ($query) use ($now): void {
                $query->whereNull('pages.active_until')
                    ->orWhere('pages.active_until', '>=', $now);
            });
    }

    public static function validSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,118}[a-z0-9])?$/', $slug) === 1;
    }

    public static function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }

    public function isOwnedBy(int|string $userId): bool
    {
        return $this->owner_id !== null
            && (string) $this->owner_id === (string) $userId;
    }
}
