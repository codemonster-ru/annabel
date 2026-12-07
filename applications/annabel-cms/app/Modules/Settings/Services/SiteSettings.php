<?php

namespace Codemonster\Cms\Modules\Settings\Services;

use Codemonster\Cms\Modules\Settings\Models\SiteSetting;
use Codemonster\DateTime\DateTime;
use Psr\Clock\ClockInterface;

class SiteSettings
{
    private const SETTINGS_ID = 1;

    public function __construct(private ClockInterface $clock)
    {
    }

    public function current(): SiteSetting
    {
        $settings = SiteSetting::find(self::SETTINGS_ID);

        if (!$settings instanceof SiteSetting) {
            throw new \RuntimeException('Site settings are missing. Run the CMS database seeds.');
        }

        return $settings;
    }

    public function calendar(): SiteCalendar
    {
        return SiteCalendar::fromSettings($this->current());
    }

    /**
     * @param array{site_name: string, locale: string, timezone?: string, date_format?: string, time_format?: string} $attributes
     */
    public function update(array $attributes, int $revision): ?SiteSetting
    {
        $attributes += $this->calendar()->payload();
        $attributes['revision'] = $revision + 1;
        $updated = db()->table('site_settings')
            ->where('id', self::SETTINGS_ID)
            ->where('revision', $revision)
            ->update($attributes + [
                'updated_at' => DateTime::now($this->clock, 'UTC')->format(DateTime::DATABASE_FORMAT),
            ]);

        return $updated === 1 ? new SiteSetting(['id' => self::SETTINGS_ID] + $attributes, true) : null;
    }
}
