<?php

use Codemonster\Cms\Modules\Admin\Services\RememberCookieResponseFactory;
use Codemonster\Cms\Modules\Auth\Services\RememberMeService;
use Codemonster\Cms\Modules\Core\ModuleIncomingRequest;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\ModuleProfile;
use Codemonster\Cms\Support\Components\ComponentTransport;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Cms\Support\Lifecycle\OperationJournal;
use Codemonster\Cms\Support\SessionRequestLock;
use Codemonster\Cms\Support\WebSessionPolicy;
use Codemonster\Env\Env;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Session\UnreadableSession;

require __DIR__ . '/../vendor/autoload.php';

$transportRejection = ComponentTransport::rejection($_SERVER);
if ($transportRejection !== null) {
    http_response_code($transportRejection);
    header('Cache-Control: private, no-store');
    header('Content-Type: application/json');
    echo '{"message":"The structured request could not be accepted.","code":"content_transport"}';

    return;
}
$moduleRequestOwner = ModuleIncomingRequest::owner($_SERVER);
$request = $moduleRequestOwner === null ? Request::capture()->withCookieParams($_COOKIE) : ModuleIncomingRequest::head();
$path = rtrim($request->uri(), '/');
$setupRequest = $path === '/setup' || str_starts_with($path, '/setup/');
$adminRequest = $path === '/admin' || str_starts_with($path, '/admin/');
$accountLinkRequest = in_array($path, [
    '/admin/forgot-password', '/admin/reset-password', '/admin/invitation', '/admin/verify-email',
], true);
$headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', '0');
if ($setupRequest || $accountLinkRequest) {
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
    if (is_file(dirname(__DIR__) . '/.env')) {
        Env::load(dirname(__DIR__) . '/.env');
    }
    if (!$setupRequest && !$installed) {
        Response::redirect('/setup', 302, $headers)->sendFor($request);

        return;
    }
    if (!class_exists(UnreadableSession::class)) {
        throw new SetupFailure('session_release_required', 503);
    }
    Ingress::accept(
        $request,
        env($setupRequest ? 'CMS_SETUP_ORIGIN' : 'CMS_ORIGIN'),
        env('CMS_TRUSTED_PROXY', ''),
    );
    $sessionConfig = require dirname(__DIR__) . '/config/session.php';
    WebSessionPolicy::requireSafe($sessionConfig, dirname(__DIR__), $setupRequest);
    $moduleManagement = $path === '/admin/settings/modules' || $path === '/admin/settings/modules/data'
        || str_starts_with($path, '/admin/settings/modules/data/');
    $themePlan = $path === '/admin/settings/themes/activation-plan';
    $themeActivation = $path === '/admin/settings/themes/activate'
        && env('CMS_EXTENSION_LIFECYCLE_DIR') !== null && $request->method() === 'POST';
    $systemStatus = env('CMS_EXTENSION_LIFECYCLE_DIR') !== null && $request->method() === 'GET'
        && in_array($path, ['/admin/settings/system/updates', '/admin/settings/system/updates/data', '/admin/settings/system/distribution/data'], true);
    $management = $moduleManagement || $themePlan || $themeActivation || $systemStatus || in_array($path, ['/admin/login', '/admin/logout', '/admin/confirm-password', '/admin/password'], true);
    $exclusive = $themeActivation || ($moduleManagement && $request->method() === 'POST');
    $cmsProfile = $setupRequest ? ModuleProfile::Setup : ($management ? ModuleProfile::Management : ModuleProfile::Runtime);
    $cmsOperationLock = new ModuleOperationLock(dirname(__DIR__), exclusive: $exclusive, useInstallationFence: !$setupRequest);
    $schemaOperation = $moduleManagement && $request->method() === 'POST'
        && env('CMS_EXTENSION_LIFECYCLE_DIR') !== null && preg_match('~/(?:install|update|transition-enable)$~D', $path) === 1;
    $readinessId = $_SERVER['ANNABEL_LIFECYCLE_READINESS'] ?? null;
    $readiness = is_string($readinessId) && $request->method() === 'GET' && $_COOKIE === []
        && in_array($path, ['', '/admin/login'], true)
        && $cmsOperationLock->writersClosedFor() === $readinessId;
    $confirmationId = $_SERVER['ANNABEL_LIFECYCLE_CONFIRMATION'] ?? null;
    $maintenanceConfirmation = is_string($confirmationId) && $cmsOperationLock->writersClosedFor() === $confirmationId
        && (($path === '/admin/login' && in_array($request->method(), ['GET', 'POST'], true))
            || ($path === '/admin/confirm-password' && $request->method() === 'POST'));
    if (!$setupRequest && !$schemaOperation && !$readiness && !$maintenanceConfirmation && !$systemStatus
        && (!$moduleManagement || $request->method() !== 'GET')
    ) {
        $cmsOperationLock->requireWritersOpen();
    }
    if ($readiness) {
        define('ANNABEL_LIFECYCLE_EPHEMERAL_SESSION', true);
    }
    $sessionRequestLock = SessionRequestLock::acquire($sessionConfig['path'], $request->getCookieParams());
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
        if ($maintenanceConfirmation) {
            $attempt = $app->make(OperationJournal::class)->find($state['id'], $confirmationId);
            $receipts = json_decode($attempt['receipts'] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
            $manifest = $attempt === null ? null : $cmsOperationLock->boundTransition($confirmationId, $attempt['fingerprint']);
            if (($attempt['phase'] ?? null) !== 'applying' || (end($receipts)['step'] ?? null) !== 'theme_reconciled'
                || $manifest === null || !$manifest->description()['target']['owner']['enabled']
                || $manifest->description()['target']['release'] !== env('CMS_EXTENSION_RELEASE_SHA256')
            ) {
                throw new SetupFailure('extension_confirmation_control_unavailable', 503);
            }
        }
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
        $response = new Response('', $setupRequest ? 404 : 503, $headers);
        if ($failure instanceof UnreadableSession) {
            if (!$setupRequest) {
                $response = $request->wantsJson() ? Response::json(['message' => 'Sign in again.'], 401, $headers)
                    : Response::redirect('/admin/login', 303, $headers);
            }
            $response = $response->withCookie(SessionRequestLock::COOKIE_NAME, '', [
                'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => $sessionConfig['cookie']['samesite'],
                'expires' => 1, 'max_age' => 0,
            ]);
        }
        $response->sendFor($request);

        return;
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
    if ($moduleRequestOwner !== null) {
        $module = $app->make(ModuleManager::class)->definitions()[$moduleRequestOwner] ?? null;
        if ($module?->schemaVersion === 1) {
            $request = Request::capture()->withCookieParams($_COOKIE);
        } elseif ($module?->schemaVersion === 2) {
            $captured = ModuleIncomingRequest::capture($request);
            if ($captured instanceof Response) {
                $captured->sendFor($request);

                return;
            }
            $request = $captured;
        }
    }
    $app->getContainer()->instance(Request::class, $request);
    $response = $app->handle($request);
    if (!$setupRequest && ($replacement = $app->make(RememberMeService::class)->takeReplacement()) !== null) {
        $rememberCookies = $app->make(RememberCookieResponseFactory::class);
        $response = $rememberCookies->withRememberToken($response, $replacement['value'], $replacement['expires']);
    }
    if ($setupRequest || $accountLinkRequest) {
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }
    } elseif ($adminRequest) {
        $response->header('Cache-Control', $headers['Cache-Control']);
    }
    if ($readiness) {
        header_remove('Set-Cookie');
        $response->header('Cache-Control', 'private, no-store');
        $response->header('X-Annabel-Readiness-Operation', $readinessId);
        $response->header('X-Annabel-Readiness-Release', (string) env('CMS_EXTENSION_RELEASE_SHA256'));
    }
    $response->sendFor($request);
} catch (Throwable $exception) {
    if (!$setupRequest && !($exception instanceof SetupFailure)
        && !($exception instanceof \Codemonster\Cms\Modules\Core\ModuleBootFailure)) {
        throw $exception;
    }
    $status = $exception instanceof SetupFailure && $exception->status === 400 ? 400 : 503;
    (new Response('', $setupRequest ? 404 : $status, $headers))->sendFor($request);
} finally {
    if (isset($sessionRequestLock)) {
        fclose($sessionRequestLock);
    }
}
