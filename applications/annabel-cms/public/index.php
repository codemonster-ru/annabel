<?php

use Codemonster\Cms\Support\Installation\InstallationState;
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
    $cmsSetup = $setupRequest;
    if ($installed) {
        $cmsInstalledState = $state;
    }
    $app = require __DIR__ . '/../bootstrap/app.php';
    $response = $app->handle($request);
    if ($setupRequest) {
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }
    }
    $response->sendFor($request);
} catch (Throwable $exception) {
    if (!$setupRequest && !($exception instanceof \Codemonster\Cms\Support\Installation\SetupFailure)) {
        throw $exception;
    }
    (new Response('', $setupRequest ? 404 : 503, $headers))->sendFor($request);
}
