<?php

return [
    'version' => '1.1.0',
    'origin' => env('CMS_ORIGIN'),
    'password_reset_enabled' => env('CMS_EMAIL_RESET_ENABLED', false, true) === true,
    'account_email_enabled' => env('CMS_ACCOUNT_EMAIL_ENABLED', false, true) === true,
    'admin_locale' => env('CMS_ADMIN_LOCALE', 'en'),
    'setup_locale' => env('CMS_SETUP_LOCALE', 'en'),
    'content_preview_qualified' => env('CMS_CONTENT_PREVIEW_QUALIFIED', false, true) === true,
    'password_reset_origin' => env('CMS_PASSWORD_RESET_ORIGIN', env('CMS_ORIGIN')),
    'access_confirmation_seconds' => (int) env('CMS_ACCESS_CONFIRMATION_SECONDS', 900),
    'session_idle_seconds' => (int) env('CMS_SESSION_IDLE_SECONDS', 1800),
    'session_absolute_seconds' => (int) env('CMS_SESSION_ABSOLUTE_SECONDS', 86400),
    'remember_seconds' => (int) env('CMS_REMEMBER_SECONDS', 2592000),
    'module_schema_maintenance' => env('CMS_MODULE_SCHEMA_MAINTENANCE', false, true),
    'update_channel' => 'stable',
];
