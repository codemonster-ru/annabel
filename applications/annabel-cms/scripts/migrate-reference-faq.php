<?php

declare(strict_types=1);

use Codemonster\Cms\Modules\Core\AdmissionCatalog;
use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Components\ComponentDocument;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Components\ComponentRows;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Env\Env;

final class ReferenceFaqMigration
{
    private const TYPE = 'example/faq';

    public function __construct(
        private readonly ComponentRegistry $source,
        private readonly ComponentRegistry $target,
        private readonly string $ledger,
        private readonly string $plan,
    ) {
        $before = $source->get(self::TYPE);
        $after = $target->get(self::TYPE);
        if ($before->instanceSchemaVersion !== 1 || $after->instanceSchemaVersion !== 2
            || ($before->owner->id ?? null) !== 'example/content-reference'
            || ($after->owner->id ?? null) !== 'example/content-reference'
        ) {
            throw new RuntimeException('faq_migration_schema_pair_required');
        }
    }

    public function run(string $mode): int
    {
        if ($mode !== 'dry-run') {
            $this->plan($mode);
        }
        if ($mode === 'restore') {
            $restored = 0;
            foreach ($this->entries() as $entry) {
                $row = db()->table('pages')->where('id', $entry->id)->first();
                if (!$row) {
                    throw new RuntimeException('faq_migration_missing_page');
                }
                if ($this->matches($row, $entry, target: false, offset: 0)
                    || $this->matches($row, $entry, target: false, offset: 2)) {
                    continue;
                }
                if (!$this->matches($row, $entry, target: true, offset: 1)) {
                    throw new RuntimeException('faq_migration_restore_conflict');
                }
                $this->update($entry, target: false);
                $restored++;
            }

            return $restored;
        }

        $affected = 0;
        foreach (ComponentRows::structured() as $row) {
            $id = (string) $row['id'];
            if (!ctype_digit($id)) {
                throw new RuntimeException('faq_migration_invalid_page');
            }
            $path = $this->ledger . '/' . $id . '.json';
            if ($mode === 'apply' && (file_exists($path) || is_link($path))) {
                $entry = $this->readEntry($id);
                if ($this->matches($row, $entry, target: true, offset: 1)) {
                    $affected++;
                    continue;
                }
                if (!$this->matches($row, $entry, target: false, offset: 0)) {
                    throw new RuntimeException('faq_migration_resume_conflict');
                }
            } else {
                $entry = $this->transform($row);
                if ($entry === null) {
                    continue;
                }
                if ($mode === 'apply') {
                    $this->write($path, $entry);
                    $entry = $this->readEntry($id);
                }
            }
            if ($mode === 'apply') {
                $this->update($entry, target: true);
            }
            $affected++;
        }
        if ($mode === 'apply') {
            foreach ($this->entries() as $entry) {
                $row = db()->table('pages')->where('id', $entry->id)->first();
                if (!$row || !$this->matches($row, $entry, target: true, offset: 1)) {
                    throw new RuntimeException('faq_migration_inventory_changed');
                }
            }
        }

        return $affected;
    }

    /** @param array{id:int|string,revision:int|string,content:string,content_document:string} $row */
    private function transform(array $row): ?stdClass
    {
        $original = ComponentDocument::persisted($row['content_document'], $row['content'], $this->source);
        $changed = false;
        foreach ($original->blocks as $block) {
            if ($block->type !== self::TYPE) {
                continue;
            }
            foreach ($block->data->items as $item) {
                $item->prompt = $item->question;
                unset($item->question);
            }
            $block->schemaVersion = 2;
            $changed = true;
        }
        if (!$changed) {
            return null;
        }
        $target = ComponentDocument::validate(ComponentDocument::encode($original), $this->target);
        $projection = ComponentDocument::projection($target, $this->target);
        if ($projection !== $row['content'] || (int) $row['revision'] >= 4294967294) {
            throw new RuntimeException('faq_migration_projection_or_revision');
        }

        return (object) [
            'id' => (string) $row['id'], 'revision' => (int) $row['revision'],
            'before' => $row['content_document'], 'after' => ComponentDocument::encode($target), 'projection' => $projection,
        ];
    }

    /** @return iterable<stdClass> */
    private function entries(): iterable
    {
        foreach (new FilesystemIterator($this->ledger) as $file) {
            if (preg_match('/\A([1-9][0-9]*)\.json\z/D', $file->getFilename(), $match)) {
                yield $this->readEntry($match[1]);
            }
        }
    }

    private function readEntry(string $id): stdClass
    {
        $data = StrictJson::read(ArtifactIntegrity::path($this->ledger, $id . '.json'), 2097152, 8);
        if (($data->entry->id ?? null) !== $id
            || !is_string($data->digest ?? null) || !hash_equals($data->digest, hash('sha256', ComponentDocument::encode($data->entry)))
            || !is_int($data->entry->revision ?? null)
        ) {
            throw new RuntimeException('faq_migration_preimage_integrity');
        }
        $entry = $data->entry;
        ComponentDocument::persisted($entry->before, $entry->projection, $this->source);
        ComponentDocument::persisted($entry->after, $entry->projection, $this->target);

        return $entry;
    }

    private function plan(string $mode): void
    {
        if (realpath($this->ledger) !== $this->ledger || !is_dir($this->ledger)
            || (fileperms($this->ledger) & 0077) !== 0 || !is_writable($this->ledger)) {
            throw new RuntimeException('faq_migration_private_ledger_required');
        }
        $path = $this->ledger . '/plan.json';
        if (!file_exists($path) && !is_link($path) && $mode === 'apply') {
            $this->write($path, (object) ['plan' => $this->plan]);
        }
        $record = StrictJson::read(ArtifactIntegrity::path($this->ledger, 'plan.json'), 2048, 8);
        if (($record->entry->plan ?? null) !== $this->plan
            || !is_string($record->digest ?? null) || !hash_equals($record->digest, hash('sha256', ComponentDocument::encode($record->entry)))) {
            throw new RuntimeException('faq_migration_plan_mismatch');
        }
    }

    private function write(string $path, stdClass $entry): void
    {
        $json = ComponentDocument::encode(['entry' => $entry, 'digest' => hash('sha256', ComponentDocument::encode($entry))]);
        $temporary = $this->ledger . '/.pending-' . bin2hex(random_bytes(16));
        $file = fopen($temporary, 'xb');
        if ($file === false) {
            throw new RuntimeException('faq_migration_ledger_create');
        }
        try {
            if (fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file) || !chmod($temporary, 0600)) {
                throw new RuntimeException('faq_migration_ledger_write');
            }
            fclose($file);
            if (file_exists($path) || is_link($path) || !rename($temporary, $path)) {
                throw new RuntimeException('faq_migration_ledger_publish');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function matches(array $row, stdClass $entry, bool $target, int $offset): bool
    {
        return (int) $row['revision'] === $entry->revision + $offset
            && $row['content_document'] === ($target ? $entry->after : $entry->before)
            && $row['content'] === $entry->projection;
    }

    private function update(stdClass $entry, bool $target): void
    {
        $offset = $target ? 1 : 2;
        if (db()->table('pages')->where('id', $entry->id)->where('revision', $entry->revision + $offset - 1)
            ->update(['content_document' => $target ? $entry->after : $entry->before, 'content' => $entry->projection,
                'revision' => $entry->revision + $offset, 'updated_at' => gmdate('Y-m-d H:i:s')]) !== 1) {
            throw new RuntimeException('faq_migration_cas_conflict');
        }
    }
}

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
    $cmsOperationLock = new ModuleOperationLock($release, exclusive: true);
    if (is_file($release . '/.env')) {
        Env::load($release . '/.env');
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
    echo ComponentDocument::encode(['mode' => $mode, 'rows' => $migration->run($mode)]), PHP_EOL;
} catch (Throwable $error) {
    $message = $error->getMessage();
    fwrite(STDERR, preg_match('/\A(?:faq_migration|component)_[a-z_]+\z/D', $message) ? $message . "\n" : "faq_migration_failed\n");
    exit(1);
}
