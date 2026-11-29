<?php

use Codemonster\Cms\Modules\Admin\Controllers\AdminAuthController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminCredentialsController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminPasswordResetController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminShellController;
use Codemonster\Cms\Modules\Admin\Middleware\RequireAuthenticated;
use Codemonster\Cms\Modules\Admin\Middleware\RequirePermission;
use Codemonster\Cms\Support\Installation\Middleware\RequireInstalled;
use Codemonster\Security\RateLimiting\ThrottleRequests;

router()->get('/admin', [AdminShellController::class, 'index'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access');
router()->get('/admin/login', [AdminAuthController::class, 'showLogin'])
    ->middleware(RequireInstalled::class);
router()->get('/admin/forgot-password', [AdminPasswordResetController::class, 'forgotPassword'])
    ->middleware(RequireInstalled::class);
router()->get('/admin/reset-password', [AdminPasswordResetController::class, 'showResetPassword'])
    ->middleware(RequireInstalled::class);
router()->post('/admin/login', [AdminAuthController::class, 'login'])
    ->middleware(RequireInstalled::class)
    ->middleware(ThrottleRequests::class, '5,60');
router()->post('/admin/forgot-password', [AdminPasswordResetController::class, 'sendForgotPassword'])
    ->middleware(RequireInstalled::class)
    ->middleware(ThrottleRequests::class, '5,60');
router()->post('/admin/reset-password', [AdminPasswordResetController::class, 'resetPassword'])
    ->middleware(RequireInstalled::class)
    ->middleware(ThrottleRequests::class, '5,60');
router()->post('/admin/logout', [AdminAuthController::class, 'logout'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequireAuthenticated::class);

router()->get('/admin/password', [AdminCredentialsController::class, 'password'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequireAuthenticated::class);
router()->post('/admin/password', [AdminCredentialsController::class, 'change'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequireAuthenticated::class)
    ->middleware(ThrottleRequests::class, '5,60');
router()->post('/admin/confirm-password', [AdminCredentialsController::class, 'confirm'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access')
    ->middleware(ThrottleRequests::class, '5,60');
