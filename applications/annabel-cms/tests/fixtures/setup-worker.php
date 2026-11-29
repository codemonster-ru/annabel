<?php

use Codemonster\Cms\Modules\Admin\Services\AdminAssetManager;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Auth\Services\AdminAccountCreator;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Setup\Services\CmsInstaller;
use Codemonster\Cms\Modules\Setup\Services\DatabaseProbe;
use Codemonster\Cms\Modules\Setup\Services\DatabaseTarget;
use Codemonster\Cms\Modules\Setup\Services\EnvironmentFile;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Env\Env;
use Psr\Log\LoggerInterface;

if (PHP_SAPI !== 'cli' || getenv('ANNABEL_S2_MYSQL_TEST') !== '1') {
    exit(1);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$directory = $input['directory'];
foreach ([
    'APP_DEBUG' => 'false',
    'SESSION_DRIVER' => 'array',
    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => $input['host'],
    'DB_PORT' => (string) $input['port'],
    'DB_DATABASE' => $input['database'],
    'DB_USERNAME' => $input['username'],
    'DB_PASSWORD' => $input['password'],
] as $key => $value) {
    $_ENV[$key] = $value;
}
if (is_file($directory . '/.env')) {
    $values = Env::parseToArray((string) file_get_contents($directory . '/.env'));
    if (isset($values['CMS_INSTALLATION_ID'])) {
        $_ENV['CMS_INSTALLATION_ID'] = $values['CMS_INSTALLATION_ID'];
    }
}
$cmsSetup = true;
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$state = new class ($directory . '/installed.json', $input['stop_after'] ?? null) extends InstallationState {
    public function __construct(string $path, private ?string $stopAfter)
    {
        parent::__construct($path);
    }

    /** @param array<string, mixed> $data */
    public function write(array $data): void
    {
        if ($data['phase'] === $this->stopAfter) {
            posix_kill(getmypid(), SIGKILL);
        }
        parent::write($data);
    }
};
$installer = new CmsInstaller(
    $app,
    new EnvironmentFile($directory . '/.env'),
    $state,
    app(ModuleManager::class),
    app(AdminAccountCreator::class),
    new DatabaseProbe(),
    app(AccessTransaction::class),
    app(AdminAssetManager::class),
    app(LoggerInterface::class),
);

try {
    $database = (array) config('database.connections.mysql');
    $status = $input['method'] === 'repair' ? $installer->repair($input['legacy'] ?? false) : $installer->status();
    $administrator = [
        'username' => 'test-admin',
        'email' => 'test-admin@example.test',
        'password' => bin2hex(random_bytes(24)),
    ];
    if ($input['method'] === 'start') {
        $status = $installer->start(DatabaseTarget::from($database), $database);
    } elseif ($input['method'] === 'advance') {
        $status = $installer->advance($status['installation_id'], $status['revision'], $administrator);
    } elseif ($input['method'] === 'through') {
        while ($status['phase'] !== $input['phase']) {
            $status = $installer->advance($status['installation_id'], $status['revision'], $administrator);
        }
    }
    fwrite(STDOUT, json_encode($status, JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (SetupFailure $error) {
    fwrite(STDOUT, json_encode(['code' => $error->reason], JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(3);
} catch (Throwable $error) {
    fwrite(STDOUT, json_encode(['code' => 'operation_failed', 'type' => get_class($error)], JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(4);
}
