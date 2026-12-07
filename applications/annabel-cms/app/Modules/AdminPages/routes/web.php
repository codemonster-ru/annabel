<?php

use Codemonster\Cms\Modules\Admin\Middleware\RequirePermission;
use Codemonster\Cms\Modules\AdminPages\Controllers\ContentPreviewController;
use Codemonster\Cms\Modules\AdminPages\Controllers\MediaController;
use Codemonster\Cms\Modules\AdminPages\Controllers\PageManagementController;
use Codemonster\Cms\Support\Installation\Middleware\RequireInstalled;

router()->get('/admin/media', [MediaController::class, 'index'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'media.view');

router()->get('/admin/media/data', [MediaController::class, 'data'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'media.view');

router()->get('/admin/media/{id}/preview', [MediaController::class, 'preview'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'media.view')
    ->where('id', '[0-9a-f]{32}');

router()->post('/admin/media/upload', [MediaController::class, 'upload'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'media.upload');

router()->post('/admin/media/{id}/metadata', [MediaController::class, 'metadata'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'media.update')
    ->where('id', '[0-9a-f]{32}');

router()->post('/admin/media/{id}/delete', [MediaController::class, 'delete'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'media.delete')
    ->where('id', '[0-9a-f]{32}');

router()->get('/admin/pages', [PageManagementController::class, 'index'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.view');

router()->get('/admin/pages/create', [PageManagementController::class, 'create'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.create');

router()->get('/admin/pages/{id}/edit', [PageManagementController::class, 'edit'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.update,pages.update.own')
    ->where('id', '\\d+');

router()->get('/admin/pages/data', [PageManagementController::class, 'data'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.view');

router()->get('/admin/pages/data/{id}', [PageManagementController::class, 'showData'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.update,pages.update.own')
    ->where('id', '\\d+');

router()->post('/admin/pages/preferences', [PageManagementController::class, 'updatePreferences'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.view');

router()->post('/admin/pages/data', [PageManagementController::class, 'store'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.create');

router()->post('/admin/pages/data/{id}', [PageManagementController::class, 'update'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.update,pages.update.own')
    ->where('id', '\\d+');

router()->post('/admin/pages/data/{id}/delete', [PageManagementController::class, 'destroy'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.delete,pages.delete.own')
    ->where('id', '\\d+');

router()->get('/admin/pages/components', [PageManagementController::class, 'componentOptions'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.create,pages.update,pages.update.own');

router()->post('/admin/pages/structured', [PageManagementController::class, 'storeStructured'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.create');

router()->post('/admin/pages/structured/{id}', [PageManagementController::class, 'updateStructured'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.update,pages.update.own')
    ->where('id', '\d+');

router()->post('/admin/pages/content-preview', [ContentPreviewController::class, 'show'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.create');

router()->post('/admin/pages/content-preview/{id}', [ContentPreviewController::class, 'show'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'pages.update,pages.update.own')
    ->where('id', '\d+');
