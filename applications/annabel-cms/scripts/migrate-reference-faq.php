<?php

declare(strict_types=1);

use Codemonster\Cms\Modules\Core\AdmissionCatalog;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ReferenceFaqMigration;
use Codemonster\Env\Env;

if (PHP_SAPI !== 'cli' || count($argv) !== 8 || !in_array($argv[1], ['dry-run', 'apply', 'restore'], true)) {
    fwrite(STDERR, "Usage: migrate-reference-faq.php MODE SOURCE_GENERATION SOURCE_SHA TARGET_RELEASE TARGET_GENERATION TARGET_SHA LEDGER\n");
    exit(2);
}

try {
    $release = dirname(__DIR__);
    [, $mode, $sourceGeneration, $sourceSha, $targetRelease, $targetGeneration, $targetSha, $ledger] = $argv;
    ini_set('display_errors', '0');
    ini_set('zend.exception_ignore_args', '1');
    require $release . '/vendor/autoload.php';
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : -1;
    if ($uid !== 0 && $uid !== fileowner($release)) {
        throw new RuntimeException('faq_migration_operator_required');
    }
    if (!is_dir($targetRelease) || realpath($targetRelease) !== $targetRelease
        || !AssetRules::validDigest($sourceSha) || !AssetRules::validDigest($targetSha)) {
        throw new RuntimeException('faq_migration_release_required');
    }
    if (is_file($release . '/.env')) {
        Env::load($release . '/.env');
    }
    $cmsOperationLock = new ModuleOperationLock($release, exclusive: true);
    if ($mode !== 'dry-run' && env('CMS_EXTENSION_LIFECYCLE_DIR') !== null) {
        throw new RuntimeException('faq_migration_lifecycle_operation_required');
    }
    require $release . '/bootstrap/app.php';
    if (config('cms.module_schema_maintenance') !== true) {
        throw new RuntimeException('faq_migration_maintenance_required');
    }

    $inspect = static function (string $root, string $generation, string $sha): ComponentRegistry {
        $admission = new AdmissionCatalog($root);
        $issues = [];

        return ComponentRegistry::load($root, $generation, $sha, [])->withAdmittedOwners($admission->verify($admission->entries(), $issues));
    };
    $database = db()->selectOne('SELECT DATABASE() AS database_name, @@server_uuid AS server_uuid');
    if ($database === null || empty($database['server_uuid']) || empty($database['database_name'])) {
        throw new RuntimeException('faq_migration_database_identity_required');
    }
    $plan = hash('sha256', ComponentDocument::encode([$database, $release, $sourceSha, $targetRelease, $targetSha]));
    $migration = new ReferenceFaqMigration(
        $inspect($release, $sourceGeneration, $sourceSha),
        $inspect($targetRelease, $targetGeneration, $targetSha),
        $ledger,
        $plan,
    );
    echo ComponentDocument::encode(['mode' => $mode, 'rows' => $migration->run($mode)]
        + ($mode === 'dry-run' ? $migration->inventory() : [])), PHP_EOL;
} catch (Throwable $error) {
    $message = $error->getMessage();
    fwrite(STDERR, preg_match('/\A(?:faq_migration|component)_[a-z_]+\z/D', $message) ? $message . "\n" : "faq_migration_failed\n");
    exit(1);
}
