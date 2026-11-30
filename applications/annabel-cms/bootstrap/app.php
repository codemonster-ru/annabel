<?php

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Modules\Core\ModuleProfile;
use Codemonster\Cms\Modules\Core\ModuleServiceProvider;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Cms\Support\RuntimeDirectory;

require_once __DIR__ . '/../vendor/autoload.php';

$cmsProfile ??= ($cmsSetup ?? false) ? ModuleProfile::Setup : ModuleProfile::Maintenance;
foreach (['packages.php', 'config.php', 'routes.php'] as $cache) {
    $path = __DIR__ . '/cache/' . $cache;
    if (file_exists($path) || is_link($path)) {
        throw new ModuleBootFailure('unsafe_cms_bootstrap_cache');
    }
}

if ($cmsProfile === ModuleProfile::Maintenance && PHP_SAPI === 'cli') {
    $command = $_SERVER['argv'][1] ?? null;
    if (in_array($command, ['config:cache', 'route:cache', 'optimize'], true)) {
        throw new ModuleBootFailure('global_cms_bootstrap_caches_disabled');
    }
    if (in_array($command, ['migrate', 'migrate:rollback', 'seed'], true)) {
        $cmsOperationLock ??= new ModuleOperationLock(dirname(__DIR__), exclusive: true);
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

$core = new ModuleServiceProvider($app);
$core->register($cmsOperationLock ?? null);
$core->boot(profile: $cmsProfile);

return $app;
