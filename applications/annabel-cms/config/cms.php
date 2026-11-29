<?php

return [
    'version' => '1.1.0',
    'password_reset_origin' => env('CMS_PASSWORD_RESET_ORIGIN'),
    'access_confirmation_seconds' => (int) env('CMS_ACCESS_CONFIRMATION_SECONDS', 900),
    'module_schema_maintenance' => env('CMS_MODULE_SCHEMA_MAINTENANCE', false, true),
    'update_channel' => 'stable',
];
