<?php

use Codemonster\Cms\Modules\Admin\Controllers\AdminAccountEmailController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminAuthController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminCredentialsController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminPasswordResetController;
use Codemonster\Cms\Modules\Admin\Controllers\AdminShellController;
use Codemonster\Cms\Modules\Admin\Middleware\AdminThrottle;
use Codemonster\Cms\Modules\Admin\Middleware\RequireAuthenticated;
use Codemonster\Cms\Modules\Admin\Middleware\RequirePermission;
use Codemonster\Cms\Support\Installation\Middleware\RequireInstalled;

router()->get('/admin', [AdminShellController::class, 'index'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access');
router()->get('/admin/login', [AdminAuthController::class, 'showLogin'])
    ->middleware(RequireInstalled::class);
router()->get('/admin/forgot-password', [AdminPasswordResetController::class, 'forgotPassword'])
    ->middleware(RequireInstalled::class);
router()->get('/admin/reset-password', [AdminPasswordResetController::class, 'showResetPassword'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'reset-view');
router()->post('/admin/login', [AdminAuthController::class, 'login'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'login');
router()->post('/admin/forgot-password', [AdminPasswordResetController::class, 'sendForgotPassword'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'reset-request');
router()->post('/admin/reset-password', [AdminPasswordResetController::class, 'resetPassword'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'reset-consume');
router()->post('/admin/logout', [AdminAuthController::class, 'logout'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequireAuthenticated::class);

router()->get('/admin/password', [AdminCredentialsController::class, 'password'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequireAuthenticated::class);
router()->post('/admin/password', [AdminCredentialsController::class, 'change'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequireAuthenticated::class)
    ->middleware(AdminThrottle::class, 'change');
router()->post('/admin/confirm-password', [AdminCredentialsController::class, 'confirm'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access')
    ->middleware(AdminThrottle::class, 'confirm');

router()->post('/admin/account/locale', [AdminCredentialsController::class, 'locale'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access');

router()->post('/admin/users/data/{id}/invite', [AdminAccountEmailController::class, 'invite'])
    ->where('id', '\\d+')
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access')
    ->middleware(AdminThrottle::class, 'account-email-request');
router()->post('/admin/account/verify-email', [AdminAccountEmailController::class, 'requestVerification'])
    ->middleware(RequireInstalled::class)
    ->middleware(RequirePermission::class, 'admin.access')
    ->middleware(AdminThrottle::class, 'account-email-request');
router()->get('/admin/invitation', [AdminAccountEmailController::class, 'invitation'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'account-email-view');
router()->post('/admin/invitation', [AdminAccountEmailController::class, 'accept'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'account-email-consume');
router()->get('/admin/verify-email', [AdminAccountEmailController::class, 'verification'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'account-email-view');
router()->post('/admin/verify-email', [AdminAccountEmailController::class, 'verify'])
    ->middleware(RequireInstalled::class)
    ->middleware(AdminThrottle::class, 'account-email-consume');
