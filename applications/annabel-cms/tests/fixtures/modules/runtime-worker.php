<?php

use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Models\User;
use Codemonster\Cms\Modules\Auth\Services\AccessConfirmation;
use Codemonster\Cms\Modules\Auth\Services\AccessState;
use Codemonster\Cms\Modules\Auth\Services\PermissionRegistry;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\ModuleProfile;
use Codemonster\Cms\Modules\Core\Services\ModuleActivationManager;
use Codemonster\Cms\Modules\Core\Services\ModuleInstaller;
use Codemonster\Cms\Modules\Core\Services\ModuleUpdater;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Http\Request;

$arguments = $_SERVER['argv'] ?? [];
$root = $arguments[1] ?? '';
$command = ($arguments[2] ?? '');
require $root . '/vendor/autoload.php';

try {
    if ($command === 'setup') {
        $cmsProfile = ModuleProfile::Setup;
    } else {
        $cmsInstalledState = (new InstallationState($root . '/storage/app/setup/installed.json'))->data();
        $cmsProfile = in_array($command, ['runtime', 'notice-service'], true) ? ModuleProfile::Runtime : ModuleProfile::Management;
    }
    $cmsOperationLock = new ModuleOperationLock($root, exclusive: !in_array($command, ['runtime', 'notice-service', 'setup', 'inventory', 'preview-noticeboard'], true));
    $start = hrtime(true);
    $app = require $root . '/bootstrap/app.php';
    $elapsed = (hrtime(true) - $start) / 1e6;
    if ($command === 'preview-noticeboard') {
        $user = User::findByUsername('s3admin');
        $actor = $user instanceof User ? $app->make(AccessState::class)->identity($user) : null;
        if ($actor === null) {
            throw new RuntimeException('fixture_administrator_missing');
        }
        $app->make(UserSessionInterface::class)->login($actor);
        $app->make(AccessConfirmation::class)->record($actor);
        $response = $app->handle(new Request(
            'GET',
            '/admin/settings/modules/data/northstar/noticeboard/plan',
            ['action' => 'install', 'artifact_digest' => $arguments[3]],
            [],
            ['Accept' => 'application/json'],
        ));
        echo json_encode([
            'status' => $response->getStatusCode(),
            'code' => $response->getHeaderLine('X-Annabel-Error-Code'),
            'cache_control' => $response->getHeaderLine('Cache-Control'),
            'body' => json_decode((string) $response->getContent(), true),
        ], JSON_THROW_ON_ERROR), PHP_EOL;

        return;
    }
    $moduleManager = $app->make(ModuleManager::class);
    $bootVerification = $moduleManager->artifactVerificationNanoseconds();
    match ($command) {
        'install' => $app->make(ModuleInstaller::class)->install(($arguments[3] ?? ''), static fn ($target, $connection, $prepare) => $connection->transaction($prepare)),
        'update' => $app->make(ModuleUpdater::class)->update(($arguments[3] ?? ''), static fn ($target, $connection, $prepare) => $connection->transaction($prepare)),
        'enable' => $app->make(ModuleActivationManager::class)->enable(($arguments[3] ?? '')),
        'disable' => $app->make(ModuleActivationManager::class)->disable(($arguments[3] ?? '')),
        'uninstall' => $app->make(ModuleInstaller::class)->uninstall(($arguments[3] ?? '')),
        default => null,
    };
    $files = array_values(array_filter(get_included_files(), static fn (string $path): bool => str_starts_with($path, $root . '/extensions/')));
    echo json_encode([
        'loaded' => array_keys($moduleManager->definitions()),
        'issues' => $moduleManager->issues(),
        'files' => array_map(static fn (string $path): string => basename($path), $files),
        'discovery_files' => array_values(array_filter(get_included_files(), static fn (string $path): bool => str_contains($path, '/bootstrap/providers/'))),
    'permission' => $app->make(PermissionRegistry::class)->has('example--demo.read'),
        'rendered' => $command === 'runtime' && in_array('example/demo', array_keys($moduleManager->definitions()), true)
            ? $app->getView()->render('example--demo::demo', ['value' => 'S3 reference']) : null,
        'bootstrap_ms' => $elapsed,
        'boot_verification_ns' => $bootVerification,
        'plan_ms' => $moduleManager->planningNanoseconds() / 1e6,
        'verification_ms' => is_callable([$moduleManager, 'artifactVerificationNanoseconds'])
            ? $moduleManager->artifactVerificationNanoseconds() / 1e6 : null,
        'notice' => $command === 'notice-service'
            ? $app->make(\AnnabelExtension\Northstar\Noticeboard\NoticeReader::class)->visibleMessage() : null,
    ], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
