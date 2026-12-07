<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Settings\Services;

use Codemonster\Cms\Modules\Settings\Models\SiteSetting;
use Codemonster\DateTime\DateTime;
use Codemonster\DateTime\InvalidDateTimeException;
use DateTimeInterface;
use DateTimeZone;

final readonly class SiteCalendar
{
    public const DATE_FORMATS = ['Y-m-d', 'd.m.Y', 'd/m/Y', 'm/d/Y'];
    public const TIME_FORMATS = ['H:i', 'g:i A'];

    private const LOCAL_MINUTE = 'Y-m-d\TH:i';
    private const TRANSITION_LOOKAROUND_SECONDS = 172_800;

    private DateTimeZone $zone;

    public function __construct(
        public string $timezone = 'UTC',
        private string $dateFormat = self::DATE_FORMATS[0],
        private string $timeFormat = self::TIME_FORMATS[0],
    ) {
        $this->zone = new DateTimeZone($timezone);
    }

    public static function fromSettings(SiteSetting $settings): self
    {
        return new self($settings->timezone ?? 'UTC', $settings->date_format ?? self::DATE_FORMATS[0], $settings->time_format ?? self::TIME_FORMATS[0]);
    }

    /** @return array{timezone: string, date_format: string, time_format: string} */
    public function payload(): array
    {
        return ['timezone' => $this->timezone, 'date_format' => $this->dateFormat, 'time_format' => $this->timeFormat];
    }

    public static function isLocalMinute(string $value): bool
    {
        return preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value) === 1;
    }

    public function resolveLocalMinute(string $value): ?DateTime
    {
        try {
            $wall = DateTime::fromFormat(self::LOCAL_MINUTE, $value);
        } catch (InvalidDateTimeException) {
            return null;
        }
        if ($wall->format(self::LOCAL_MINUTE) !== $value || (int) $wall->format('Y') < 1000) {
            return null;
        }

        // Test the possible offsets on both sides of a clock change so neither gaps
        // nor repeated wall minutes silently select a different publication instant.
        $wallTimestamp = (int) $wall->format('U');
        $transitions = $this->zone->getTransitions(
            $wallTimestamp - self::TRANSITION_LOOKAROUND_SECONDS,
            $wallTimestamp + self::TRANSITION_LOOKAROUND_SECONDS,
        );
        $resolved = null;
        foreach (array_unique(array_column($transitions ?: [], 'offset')) as $offset) {
            $instant = DateTime::fromTimestamp($wallTimestamp - $offset);
            if ($instant->toTimezone($this->zone)->format(self::LOCAL_MINUTE) !== $value) {
                continue;
            }
            if ($resolved !== null) {
                return null;
            }
            $resolved = $instant;
        }

        return $resolved !== null && (int) $resolved->format('Y') >= 1000 && (int) $resolved->format('Y') <= 9999
            ? $resolved
            : null;
    }

    public function format(DateTime $instant): string
    {
        return $instant->toTimezone($this->zone)->format($this->dateFormat . ' ' . $this->timeFormat);
    }

    public function wallMinute(?DateTimeInterface $instant): string
    {
        return $instant === null ? '' : DateTime::fromInterface($instant)->toTimezone($this->zone)->format(self::LOCAL_MINUTE);
    }
}
