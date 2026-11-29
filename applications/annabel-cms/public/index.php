<?php

use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\ModuleProfile;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

require __DIR__ . '/../vendor/autoload.php';

$request = Request::capture();
$path = rtrim($request->uri(), '/');
$setupRequest = $path === '/setup' || str_starts_with($path, '/setup/');
$headers = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
if ($setupRequest) {
    ini_set('display_errors', '0');
    ini_set('zend.exception_ignore_args', '1');
    $_ENV['APP_DEBUG'] = $_SERVER['APP_DEBUG'] = 'false';
}

try {
    $setupDirectory = dirname(__DIR__) . '/storage/app/setup';
    $state = (new InstallationState($setupDirectory . '/installed.json'))->data();
    $installed = ($state['phase'] ?? null) === 'installed';
    if ($setupRequest && ($installed || !is_file($setupDirectory . '/authorization.json'))) {
        (new Response('', 404, $headers))->sendFor($request);

        return;
    }
    if (!$setupRequest && !$installed) {
        Response::redirect('/setup', 302, $headers)->sendFor($request);

        return;
    }
    $moduleManagement = $path === '/admin/settings/modules' || $path === '/admin/settings/modules/data'
        || str_starts_with($path, '/admin/settings/modules/data/');
    $management = $moduleManagement || in_array($path, ['/admin/login', '/admin/logout', '/admin/confirm-password', '/admin/password'], true);
    $exclusive = $moduleManagement && $request->method() === 'POST';
    $cmsProfile = $setupRequest ? ModuleProfile::Setup : ($management ? ModuleProfile::Management : ModuleProfile::Runtime);
    $cmsOperationLock = new ModuleOperationLock(dirname(__DIR__), exclusive: $exclusive);
    if (!$setupRequest && !$management
        && filter_var($_SERVER['CMS_MODULE_SCHEMA_MAINTENANCE'] ?? $_ENV['CMS_MODULE_SCHEMA_MAINTENANCE'] ?? false, FILTER_VALIDATE_BOOL)
    ) {
        throw new SetupFailure('module_maintenance', 503);
    }
    if ($installed) {
        $cmsInstalledState = $state;
    }
    $level = ob_get_level();
    ob_start();
    try {
        $app = require __DIR__ . '/../bootstrap/app.php';
        if (!$setupRequest && !$management && config('cms.module_schema_maintenance') === true) {
            throw new SetupFailure('module_maintenance', 503);
        }
        if (ob_get_level() !== $level + 1 || ob_get_length() !== 0) {
            throw new RuntimeException('unexpected_bootstrap_output');
        }
    } catch (Throwable $failure) {
        $reason = $failure instanceof \Codemonster\Cms\Modules\Core\ModuleBootFailure
            ? $failure->getMessage() : 'cms_bootstrap_failed';
        error_log('Annabel CMS bootstrap: ' . $reason);
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        (new Response('', $setupRequest ? 404 : 503, $headers))->sendFor($request);

        return;
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
    $response = $app->handle($request);
    if ($setupRequest) {
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }
    }
    $response->sendFor($request);
} catch (Throwable $exception) {
    if (!$setupRequest && !($exception instanceof SetupFailure)
        && !($exception instanceof \Codemonster\Cms\Modules\Core\ModuleBootFailure)) {
        throw $exception;
    }
    (new Response('', $setupRequest ? 404 : 503, $headers))->sendFor($request);
}
