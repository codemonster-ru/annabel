<?php

namespace Codemonster\Cms\Modules\Settings\Models;

use Codemonster\Database\ORM\Model;

/**
 * @property int|string $id
 * @property string $site_name
 * @property string $locale
 * @property int $revision
 */
class SiteSetting extends Model
{
    protected string $table = 'site_settings';

    /** @var array<string, string> */
    protected array $casts = ['revision' => 'integer'];

    /** @var list<string> */
    protected array $fillable = [
        'id',
        'site_name',
        'locale',
    ];
}
