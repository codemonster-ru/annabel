<?php

use Codemonster\Cms\Modules\Admin\Middleware\RequirePermission;
use Codemonster\Cms\Modules\AdminSettings\Controllers\SiteSettingsController;
use Codemonster\Cms\Support\Installation\Middleware\RequireInstalled;

router()->get('/admin/settings/general', [SiteSettingsController::class, 'index'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'settings.view');

router()->get('/admin/settings/general/data', [SiteSettingsController::class, 'data'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'settings.view');

router()->post('/admin/settings/general/data', [SiteSettingsController::class, 'update'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'settings.update');

router()->get('/admin/settings/themes', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'index'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.view');

router()->get('/admin/settings/themes/data', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'data'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.view');

router()->get('/admin/settings/themes/published-pages', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'publishedPages'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.view');

router()->get('/admin/settings/themes/activation-plan', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'activationPlan'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.activate');

router()->get('/admin/settings/themes/image', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'image'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.view');

router()->post('/admin/settings/themes/{operation}', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'write'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.activate,themes.settings.update')
    ->where('operation', 'activate|save|reset|restore');

router()->post('/admin/settings/themes/preview', [\Codemonster\Cms\Modules\AdminSettings\Controllers\ThemeController::class, 'handoff'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'themes.preview');
