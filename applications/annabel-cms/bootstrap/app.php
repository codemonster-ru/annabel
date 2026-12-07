<?php

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\ModuleProfile;
use Codemonster\Cms\Modules\Core\ModuleServiceProvider;
use Codemonster\Cms\Modules\Core\Services\NativeSchemaCommands;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Cms\Support\RuntimeDirectory;
use Codemonster\Database\ExecutableStepAction;
use Codemonster\Env\Env;
use Codemonster\Scheduler\Schedule;

require_once __DIR__ . '/../vendor/autoload.php';

$cmsProfile ??= ($cmsSetup ?? false) ? ModuleProfile::Setup : ModuleProfile::Maintenance;
foreach (['packages.php', 'config.php', 'routes.php'] as $cache) {
    $path = __DIR__ . '/cache/' . $cache;
    if (file_exists($path) || is_link($path)) {
        throw new ModuleBootFailure('unsafe_cms_bootstrap_cache');
    }
}

$cmsSchemaAction = null;
$cmsSchemaStatus = false;
$cmsScheduleRun = false;
if ($cmsProfile === ModuleProfile::Maintenance && PHP_SAPI === 'cli') {
    $command = $_SERVER['argv'][1] ?? null;
    if (in_array($command, ['config:cache', 'route:cache', 'optimize'], true)) {
        throw new ModuleBootFailure('global_cms_bootstrap_caches_disabled');
    }
    if (in_array($command, ['db:wipe', 'db:truncate'], true)) {
        throw new ModuleBootFailure('unsupported_cms_schema_command');
    }
    $cmsSchemaAction = match ($command) {
        'migrate' => ExecutableStepAction::Migrate,
        'migrate:rollback' => ExecutableStepAction::Rollback,
        'seed' => ExecutableStepAction::Seed,
        default => null,
    };
    $cmsSchemaStatus = $command === 'migrate:status';
    $cmsScheduleRun = $command === 'schedule:run';
    if ($cmsSchemaAction !== null || $cmsSchemaStatus || $cmsScheduleRun) {
        $root = dirname(__DIR__);
        if (is_file($root . '/.env')) {
            Env::load($root . '/.env');
        }
        $cmsOperationLock ??= new ModuleOperationLock($root, exclusive: !$cmsScheduleRun);
        $cmsOperationLock->requireWritersOpen();
        if ($cmsScheduleRun) {
            $cmsInstalledState = (new InstallationState($root . '/storage/app/setup/installed.json'))->data();
            if (($cmsInstalledState['phase'] ?? null) !== 'installed' || ($cmsInstalledState['legacy'] ?? false)) {
                throw new SetupFailure('service_unavailable', 503);
            }
            $cmsProfile = ModuleProfile::Runtime;
        }
    }
}

// Keep Framework's global fallback inside the release, even with no global views.
$base = dirname(__DIR__);
ArtifactIntegrity::path($base, 'resources/views', directory: true);
RuntimeDirectory::prepare($base, 'storage/cache/views');
$app = new Application($base);
$app->getContainer()->instance(Application::class, $app);

if (isset($cmsInstalledState) && !($cmsInstalledState['legacy'] ?? false) && !InstallationJournal::matchesRuntime($cmsInstalledState)) {
    throw new SetupFailure('service_unavailable', 503);
}

if ($cmsScheduleRun && config('cms.module_schema_maintenance') === true) {
    throw new SetupFailure('module_maintenance', 503);
}

$core = new ModuleServiceProvider($app);
$core->register($cmsOperationLock ?? null);
$core->boot(profile: $cmsProfile);

if ($cmsScheduleRun) {
    $schedule = $app->make(Schedule::class);
    require $base . '/app/Modules/AdminPages/schedule.php';
}

if ($cmsSchemaAction !== null || $cmsSchemaStatus) {
    NativeSchemaCommands::register($app, $cmsSchemaAction, $cmsOperationLock ?? null);
}

return $app;
