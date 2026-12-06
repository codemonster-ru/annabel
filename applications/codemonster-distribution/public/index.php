<?php

declare(strict_types=1);

use Codemonster\Distribution\Http\Api;

try {
    $app = require dirname(__DIR__) . '/bootstrap/app.php';
    $app->make(Api::class)->handle($_SERVER);
} catch (Throwable $error) {
    Api::error($error);
}
