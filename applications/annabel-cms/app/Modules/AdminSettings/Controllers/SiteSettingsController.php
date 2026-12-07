<?php

namespace Codemonster\Cms\Modules\AdminSettings\Controllers;

use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Settings\Models\SiteSetting;
use Codemonster\Cms\Modules\Settings\Services\SiteCalendar;
use Codemonster\Cms\Modules\Settings\Services\SiteSettings;
use Codemonster\Cms\Support\WriteRevision;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Validation\Validator;
use DateTimeZone;

class SiteSettingsController
{
    public function __construct(
        private AdminScreenRendererInterface $admin,
        private SiteSettings $settings,
        private Validator $validator,
    ) {
    }

    public function index(): Response
    {
        return $this->admin->renderAuthenticated('admin.settings.general');
    }

    public function data(): Response
    {
        return Response::json([
            'settings' => $this->payload($this->settings->current()),
            'calendar_options' => [
                'timezones' => DateTimeZone::listIdentifiers(),
                'date_formats' => SiteCalendar::DATE_FORMATS,
                'time_formats' => SiteCalendar::TIME_FORMATS,
            ],
            'csrf_token' => csrf_token(),
        ]);
    }

    public function update(Request $request): Response
    {
        $validated = $this->validator->validateOrFail([
            'site_name' => trim((string) $request->input('site_name')),
            'locale' => trim((string) $request->input('locale')),
        ], [
            'site_name' => 'required|string|max:120',
            'locale' => 'required|string|max:20',
        ], [
            'site_name' => 'site name',
        ]);

        if (preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $validated['locale']) !== 1) {
            return $this->invalidSetting('locale', 'The locale must be a valid language tag.');
        }

        $attributes = [
            'site_name' => $validated['site_name'],
            'locale' => $validated['locale'],
        ];
        $input = $request->input();
        $calendarOptions = [
            'timezone' => [DateTimeZone::listIdentifiers(), 'Choose a valid site time zone.'],
            'date_format' => [SiteCalendar::DATE_FORMATS, 'Choose a supported date format.'],
            'time_format' => [SiteCalendar::TIME_FORMATS, 'Choose a supported time format.'],
        ];
        foreach ($calendarOptions as $field => [$options, $message]) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if (!is_string($value) || !in_array($value, $options, true)) {
                return $this->invalidSetting($field, $message);
            }
            $attributes[$field] = $value;
        }

        $revision = WriteRevision::expected($request);
        if ($revision === null) {
            return WriteRevision::required();
        }
        $settings = $this->settings->update($attributes, $revision);
        if ($settings === null) {
            return WriteRevision::conflict();
        }

        return Response::json([
            'message' => 'Site settings updated successfully.',
            'settings' => $this->payload($settings),
        ]);
    }

    /** @return array{site_name: string, locale: string, revision: int, timezone: string, date_format: string, time_format: string} */
    private function payload(SiteSetting $settings): array
    {
        return [
            'site_name' => (string) $settings->site_name,
            'locale' => (string) $settings->locale,
            'revision' => $settings->revision,
        ] + SiteCalendar::fromSettings($settings)->payload();
    }

    private function invalidSetting(string $field, string $message): Response
    {
        return Response::json([
            'message' => 'The given data was invalid.',
            'errors' => [$field => [$message]],
        ], 422);
    }
}
