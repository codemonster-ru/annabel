<?php

declare(strict_types=1);

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\ModuleProfile;
use Codemonster\Cms\Modules\Pages\Controllers\PageController;
use Codemonster\Cms\Modules\Pages\Services\PageResolver;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\SessionRequestLock;
use Codemonster\Cms\Support\Themes\ThemePreview;
use Codemonster\Env\Env;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

$base = dirname(__DIR__);
require $base . '/vendor/autoload.php';

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
$request = Request::capture()->withCookieParams($_COOKIE);
$headers = [
    'Cache-Control' => 'private, no-store',
    'X-Robots-Tag' => 'noindex, nofollow',
    'Referrer-Policy' => 'no-referrer',
    'Content-Security-Policy' => PageController::PUBLIC_HEADERS['Content-Security-Policy'] . "; frame-ancestors 'none'",
    'X-Content-Type-Options' => 'nosniff',
];
$level = ob_get_level();
ob_start();
try {
    if (is_file($base . '/.env')) {
        Env::load($base . '/.env');
    }
    $origin = ThemePreview::origin();
    $routes = [
        'POST /preview/handoff', 'POST /preview/exit', 'GET /preview/exit',
        'GET /preview', 'GET /preview/', 'GET /preview/404',
    ];
    $previewPath = $request->uri();
    $method = $request->method();
    $page = [];
    $qualified = in_array($method . ' ' . $previewPath, $routes, true)
        || ($method === 'GET' && preg_match('~\A/preview/pages/([A-Za-z0-9](?:[A-Za-z0-9-]{0,118}[A-Za-z0-9])?)\z~D', $previewPath, $page));
    if ($origin === null || !$qualified || isset($_COOKIE[SessionRequestLock::COOKIE_NAME]) || isset($_COOKIE['annabel_remember'])) {
        throw new HttpException(404);
    }
    Ingress::accept($request, $origin, env('CMS_TRUSTED_PROXY', ''));
    $sourceOrigin = Ingress::authority(env('CMS_ORIGIN'));
    if ($method === 'POST') {
        $received = $request->header('Origin');
        $expected = $previewPath === '/preview/handoff' ? $sourceOrigin : Ingress::authority($origin);
        // The no-referrer exit document sends a null Origin on form navigation.
        $sameOriginExit = $previewPath === '/preview/exit' && $received === 'null' && $request->header('Sec-Fetch-Site') === 'same-origin';
        if (Ingress::authority($received) !== $expected && !$sameOriginExit) {
            throw new HttpException(403);
        }
    }
    if ($request->query('handoff') !== null) {
        throw new HttpException(400);
    }
    $cmsInstalledState = (new InstallationState($base . '/storage/app/setup/installed.json'))->data();
    if (($cmsInstalledState['phase'] ?? null) !== 'installed') {
        throw new HttpException(503);
    }

    $cmsProfile = ModuleProfile::Runtime;
    $cmsOperationLock = new ModuleOperationLock($base, exclusive: false);
    $cmsOperationLock->requireWritersOpen();
    // Framework boot gets an empty, request-local ID. No CMS session cookies are sent.
    $_COOKIE[SessionRequestLock::COOKIE_NAME] = bin2hex(random_bytes(16));
    $app = require $base . '/bootstrap/app.php';
    unset($_COOKIE[SessionRequestLock::COOKIE_NAME]);
    if (config('cms.module_schema_maintenance', false) === true) {
        throw new HttpException(503);
    }
    $app->getContainer()->instance(Request::class, $request);

    $preview = $app->make(ThemePreview::class);
    $cookie = $request->getCookieParams()[ThemePreview::COOKIE] ?? null;
    $cookieOptions = ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];
    if ($previewPath === '/preview/handoff') {
        $session = $preview->redeem($request->input('handoff'));
        $response = Response::redirect('/preview/', 303, $headers)->withCookie(
            ThemePreview::COOKIE,
            $session['token'],
            $cookieOptions + ['max_age' => $session['maxAge'], 'expires' => time() + $session['maxAge']],
        );
    } elseif ($previewPath === '/preview/exit') {
        $preview->session($cookie);
        $csrf = hash('sha256', 'annabel-preview-exit:' . $cookie);
        if ($method === 'POST') {
            $submitted = $request->input('_token');
            if (!is_string($submitted) || !hash_equals($csrf, $submitted)) {
                throw new HttpException(403);
            }
            $preview->exit($cookie);
            $response = Response::redirect('https://' . $sourceOrigin . '/admin/settings/themes', 303, $headers)
                ->withCookie(ThemePreview::COOKIE, '', $cookieOptions + ['max_age' => 0, 'expires' => 1]);
        } else {
            $response = new Response(
                '<!doctype html><html lang="en"><meta charset="utf-8"><title>Exit preview</title>'
                . '<main><h1>Exit preview</h1><form action="/preview/exit" method="post"><input type="hidden" name="_token" value="'
                . $csrf . '"><button type="submit">Exit preview</button></form></main></html>',
                200,
                $headers + ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }
    } else {
        $context = $preview->session($cookie);
        $pages = $app->make(PageResolver::class);
        $home = $previewPath === '/preview' || $previewPath === '/preview/';
        $record = $home ? $pages->home() : (isset($page[1]) ? $pages->bySlug($page[1]) : null);
        $response = $app->make(PageController::class)->render($record, $home ? 'home' : 'page', $context);
    }
} catch (HttpException $error) {
    $status = $error->getStatusCode();
    if (preg_match('/\Apreview_[a-z_]+\z/D', $error->getMessage())) {
        error_log('Annabel theme preview denied: ' . $error->getMessage());
    }
    $response = new Response('Theme preview is unavailable.', $status, $headers);
} catch (\Codemonster\Cms\Support\Installation\SetupFailure $error) {
    $response = new Response('Theme preview is unavailable.', $error->status === 400 ? 400 : 503, $headers);
} catch (\Throwable $error) {
    error_log('Annabel theme preview unavailable: ' . $error::class);
    $response = new Response('Theme preview is unavailable.', 503, $headers);
} finally {
    while (ob_get_level() > $level) {
        ob_end_clean();
    }
}
header_remove('Set-Cookie');
foreach ($headers as $name => $value) {
    $response->header($name, $value);
}
$response->sendFor($request);
