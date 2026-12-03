<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Closure;
use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Admin\Services\AdminAssetManager;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Auth\Services\AdminAccountCreator;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\Services\BundledSchemaPlan;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Cms\Support\Lifecycle\ExecutableSchemaGuard;
use Codemonster\Cms\Support\Lifecycle\SchemaLock;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemeRegistry;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\DatabaseManager;
use Codemonster\Database\ExecutableStepAction as Action;
use Codemonster\Database\ExecutableStepPhase as Phase;
use Codemonster\Database\Migrations\Migration;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Seeders\SeederRunner;
use Codemonster\Database\Seeders\SeedPathResolver;
use Psr\Log\LoggerInterface;

final class CmsInstaller
{
    public function __construct(
        private Application $app,
        private EnvironmentFile $environment,
        private InstallationState $state,
        private ModuleManager $modules,
        private AdminAccountCreator $admins,
        private DatabaseProbe $probe,
        private AccessTransaction $access,
        private AdminAssetManager $assets,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed> */
    public function status(): array
    {
        $local = $this->state->data();

        return $local === null ? ['state' => 'ready'] : [
            'state' => $local['phase'] === 'installed' ? 'installed' : (isset($local['error']) ? 'recovery' : 'installing'),
            'phase' => $local['phase'],
            'installation_id' => $local['id'] ?? null,
            'revision' => $local['revision'] ?? null,
            'error' => $local['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $credentials */
    public function check(array $target, #[\SensitiveParameter] array $credentials): void
    {
        $this->withDatabase($target, $credentials, function (ConnectionInterface $db, string $server): void {
            $local = $this->state->data();
            if ($local !== null && $local['phase'] !== 'installed') {
                if ($local['server'] !== $server || $local['phase'] !== 'configure') {
                    throw new SetupFailure('recovery_required');
                }
            }
            $this->probe->assertEmpty($db);
        }, lock: false);
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $credentials
     * @return array<string, mixed>
     */
    public function start(array $target, #[\SensitiveParameter] array $credentials, ?int $generation = null, ?callable $authorize = null): array
    {
        return $this->state->locked(function () use ($target, $credentials, $generation, $authorize): array {
            if ($authorize !== null) {
                $authorize();
            }
            $local = $this->state->data();
            if (($local === null && config('database.installation_id') !== null)
                || ($local !== null && ($local['phase'] !== 'configure' || $local['target'] !== $target))
            ) {
                throw new SetupFailure('recovery_required');
            }
            if (!extension_loaded('pdo_mysql') || !extension_loaded('sodium')
                || is_file($this->app->getBasePath() . '/bootstrap/cache/config.php')
            ) {
                throw new SetupFailure('requirements_failed', 422);
            }
            $this->assets->entrypoints();

            return $this->withDatabase($target, $credentials, function (ConnectionInterface $db, string $server) use ($target, $credentials, $generation, $local): array {
                $plan = $this->plan();
                if ($local !== null && ($local['server'] !== $server || $local['plan'] !== $plan)) {
                    throw new SetupFailure('recovery_required');
                }
                $objects = $this->probe->objects($db);
                $journalOnly = count($objects) === 1 && $objects[0]['name'] === InstallationJournal::TABLE && $objects[0]['engine'] === 'InnoDB';
                if ($objects !== [] && ($local === null || !$journalOnly || !$this->journalShape($db))) {
                    throw new SetupFailure('database_not_empty');
                }
                $local ??= [
                    'version' => 1, 'id' => bin2hex(random_bytes(16)), 'target' => $target, 'server' => $server,
                    'plan' => $plan, 'generation' => $generation, 'phase' => 'configure', 'revision' => 0,
                ];
                $existing = $journalOnly ? InstallationJournal::read($db) : null;
                if ($existing !== null && ($existing['installation_id'] !== $local['id']
                    || $existing['plan'] !== $local['plan'] || $existing['phase'] !== 'migrations')
                ) {
                    throw new SetupFailure('recovery_required');
                }
                $this->state->write($local);
                try {
                    $this->writeConfiguration($local, $credentials);
                    if (!$journalOnly) {
                        InstallationJournal::create($db);
                    }
                    if ($existing === null) {
                        $this->insertJournal($db, $local, 'migrations');
                    }

                    return $this->checkpoint($local, 'migrations');
                } catch (\Throwable $error) {
                    $this->recordFailure($local, $error);
                    throw $error;
                }
            });
        });
    }

    /**
     * @param array<string, mixed> $administrator
     * @return array<string, mixed> */
    public function advance(string $id, int $revision, #[\SensitiveParameter] array $administrator = [], ?callable $authorize = null): array
    {
        return $this->state->locked(function () use ($id, $revision, $administrator, $authorize): array {
            if ($authorize !== null) {
                $authorize();
            }
            $local = $this->state->data();
            if ($local === null || $local['phase'] === 'installed' || $local['phase'] === 'configure'
                || $local['id'] !== $id || $local['revision'] !== $revision
            ) {
                throw new SetupFailure('stale_state');
            }
            try {
                $config = $this->effectiveConfiguration($local);

                return $this->withDatabase($local['target'], $config, function (ConnectionInterface $db, string $server, ?Closure $assertHeld) use ($local, $administrator): array {
                    $assertHeld ??= throw new SetupFailure('recovery_required');
                    if ($server !== $local['server'] || $this->plan() !== $local['plan']) {
                        throw new SetupFailure('recovery_required');
                    }
                    $record = InstallationJournal::read($db);
                    if ($record === null || $record['installation_id'] !== $local['id'] || $record['plan'] !== $local['plan']) {
                        throw new SetupFailure('recovery_required');
                    }
                    $sequence = ['migrations', 'seeds', 'administrator', 'verify', 'complete'];
                    $position = array_search($local['phase'], $sequence, true);
                    $actual = array_search($record['phase'], $sequence, true);
                    if ($actual === false || $position === false || $actual < $position || $actual > $position + 1) {
                        throw new SetupFailure('recovery_required');
                    }
                    if ($actual > $position && $record['phase'] !== 'complete') {
                        return $this->checkpoint($local, $record['phase']);
                    }

                    return match ($record['phase']) {
                        'migrations' => $this->migrate($db, $local, $record['pending_migration'], $assertHeld),
                        'seeds' => $this->seed($db, $local, $assertHeld),
                        'administrator' => $this->createAdmin($db, $local, $administrator),
                        'verify', 'complete' => $this->finalize($db, $local, $record),
                        default => throw new SetupFailure('recovery_required'),
                    };
                });
            } catch (\Throwable $error) {
                $this->recordFailure($local, $error);
                throw $error;
            }
        });
    }

    /**
     * @return array<string, mixed> */
    public function repair(bool $adoptLegacy): array
    {
        return $this->state->locked(function () use ($adoptLegacy): array {
            try {
                $current = $this->state->data();
            } catch (SetupFailure) {
                $current = null;
            }
            $config = config('database.connections.mysql');
            if (!is_array($config) || config('database.default') !== 'mysql') {
                throw new SetupFailure('configuration_invalid');
            }
            $target = DatabaseTarget::from($config);

            return $this->withDatabase($target, $config, function (ConnectionInterface $db, string $server) use ($target, $config, $current, $adoptLegacy): array {
                if (isset($current['target']) && ($current['target'] !== $target || $current['server'] !== $server)) {
                    throw new SetupFailure('recovery_required');
                }
                $objects = array_column($this->probe->objects($db), 'name');
                $record = in_array(InstallationJournal::TABLE, $objects, true) ? InstallationJournal::read($db) : null;
                if ($record === null) {
                    if (!$adoptLegacy || isset($current['id']) || config('database.installation_id') !== null || in_array(InstallationJournal::TABLE, $objects, true)) {
                        throw new SetupFailure('recovery_required');
                    }
                    $this->verify($db, null, legacy: true);
                    $id = bin2hex(random_bytes(16));
                    $plan = $this->plan();
                    InstallationJournal::create($db);
                    $this->insertJournal($db, ['id' => $id, 'plan' => $plan], 'complete');
                } else {
                    if ($record['phase'] !== 'complete' || ($current['id'] ?? $record['installation_id']) !== $record['installation_id']
                        || (config('database.installation_id') !== null && config('database.installation_id') !== $record['installation_id'])
                    ) {
                        throw new SetupFailure('recovery_required');
                    }
                    $id = $record['installation_id'];
                    $plan = $record['plan'];
                    $this->verify($db, null, legacy: true);
                }
                $local = ['version' => 1, 'id' => $id, 'phase' => 'verify', 'revision' => $current['revision'] ?? 0,
                    'plan' => $plan, 'target' => $target, 'server' => $server, 'generation' => null];
                $this->writeConfiguration($local, $config);
                $this->logger->notice('CMS installation state repaired.', ['installation_id' => $id]);

                return $this->checkpoint($local, 'installed');
            });
        });
    }

    /**
     * @param array<string, mixed> $local
     * @return array<string, mixed> */
    private function migrate(ConnectionInterface $db, array $local, ?string $pending, Closure $assertHeld): array
    {
        $table = $this->migrationTable();
        $steps = $this->steps($this->modules->migrationPaths(), 'migrations');
        $files = array_map(static fn (array $file): string => $file['path'], $steps);
        BundledSchemaPlan::verifyHistory($db, $files);
        $this->assertSchemaAuthority($db, $local, $assertHeld);
        $repository = new MigrationRepository($db, $table);
        $ran = array_column($repository->getRan(), 'migration');
        if (count($ran) !== count(array_unique($ran)) || $ran !== array_slice(array_keys($files), 0, count($ran))
            || ($pending !== null && !in_array($pending, $ran, true))
        ) {
            throw new SetupFailure('migration_uncertain');
        }
        if ($pending !== null) {
            $this->assertSchemaAuthority($db, $local, $assertHeld);
            $this->journal($db, ['pending_migration' => null]);
        }
        $next = array_key_first(array_diff_key($files, array_fill_keys($ran, true)));
        if ($next === null) {
            $this->assertSchemaAuthority($db, $local, $assertHeld);
            $this->journal($db, ['phase' => 'seeds']);

            return $this->checkpoint($local, 'seeds');
        }
        $guard = new ExecutableSchemaGuard(
            Action::Migrate,
            $this->app->getBasePath(),
            $steps,
            fn (ConnectionInterface $actual) => $this->assertSchemaAuthority($actual, $local, $assertHeld),
        );
        $file = $files[$next];
        $guard(Action::Migrate, Phase::BeforeLoad, $db, $next, $file);
        $migration = require $file;
        if (!$migration instanceof Migration) {
            throw new SetupFailure('migration_invalid');
        }
        $this->assertSchemaAuthority($db, $local, $assertHeld);
        $this->journal($db, ['pending_migration' => $next]);
        $db->transaction(function (ConnectionInterface $actual) use ($guard, $migration, $repository, $next, $file): void {
            $guard(Action::Migrate, Phase::BeforeExecute, $actual, $next, $file);
            $migration->up();
            $guard(Action::Migrate, Phase::AfterExecute, $actual, $next, $file);
            $guard(Action::Migrate, Phase::BeforeHistoryWrite, $repository->getConnection(), $next, $file);
            $repository->log($next, 1);
        });
        $this->assertSchemaAuthority($db, $local, $assertHeld);
        $this->journal($db, ['pending_migration' => null]);

        return $this->checkpoint($local, 'migrations');
    }

    /**
     * @param array<string, mixed> $local
     * @return array<string, mixed> */
    private function seed(ConnectionInterface $db, array $local, Closure $assertHeld): array
    {
        $this->assertInnoDb($db);
        $steps = $this->steps($this->modules->seedPaths(), 'seeds');
        $paths = new SeedPathResolver();
        foreach ($this->modules->seedPaths() as $path) {
            $paths->addPath($path);
        }
        $guard = new ExecutableSchemaGuard(
            Action::Seed,
            $this->app->getBasePath(),
            $steps,
            fn (ConnectionInterface $actual) => $this->assertSchemaAuthority($actual, $local, $assertHeld),
        );
        (new SeederRunner($db, $paths, $guard))->seed();
        $this->assertSchemaAuthority($db, $local, $assertHeld);
        $this->assertDefaults($db);
        $this->journal($db, ['phase' => 'administrator']);

        return $this->checkpoint($local, 'administrator');
    }

    /** @param array<string,mixed> $local */
    private function assertSchemaAuthority(ConnectionInterface $db, array $local, Closure $assertHeld): void
    {
        $assertHeld($db);
        $record = InstallationJournal::read($db);
        if ($this->state->data() !== $local || $record === null || $record['installation_id'] !== $local['id']
            || $record['plan'] !== $local['plan'] || $record['phase'] !== $local['phase']
        ) {
            throw new SetupFailure('recovery_required');
        }
    }

    /**
     * @param array<string, mixed> $local
     * @param array<string, mixed> $administrator
     * @return array<string, mixed>
     */
    private function createAdmin(ConnectionInterface $db, array $local, #[\SensitiveParameter] array $administrator): array
    {
        $username = $administrator['username'] ?? null;
        $email = $administrator['email'] ?? null;
        $password = $administrator['password'] ?? null;
        if (!is_string($username) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{2,59}\z/', $username) !== 1
            || !is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !is_string($password) || strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")
        ) {
            throw new SetupFailure('administrator_invalid', 422);
        }
        $this->assertInnoDb($db);
        if ($db->table('users')->exists()) {
            throw new SetupFailure('recovery_required');
        }
        $this->admins->create(
            ['username' => $username, 'email' => $email, 'password' => $password],
            $local['id'],
            function (int $id) use ($db, $local): void {
                $updated = $db->table(InstallationJournal::TABLE)->where('slot', 1)
                    ->where('installation_id', $local['id'])->where('phase', 'administrator')->whereNull('administrator_id')
                    ->update(['administrator_id' => $id, 'phase' => 'verify']);
                if ($updated !== 1) {
                    throw new SetupFailure('recovery_required');
                }
            },
        );

        return $this->checkpoint($local, 'verify');
    }

    /**
     * @param array<string, mixed> $local
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function finalize(ConnectionInterface $db, array $local, array $record): array
    {
        $this->verify($db, (int) $record['administrator_id']);
        $generation = $this->app->make(SetupAssetManager::class)->themeGeneration();
        if ($generation !== null) {
            $system = (new ThemeRegistry(base_path()))->root(['id' => ThemeMetadata::SYSTEM]);
            (new ThemeState())->initialize($db, ThemeArtifact::prepare($system, true), $generation);
        }
        if ($record['phase'] !== 'complete') {
            $this->journal($db, ['phase' => 'complete']);
        }

        return $this->checkpoint($local, 'installed');
    }

    private function verify(ConnectionInterface $db, ?int $administrator, bool $legacy = false): void
    {
        $this->assertInnoDb($db);
        $ran = $db->select('SELECT migration FROM migrations ORDER BY batch, id');
        $names = array_column($ran, 'migration');
        $expected = array_keys($this->files($this->modules->migrationPaths(), 'migrations'));
        if ((!$legacy && $names !== $expected) || array_diff($expected, $names) !== []
            || count($names) !== count(array_unique($names))
            || !$this->access->hasPermanentAdministrator($administrator)
        ) {
            throw new SetupFailure('readiness_failed');
        }
        $this->assertDefaults($db);
        $this->assets->entrypoints();
    }

    private function assertDefaults(ConnectionInterface $db): void
    {
        if (!$db->table('roles')->where('code', 'admin')->exists()
            || !$db->table('roles')->where('code', 'user')->exists()
            || !$db->table('site_settings')->where('id', 1)->exists()
            || !$db->table('pages')->where('slug', 'home')->exists()
        ) {
            throw new SetupFailure('readiness_failed');
        }
    }

    private function assertInnoDb(ConnectionInterface $db): void
    {
        $tables = $db->select("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'");
        if ($tables !== []) {
            throw new SetupFailure('database_profile_unsupported');
        }
    }

    private function journalShape(ConnectionInterface $db): bool
    {
        $columns = $db->select("SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'annabel_installation' ORDER BY ORDINAL_POSITION");

        return array_column($columns, 'type', 'name') === [
            'slot' => 'tinyint unsigned', 'installation_id' => 'char(32)', 'plan' => 'char(64)', 'phase' => 'varchar(20)',
            'pending_migration' => 'varchar(255)', 'administrator_id' => 'bigint unsigned',
        ] && $db->select('SELECT slot FROM annabel_installation WHERE slot <> 1') === [];
    }

    private function migrationTable(): string
    {
        if (config('database.migrations.table', 'migrations') !== 'migrations') {
            throw new SetupFailure('configuration_invalid');
        }

        return 'migrations';
    }

    /**
     * @param array<string, mixed> $local */
    private function insertJournal(ConnectionInterface $db, array $local, string $phase): void
    {
        if (!$db->table(InstallationJournal::TABLE)->insert([
            'slot' => 1, 'installation_id' => $local['id'], 'plan' => $local['plan'], 'phase' => $phase,
        ])) {
            throw new SetupFailure('journal_unwritable', 503);
        }
    }

    /**
     * @param array<string, mixed> $values */
    private function journal(ConnectionInterface $db, array $values): void
    {
        if ($db->table(InstallationJournal::TABLE)->where('slot', 1)->update($values) !== 1) {
            throw new SetupFailure('journal_unwritable', 503);
        }
    }

    /**
     * @param array<string, mixed> $local
     * @return array<string, mixed> */
    private function checkpoint(array $local, string $phase): array
    {
        $local['phase'] = $phase;
        ++$local['revision'];
        unset($local['error']);
        $this->state->write($local);
        $this->logger->notice('CMS installation checkpoint.', ['installation_id' => $local['id'], 'phase' => $phase, 'revision' => $local['revision']]);

        return $this->status();
    }

    /**
     * @param array<string, mixed> $local */
    private function recordFailure(array $local, \Throwable $error): void
    {
        $code = $error instanceof SetupFailure ? $error->reason : 'operation_failed';
        $this->logger->notice('CMS installation interrupted.', ['installation_id' => $local['id'], 'phase' => $local['phase'], 'reason' => $code]);
        if ($error instanceof SetupFailure && $error->status === 422) {
            return;
        }
        try {
            $current = $this->state->data();
            if ($current !== null && $current['id'] === $local['id'] && $current['revision'] === $local['revision']) {
                $current['error'] = $code;
                $this->state->write($current);
            }
        } catch (\Throwable) {
            // The database checkpoint and the preceding atomic state still own the attempt.
        }
    }

    /**
     * @param array<string, mixed> $local
     * @param array<string, mixed> $credentials
     */
    private function writeConfiguration(array $local, #[\SensitiveParameter] array $credentials): void
    {
        $this->environment->write([
            'CMS_INSTALLATION_ID' => $local['id'], 'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $local['target']['host'], 'DB_PORT' => (string) $local['target']['port'],
            'DB_DATABASE' => $local['target']['database'], 'DB_USERNAME' => $credentials['username'],
            'DB_PASSWORD' => $credentials['password'],
        ]);
    }

    /**
     * @param array<string, mixed> $local
     * @return array<string, mixed> */
    private function effectiveConfiguration(array $local): array
    {
        $config = config('database.connections.mysql');
        if (!is_array($config) || config('database.default') !== 'mysql' || config('database.installation_id') !== $local['id']
            || DatabaseTarget::from($config) !== $local['target']
        ) {
            throw new SetupFailure('configuration_mismatch');
        }

        return $config;
    }

    private function plan(): string
    {
        $plan = [];
        foreach (['migrations' => $this->modules->migrationPaths(), 'seeds' => $this->modules->seedPaths()] as $kind => $paths) {
            $plan[] = array_map(static fn (string $path): string|false => hash_file('sha256', $path), $this->files($paths, $kind));
        }

        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $paths
     * @param 'migrations'|'seeds' $kind
     * @return array<string,string>
     */
    private function files(array $paths, string $kind): array
    {
        return array_map(static fn (array $file): string => $file['path'], $this->steps($paths, $kind));
    }

    /**
     * @param list<string> $paths
     * @param 'migrations'|'seeds' $kind
     * @return array<string,array{path:string,digest:string}>
     */
    private function steps(array $paths, string $kind): array
    {
        try {
            return BundledSchemaPlan::steps($paths, $kind);
        } catch (\RuntimeException) {
            throw new SetupFailure('installation_plan_invalid');
        }
    }

    /**
     * @template T
     * @param array<string, mixed> $target
     * @param array<string, mixed> $credentials
     * @param callable(ConnectionInterface, string, ?Closure): T $operation
     * @return T
     */
    private function withDatabase(array $target, #[\SensitiveParameter] array $credentials, callable $operation, bool $lock = true): mixed
    {
        $target = DatabaseTarget::from($target);
        $options = DatabaseTarget::options($target['host']);
        if (!is_string($credentials['username'] ?? null) || preg_match('/\A[A-Za-z0-9_.@-]{1,32}\z/', $credentials['username']) !== 1
            || !is_string($credentials['password'] ?? null) || strlen($credentials['password']) > 1024
            || str_contains($credentials['password'], "\0")
        ) {
            throw new SetupFailure('database_credentials_invalid', 422);
        }
        $config = $target + ['driver' => 'mysql', 'charset' => 'utf8mb4', 'options' => $options,
            'username' => $credentials['username'], 'password' => $credentials['password']];
        $container = $this->app->getContainer();
        $originalManager = $container->make(DatabaseManager::class);
        $originalConnection = $container->make(ConnectionInterface::class);
        $manager = new DatabaseManager(['default' => 'mysql', 'connections' => ['mysql' => $config]]);
        try {
            $db = $manager->connection('mysql');
            $server = $this->probe->identify($db, $target);
        } catch (SetupFailure $error) {
            throw $error;
        } catch (\Throwable) {
            throw new SetupFailure('database_unavailable', 503);
        }
        $assertHeld = $release = null;
        if ($lock) {
            try {
                [$assertHeld, $release] = SchemaLock::guard($db);
            } catch (\RuntimeException $error) {
                throw $error->getMessage() === 'module_schema_busy' ? new SetupFailure('busy') : new SetupFailure('database_unavailable', 503);
            }
        }
        $container->instance(DatabaseManager::class, $manager);
        $container->instance(ConnectionInterface::class, $db);
        try {
            $assertHeld?->__invoke($db);

            return $operation($db, $server, $assertHeld);
        } finally {
            $container->instance(DatabaseManager::class, $originalManager);
            $container->instance(ConnectionInterface::class, $originalConnection);
            $release?->__invoke();
        }
    }
}
