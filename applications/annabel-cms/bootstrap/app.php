<?php

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleServiceProvider;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Installation\SetupFailure;

require_once __DIR__ . '/../vendor/autoload.php';

$app = new Application(dirname(__DIR__));
$app->getContainer()->instance(Application::class, $app);

if (isset($cmsInstalledState) && !($cmsInstalledState['legacy'] ?? false) && !InstallationJournal::matchesRuntime($cmsInstalledState)) {
    throw new SetupFailure('service_unavailable', 503);
}

$core = new ModuleServiceProvider($app);
$core->register();
$core->boot(systemOnly: $cmsSetup ?? false);

return $app;
