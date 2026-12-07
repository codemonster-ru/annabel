<?php

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Assets\AssetCatalogue;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Cms\Tests\Support\IndependentParticipation;
use PDO;
use PHPUnit\Framework\TestCase;

final class ModuleAdmissionMySqlTest extends TestCase
{
    private string $sandbox;
    private string $root;
    private string $database;
    private PDO $server;
    /** @var array<string, string> */
    private array $environment;

    protected function setUp(): void
    {
        $candidate = getenv('ANNABEL_S3_CANDIDATE');
        if (!is_string($candidate) || !is_file($candidate . '/vendor/autoload.php')) {
            self::markTestSkipped('Set ANNABEL_S3_CANDIDATE to a built production CMS candidate.');
        }

        $this->sandbox = realpath(sys_get_temp_dir()) . '/annabel-s3-test-' . bin2hex(random_bytes(6));
        $this->root = $this->sandbox . '/release';
        self::assertTrue(mkdir($this->root, 0700, true));
        $this->copyTree($candidate, $this->root, ['tests', 'node_modules', 'extensions', 'storage', '.env']);
        $host = getenv('ANNABEL_S1_MYSQL_HOST') ?: '127.0.0.1';
        $port = getenv('ANNABEL_S1_MYSQL_PORT') ?: '3306';
        $user = getenv('ANNABEL_S1_MYSQL_USER') ?: 'root';
        $password = getenv('ANNABEL_S1_MYSQL_PASSWORD') ?: '';
        $this->server = new PDO("mysql:host={$host};port={$port}", $user, $password);
        $this->database = 'annabel_s3_' . bin2hex(random_bytes(6));
        $this->server->exec('CREATE DATABASE ' . $this->database);
        $this->server->exec('USE ' . $this->database);
        $this->environment = [
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $this->database,
            'DB_USERNAME' => $user, 'DB_PASSWORD' => $password, 'SESSION_DRIVER' => 'file',
            'SESSION_PATH' => $this->root . '/storage/sessions',
            'SESSION_ENCRYPTION_KEY' => base64_encode(random_bytes(32)), 'APP_DEBUG' => 'false',
        ];
        mkdir($this->root . '/storage/sessions', 0700, true);
        mkdir($this->root . '/extensions/candidates', 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->server, $this->database)) {
            $this->server->exec('DROP DATABASE ' . $this->database);
        }
        if (!isset($this->sandbox) || !is_dir($this->sandbox)) {
            return;
        }
        chmod($this->sandbox, 0700);
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->sandbox, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        $paths = [];
        foreach ($walk as $entry) {
            $paths[] = $entry->getPathname();
            if (!$entry->isLink() && $entry->isDir()) {
                chmod($entry->getPathname(), 0700);
            }
        }
        foreach (array_reverse($paths) as $path) {
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->sandbox);
    }

    public function testReferenceModuleAndClosedRuntimeUsingSeparateProcesses(): void
    {
        $this->stage('demo');
        mkdir($this->root . '/extensions/candidates/legacy');
        file_put_contents($this->root . '/extensions/candidates/legacy/module.php', '<?php return [];');
        mkdir($this->root . '/app/Modules/Legacy');
        file_put_contents($this->root . '/app/Modules/Legacy/Unadmitted.php', '<?php namespace Codemonster\Cms\Modules\Legacy; final class Unadmitted {}');

        mkdir($this->root . '/bootstrap/providers');
        file_put_contents($this->root . '/bootstrap/providers/UnusedProvider.php', '<?php return null;');
        $setup = $this->worker('setup');
        self::assertSame([], $setup['files']);
        self::assertSame([], $setup['discovery_files']);
        foreach (['packages.php', 'config.php', 'routes.php'] as $cache) {
            $path = $this->root . '/bootstrap/cache/' . $cache;
            file_put_contents($path, '<?php return [];');
            $this->worker('setup', expected: 'unsafe_cms_bootstrap_cache');
            unlink($path);
        }
        $this->installFixture();
        self::assertSame([], $this->worker('runtime')['files']);
        foreach (['enable' => 'activation', 'disable' => 'deactivation', 'update' => 'update'] as $command => $reason) {
            $this->worker($command, 'Core', expected: 'module_' . $reason . '_unavailable');
        }
        $this->stage('missing-dependency', static function (array $data): array {
            $data['id'] = 'example/incomplete';
            $data['namespace'] = 'AnnabelExtension\\Example\\Incomplete';
            $data['requires'] = ['example/absent' => '*'];
            unset($data['provider'], $data['permissions'], $data['server_routes'], $data['admin']);

            return $data;
        });
        $this->admit('missing-dependency');
        $this->worker('install', 'example/incomplete', expected: 'module_install_unavailable');

        $inventory = $this->worker('inventory');
        self::assertSame('invalid_candidate_metadata', $inventory['issues']['candidate:legacy']);
        self::assertSame([], $inventory['files']);
        $this->cli(['-r', <<<'PHP'
            require 'vendor/autoload.php';
            $class = \Codemonster\Cms\Modules\Legacy\Unadmitted::class;
            if (class_exists($class)) {
                exit(1);
            }
            require 'app/Modules/Legacy/Unadmitted.php';
            exit(class_exists($class, false) ? 0 : 1);
            PHP,
        ]);

        $digest = $this->admit('demo');
        $management = $this->worker('inventory');
        self::assertSame(0, $management['boot_verification_ns']);
        self::assertGreaterThan(0, $management['verification_ms']);
        self::assertSame([], $management['files']);
        self::assertSame([], $this->worker('runtime')['files']);
        self::assertContains('2026_11_29_201001_create_s3_demo_table.php', $this->worker('install', 'example/demo')['files']);
        self::assertSame('reference', $this->server->query('SELECT value FROM s3_demo')->fetchColumn());
        self::assertFalse($this->worker('runtime')['permission']);

        $this->worker('enable', 'example/demo');
        $this->benchmarkAndCheckDependents();
        $active = $this->worker('runtime');
        self::assertTrue($active['permission']);
        self::assertContains('Provider.php', $active['files']);
        self::assertStringContainsString('S3 reference', $active['rendered']);

        $probe = <<<'PHP'
            register_shutdown_function(static function (): void {
                $files = array_filter(get_included_files(), static fn (string $file): bool => str_contains($file, '/extensions/'));
                echo 'optional_files=', count($files), PHP_EOL;
            });
            $argv = ['bin/recover-administrator', $argv[1]];
            $argc = count($argv);
            require 'bin/recover-administrator';
            PHP;
        $admin = (string) $this->server->query("SELECT id FROM users WHERE username = 's3admin'")->fetchColumn();
        $recovery = $this->cli(['-r', $probe, $admin], bin2hex(random_bytes(24)) . "\n");
        self::assertStringContainsString("optional_files=0\n", $recovery);

        $this->server->exec("UPDATE module_installations SET installed_version = '9.9.9' WHERE name = 'example/demo'");
        self::assertSame([], $this->worker('runtime')['files']);
        $this->server->exec("UPDATE module_installations SET installed_version = '1.0.0' WHERE name = 'example/demo'");

        $provider = $this->root . '/extensions/admitted/' . $digest . '/src/Provider.php';
        chmod($provider, 0644);
        $original = file_get_contents($provider);
        file_put_contents($provider, "\n", FILE_APPEND);
        $tampered = $this->worker('runtime');
        self::assertSame([], $tampered['files']);
        self::assertSame('artifact_digest_mismatch', $tampered['issues']['example/demo']);
        file_put_contents($provider, $original);
        chmod($provider, 0444);

        $this->stage('demo-v2', static function (array $manifest, string $path): array {
            $manifest['version'] = '1.1.0';
            $source = $path . '/database/migrations/2026_11_29_201002_extend_s3_demo_table.php';
            file_put_contents($source, <<<'MIGRATION'
                <?php
                use Codemonster\Database\Migrations\Migration;
                use Codemonster\Database\Schema\Blueprint;

                return new class () extends Migration {
                    public function up(): void
                    {
                        schema()->table('s3_demo', static fn (Blueprint $table) => $table->string('note')->nullable());
                    }

                    public function down(): void {}
                };
                MIGRATION);

            return $manifest;
        });
        $this->admit('demo-v2');
        $this->worker('update', 'example/demo');
        self::assertFalse($this->worker('runtime')['permission']);
        self::assertSame('1.1.0', $this->server->query("SELECT installed_version FROM module_installations WHERE name = 'example/demo'")->fetchColumn());
        self::assertSame('note', $this->server->query("SHOW COLUMNS FROM s3_demo LIKE 'note'")->fetchColumn());

        $this->worker('enable', 'example/demo');
        $this->worker('disable', 'example/demo');
        self::assertSame([], $this->worker('runtime')['files']);
        $this->worker('uninstall', 'example/demo');
        self::assertSame('reference', $this->server->query('SELECT value FROM s3_demo')->fetchColumn());

        $this->server->exec('RENAME TABLE module_installations TO registry_saved');
        $this->worker('runtime', expected: 'module_registry_missing');
        $this->server->exec('RENAME TABLE registry_saved TO module_installations');
    }

    public function testAdmissionExtendsAValidOwnershipIndexAndLeavesAMissingOneUnpublished(): void
    {
        $this->installFixture();
        $this->stage('demo');
        $first = $this->admit('demo');
        $index = $this->root . '/extensions/admission-ownership.json';
        self::assertFileExists($index);
        self::assertTrue(unlink($index));

        $this->stage('next', static fn (array $module): array => array_replace($module, ['version' => '1.1.0']));
        $second = $this->admit('next');
        self::assertFileDoesNotExist($index);
        $catalogue = json_decode(file_get_contents($this->root . '/extensions/admissions.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$first, $second], array_column($catalogue['artifacts'], 'digest'));

        $this->cli(['bin/modules', 'prepare-ownership']);
        $prepared = json_decode(file_get_contents($index), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$first, $second], array_keys($prepared['namespaces']));

        $this->stage('further', static fn (array $module): array => array_replace($module, ['version' => '1.2.0']));
        $third = $this->admit('further');
        $extended = json_decode(file_get_contents($index), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$first, $second, $third], array_keys($extended['namespaces']));
    }

    public function testAssetModulePreviewRejectsAnUnpinnedComponentRegistry(): void
    {
        $this->installFixture();
        $target = $this->root . '/extensions/candidates/noticeboard';
        mkdir($target);
        $this->copyTree(dirname(__DIR__) . '/fixtures/modules-v2/noticeboard', $target);
        $digest = $this->admit('noticeboard');

        $store = $this->sandbox . '/assets';
        $generation = str_repeat('a', 64);
        $published = $store . '/generations/' . $generation;
        mkdir($published, 0700, true);
        file_put_contents($published . '/ready', '');
        file_put_contents($published . '/public.json', AssetRules::encode(AssetCatalogue::slice($generation, AssetScope::Public, [])));

        $activeRegistry = ['version' => 1, 'generation' => $generation, 'definitions' => (object) []];
        $this->environment['CMS_ASSET_STORE'] = $store;
        $this->environment['CMS_ASSET_GENERATION'] = $generation;
        $this->environment['CMS_COMPONENT_REGISTRY_SHA256'] = hash('sha256', AssetRules::encode($activeRegistry));
        $activeRegistry['generation'] = str_repeat('b', 64);
        file_put_contents($this->root . '/component-registry.json', AssetRules::encode($activeRegistry));

        $response = $this->worker('preview-noticeboard', $digest);
        self::assertSame(503, $response['status']);
        self::assertSame('component_registry_unavailable', $response['code']);
        self::assertSame('private, no-store', $response['cache_control']);
        self::assertSame(['message' => 'The component registry is unavailable.', 'status' => 503], $response['body']);
        self::assertFalse($this->server->query("SELECT name FROM module_installations WHERE name = 'northstar/noticeboard'")->fetchColumn());
    }

    public function testSchemaTwoTableOwnershipDependenciesAndReinstall(): void
    {
        $this->installFixture();
        foreach (['minimal', 'noticeboard', 'noticeboard-reader'] as $handle) {
            $target = $this->root . '/extensions/candidates/' . $handle;
            mkdir($target);
            $this->copyTree(dirname(__DIR__) . '/fixtures/modules-v2/' . $handle, $target);
            $this->admit($handle);
        }
        self::assertSame([], $this->worker('setup')['files']);
        $this->worker('install', 'example/minimal');
        $this->worker('enable', 'example/minimal');
        self::assertSame([], $this->worker('runtime')['files']);
        $this->worker('install', 'example/notice-reader', expected: 'module_install_unavailable');

        $this->server->exec('CREATE TABLE m_northstar_noticeboard_options (unowned INT) ENGINE=InnoDB');
        $this->worker('install', 'northstar/noticeboard', expected: 'module_table_ownership_conflict');
        self::assertSame(0, (int) $this->server->query('SELECT COUNT(*) FROM module_table_owners')->fetchColumn());
        self::assertSame(0, (int) $this->server->query("SELECT COUNT(*) FROM module_installations WHERE name = 'northstar/noticeboard'")->fetchColumn());
        $this->server->exec('DROP TABLE m_northstar_noticeboard_options');

        $this->worker('install', 'northstar/noticeboard');
        $this->worker('install', 'example/notice-reader');
        $this->worker('enable', 'example/notice-reader', expected: 'module_activation_unavailable');
        $this->worker('enable', 'northstar/noticeboard');
        $this->worker('enable', 'example/notice-reader');
        $this->server->exec("UPDATE m_northstar_noticeboard_options SET enabled = 1, revision = 2, message = 'Preserve this committed notice' WHERE id = 1");
        $runtime = $this->worker('notice-service');
        self::assertSame('Preserve this committed notice', $runtime['notice']);
        self::assertContains('example/notice-reader', $runtime['loaded']);
        $this->worker('disable', 'northstar/noticeboard', expected: 'module_deactivation_unavailable');

        $update = $this->root . '/extensions/candidates/noticeboard-update';
        mkdir($update);
        $fixtures = dirname(__DIR__) . '/fixtures/modules-v2';
        $this->copyTree($fixtures . '/noticeboard', $update);
        copy($fixtures . '/noticeboard-update/locales/ru.json', $update . '/locales/ru.json');
        $manifest = json_decode(file_get_contents($update . '/module.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['version'] = '1.0.1';
        file_put_contents($update . '/module.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $digest = $this->admit('noticeboard-update');
        $this->worker('update', 'northstar/noticeboard', expected: 'module_update_unavailable');
        $this->worker('disable', 'example/notice-reader');
        $this->worker('update', 'northstar/noticeboard');
        $record = $this->server->query("SELECT installed_version, artifact_digest, is_enabled FROM module_installations WHERE name = 'northstar/noticeboard'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('1.0.1', $record['installed_version']);
        self::assertSame($digest, $record['artifact_digest']);
        self::assertSame(0, (int) $record['is_enabled']);
        $this->worker('uninstall', 'northstar/noticeboard', expected: 'module_uninstall_unavailable');
        $this->worker('uninstall', 'example/notice-reader');
        $this->worker('uninstall', 'northstar/noticeboard');
        self::assertSame('northstar/noticeboard', $this->server->query("SELECT module FROM module_table_owners WHERE name = 'm_northstar_noticeboard_options'")->fetchColumn());
        $this->worker('install', 'northstar/noticeboard');
        $this->worker('enable', 'northstar/noticeboard');
        self::assertSame(2, (int) $this->server->query('SELECT revision FROM m_northstar_noticeboard_options WHERE id = 1')->fetchColumn());
        self::assertSame('Preserve this committed notice', $this->worker('notice-service')['notice']);
    }

    public function testPartialDdlAndConcurrentControlFailClosed(): void
    {
        $this->installFixture();
        $this->stage('collision', static function (array $data, string $path): array {
            $data['id'] = 'example/collision';
            $data['namespace'] = 'AnnabelExtension\\Example\\Collision';
            unset($data['provider'], $data['permissions'], $data['server_routes'], $data['admin']);
            copy(
                $path . '/database/migrations/2026_11_29_201001_create_s3_demo_table.php',
                $path . '/database/migrations/2026_11_29_000002_add_module_admission_state.php',
            );

            return $data;
        });
        $this->admit('collision');
        $this->worker('install', 'example/collision', expected: 'module_migration_identity_conflict');
        $row = $this->server->query("SELECT 1 FROM module_installations WHERE name = 'example/collision'")->fetchColumn();
        self::assertFalse($row);
        $this->stage('partial', static function (array $manifest, string $path): array {
            $file = $path . '/database/migrations/2026_11_29_201001_create_s3_demo_table.php';
            $contents = file_get_contents($file);
            file_put_contents($file, str_replace(
                "        });\n    }",
                "        });\n        throw new RuntimeException('fixture_interrupted_ddl');\n    }",
                $contents,
            ));

            return $manifest;
        });
        $digest = $this->admit('partial');
        $lock = fopen($this->environment['CMS_EXTENSION_LIFECYCLE_DIR'] . '/operation.lock', 'rb');
        self::assertTrue(flock($lock, LOCK_SH));
        $this->worker('install', 'example/demo', expected: 'module_operation_busy');
        fclose($lock);
        $this->worker('install', 'example/demo', expected: 'fixture_interrupted_ddl');

        $this->worker('runtime', expected: 'module_schema_recovery_required');
        $record = $this->server->query("SELECT pending_digest, is_enabled FROM module_installations WHERE name = 'example/demo'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame($digest, $record['pending_digest']);
        self::assertSame(0, (int) $record['is_enabled']);
        self::assertSame('s3_demo', $this->server->query("SHOW TABLES LIKE 's3_demo'")->fetchColumn());
        self::assertSame([], $this->worker('inventory')['files']);
        $this->worker('install', 'example/demo', expected: 'module_schema_recovery_required');
    }

    public function testLockLossAfterDdlPreservesClaimsAndStopsTheRunner(): void
    {
        $this->installFixture();
        $path = $this->root . '/extensions/candidates/lock-loss';
        mkdir($path);
        $this->copyTree(dirname(__DIR__) . '/fixtures/modules-v2/noticeboard', $path);
        $migration = '2026_12_01_010000_northstar_noticeboard_create_options';
        $next = '2026_12_01_010099_northstar_noticeboard_must_not_load';
        $file = $path . '/database/migrations/' . $migration . '.php';
        $release = <<<'PHP'
            $connection = db();
            $name = $connection->selectOne('SELECT DATABASE() AS name')['name'];
            $lock = \Codemonster\Cms\Support\Lifecycle\SchemaLock::name($name);
            $released = $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
            if ((int) $released['released'] !== 1) {
                throw new RuntimeException('fixture_lock_not_released');
            }
            PHP;
        file_put_contents($file, str_replace(
            "        });\n    }",
            "        });\n        " . str_replace("\n", "\n        ", $release) . "\n    }",
            file_get_contents($file),
        ));
        file_put_contents(
            $path . '/database/migrations/' . $next . '.php',
            "<?php throw new RuntimeException('fixture_next_file_loaded');\n",
        );
        $digest = $this->admit('lock-loss');
        $history = $this->server->query('SELECT migration, batch FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->worker('install', 'northstar/noticeboard', expected: 'module_schema_lock_lost');

        $record = $this->server->query("SELECT pending_digest, is_enabled FROM module_installations WHERE name = 'northstar/noticeboard'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame($digest, $record['pending_digest']);
        self::assertSame(0, (int) $record['is_enabled']);
        self::assertSame(0, (int) $this->server->query('SELECT COUNT(*) FROM m_northstar_noticeboard_options')->fetchColumn());
        self::assertSame('northstar/noticeboard', $this->server->query("SELECT module FROM module_table_owners WHERE name = 'm_northstar_noticeboard_options'")->fetchColumn());
        $claims = $this->server->query("SELECT migration FROM module_migration_owners WHERE module = 'northstar/noticeboard' ORDER BY migration")->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([$migration, $next], $claims);
        self::assertSame($history, $this->server->query('SELECT migration, batch FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        $this->worker('runtime', expected: 'module_schema_recovery_required');
        $this->worker('install', 'northstar/noticeboard', expected: 'module_schema_recovery_required');
    }

    public function testLegacyAdoptionAndProviderFailure(): void
    {
        $this->installFixture();
        $this->stage('demo');
        $digest = $this->admit('demo');
        $this->worker('install', 'example/demo');
        $this->server->exec("UPDATE module_installations SET artifact_digest = NULL, is_enabled = 1 WHERE name = 'example/demo'");
        $this->server->exec("DELETE FROM module_migration_owners WHERE module = 'example/demo'");
        $legacy = $this->worker('runtime');
        self::assertSame([], $legacy['files']);
        self::assertSame('legacy_admission_required', $legacy['issues']['example/demo']);
        $this->cli(['bin/modules', 'adopt-legacy', 'example/demo', $digest], schema: true);
        self::assertSame(0, (int) $this->server->query("SELECT is_enabled FROM module_installations WHERE name = 'example/demo'")->fetchColumn());
        self::assertSame('module.adopt_legacy', $this->server->query("SELECT action FROM access_audit WHERE action = 'module.adopt_legacy'")->fetchColumn());
        self::assertSame('reference', $this->server->query('SELECT value FROM s3_demo')->fetchColumn());

        $this->stage('broken', static function (array $data, string $path): array {
            $data['version'] = '1.1.0';
            $file = $path . '/src/Provider.php';
            $source = file_get_contents($file);
            file_put_contents($file, str_replace("'registered');", "'registered');\n        throw new \\RuntimeException('fixture_provider_failure');", $source));

            return $data;
        });
        $this->admit('broken');
        $this->worker('update', 'example/demo');
        $this->worker('enable', 'example/demo');
        $this->worker('runtime', expected: 'module_registration_failed');
        self::assertSame([], $this->worker('inventory')['files']);

        $this->stage('interrupted-update', static function (array $data, string $path): array {
            $data['version'] = '1.2.0';
            file_put_contents($path . '/database/migrations/2026_11_29_201003_interrupted_update.php', <<<'MIGRATION'
                <?php
                use Codemonster\Database\Migrations\Migration;
                use Codemonster\Database\Schema\Blueprint;

                return new class () extends Migration {
                    public function up(): void
                    {
                        schema()->table('s3_demo', static fn (Blueprint $table) => $table->string('interrupted')->nullable());
                        throw new RuntimeException('fixture_update_interrupted');
                    }

                    public function down(): void {}
                };
                MIGRATION);

            return $data;
        });
        $pending = $this->admit('interrupted-update');
        $this->worker('update', 'example/demo', expected: 'fixture_update_interrupted');
        $this->worker('runtime', expected: 'module_schema_recovery_required');
        $record = $this->server->query(
            "SELECT installed_version,pending_digest,previous_enabled,is_enabled FROM module_installations WHERE name = 'example/demo'",
        )->fetch(PDO::FETCH_ASSOC);
        self::assertSame('1.1.0', $record['installed_version']);
        self::assertSame($pending, $record['pending_digest']);
        self::assertSame(1, (int) $record['previous_enabled']);
        self::assertSame(0, (int) $record['is_enabled']);
    }

    private function installFixture(): void
    {
        $this->cli(['bin/setup', 'install', '--accept-license', 's3admin', 's3admin@example.test'], bin2hex(random_bytes(24)) . "\n");
        $environment = IndependentParticipation::prepare($this->sandbox);
        $this->environment = $environment + $this->environment;
        IndependentParticipation::provision($this->root, $environment, function (ModuleOperationLock $fence, string $operation): void {
            $backup = $this->verifyInstalledBackup();
            $installation = hash_file('sha256', $this->root . '/storage/app/setup/installed.json');
            self::assertIsString($installation);
            $fence->bindRecovery($operation, $installation, hash('sha256', $operation . $backup), $backup);
            $fence->reopenWriters($operation);
        });
    }

    private function verifyInstalledBackup(): string
    {
        $schema = $this->database . '_restore';
        $tables = [];
        foreach ($this->server->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            self::assertMatchesRegularExpression('/\A[a-z0-9_]+\z/', $table);
            $tables[$table] = [
                'definition' => $this->server->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1],
                'records' => $this->server->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC),
            ];
        }
        self::assertSame('complete', $tables['annabel_installation']['records'][0]['phase']);
        $file = $this->sandbox . '/installation-backup.json';
        $bytes = json_encode($tables, JSON_THROW_ON_ERROR);
        self::assertSame(strlen($bytes), file_put_contents($file, $bytes));
        self::assertTrue(chmod($file, 0600));

        $this->server->exec("CREATE DATABASE `$schema`");
        try {
            $this->server->exec("USE `$schema`");
            $this->server->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table => $snapshot) {
                $this->server->exec($snapshot['definition']);
                foreach ($snapshot['records'] as $row) {
                    $columns = implode(', ', array_map(static fn (string $column): string => "`$column`", array_keys($row)));
                    $parameters = implode(', ', array_fill(0, count($row), '?'));
                    $this->server->prepare("INSERT INTO `$table` ($columns) VALUES ($parameters)")->execute(array_values($row));
                }
                $restored = $this->server->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
                self::assertEqualsCanonicalizing($snapshot['records'], $restored);
            }
        } finally {
            $this->server->exec('SET FOREIGN_KEY_CHECKS = 1');
            $this->server->exec("USE `{$this->database}`");
            $this->server->exec("DROP DATABASE `$schema`");
        }
        $sha256 = hash_file('sha256', $file);
        self::assertIsString($sha256);

        return $sha256;
    }

    private function benchmarkAndCheckDependents(): void
    {
        $benchmark = getenv('ANNABEL_S3_BENCHMARK');
        $baseSamples = [];
        if (is_string($benchmark)) {
            for ($i = 0; $i < 12; ++$i) {
                $baseSamples[] = $this->worker('runtime')['plan_ms'];
            }
        }
        foreach (['second', 'third'] as $handle) {
            $this->stage($handle, static function (array $data, string $path) use ($handle): array {
                $data['id'] = 'example/' . $handle;
                $data['namespace'] = 'AnnabelExtension\\Example\\' . ucfirst($handle);
                $data['requires'] = ['example/demo' => '1.0.0'];
                unset($data['provider'], $data['migrations'], $data['seeds'], $data['permissions'], $data['server_routes'], $data['admin']);
                file_put_contents($path . '/resource.txt', str_repeat('Reference data. ', 8192));

                return $data;
            });
            $this->admit($handle);
            $this->worker('install', 'example/' . $handle);
            $this->worker('enable', 'example/' . $handle);
        }
        $three = $this->worker('runtime');
        self::assertContains('example/second', $three['loaded']);
        self::assertContains('example/third', $three['loaded']);
        $this->worker('disable', 'example/demo', expected: 'module_deactivation_unavailable');
        $this->worker('disable', 'example/second');
        $this->worker('disable', 'example/third');
        $this->worker('disable', 'example/demo');
        $this->worker('uninstall', 'example/demo', expected: 'module_uninstall_unavailable');
        $this->worker('enable', 'example/demo');
        $this->worker('enable', 'example/second');
        $this->worker('enable', 'example/third');
        if (is_string($benchmark)) {
            $samples = [];
            for ($i = 0; $i < 12; ++$i) {
                $samples[] = $this->worker('runtime')['plan_ms'];
            }
            file_put_contents($benchmark, json_encode(['one' => $baseSamples, 'three' => $samples], JSON_THROW_ON_ERROR) . "\n");
        }
        foreach (['second', 'third'] as $handle) {
            $this->worker('disable', 'example/' . $handle);
            $this->worker('uninstall', 'example/' . $handle);
        }
    }

    private function stage(string $handle, ?\Closure $change = null): void
    {
        $target = $this->root . '/extensions/candidates/' . $handle;
        mkdir($target);
        $this->copyTree(dirname(__DIR__) . '/fixtures/modules/demo', $target);
        if ($change !== null) {
            $data = json_decode(file_get_contents($target . '/module.json'), true, flags: JSON_THROW_ON_ERROR);
            file_put_contents($target . '/module.json', json_encode($change($data, $target), JSON_THROW_ON_ERROR));
        }
    }

    private function admit(string $handle): string
    {
        $digest = ArtifactIntegrity::digest($this->root . '/extensions/candidates/' . $handle);
        $this->cli(['bin/modules', 'admit', $handle, $digest]);

        return $digest;
    }

    /** @return array<string, mixed> */
    private function worker(string $command, string $name = '', ?string $expected = null): array
    {
        $schema = in_array($command, ['install', 'update'], true);
        $result = $this->cli([dirname(__DIR__) . '/fixtures/modules/runtime-worker.php', $this->root, $command, $name], schema: $schema, expected: $expected);

        return $expected === null ? json_decode($result, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /** @param list<string> $arguments */
    private function cli(array $arguments, string $input = '', bool $schema = false, ?string $expected = null): string
    {
        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->root,
            ['CMS_MODULE_SCHEMA_MAINTENANCE' => $schema ? 'true' : 'false'] + $this->environment + getenv(),
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame($expected === null ? 0 : 1, proc_close($process), $stdout . $stderr);
        if ($expected !== null) {
            self::assertStringContainsString($expected, $stderr);
        }

        return $stdout;
    }

    /** @param list<string> $skip */
    private function copyTree(string $from, string $to, array $skip = []): void
    {
        foreach (new \FilesystemIterator($from, \FilesystemIterator::SKIP_DOTS) as $entry) {
            if (in_array($entry->getFilename(), $skip, true)) {
                continue;
            }
            $path = $to . '/' . $entry->getFilename();
            if ($entry->isDir() && !$entry->isLink()) {
                mkdir($path);
                $this->copyTree($entry->getPathname(), $path);
            } else {
                copy($entry->getPathname(), $path);
            }
        }
    }
}
