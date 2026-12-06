<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use stdClass;

final class DistributionSchema
{
    private const VERSION_PART_MAX = 999_999_999;

    // Exact schema-1 reference exception from ANN-008 §2.
    private const FAQ = [
        '1.0.0' => [
            1,
            'dfa8b0bc265a2b5509e31cbf9822a18756e3506e4f84ba6beebe87e6ffce813c',
            '59b4b9c02872ee8421ce11cec4b6c072ca8ed50df4f9b3295cfc773cab8624d7',
        ],
        '1.1.0' => [
            2,
            '94406c260e8442255284afb2b2f5254cbd379ddb9ce35cbf47d25150fc610e49',
            '7b67482904e4b4ce6a1d3d41db1dbf5f0c80878885b571f01f5b755bc6a9f00e',
        ],
    ];

    public static function check(stdClass $signed, DocumentType $type): void
    {
        $fields = ['type', 'format', 'repositoryId', 'publisherId', 'epoch', 'sequence', 'issuedAt', 'expiresAt'];
        Wire::object($signed, $type === DocumentType::Catalogue ? [...$fields, 'releases'] : [...$fields, 'rootVersion', 'catalogue']);
        Wire::segment($signed->repositoryId);
        Wire::segment($signed->publisherId);
        Wire::integer($signed->epoch);
        Wire::integer($signed->sequence);

        if ($type === DocumentType::Freshness) {
            Wire::integer($signed->rootVersion);
            $ref = Wire::object($signed->catalogue, ['bytes', 'sha256', 'sequence']);
            Wire::reference($ref, DocumentType::Catalogue->bytes());
            Wire::integer($ref->sequence);

            return;
        }

        self::releases($signed);
    }

    public static function wrapper(stdClass $value): void
    {
        Wire::object($value, ['format', 'productId', 'extension', 'treeSha256', 'owner']);
        Wire::includes($value->format, [1]);
        Wire::product($value->productId);
        $extension = self::extension($value->extension);
        self::owner($value->owner, $extension, Wire::digest($value->treeSha256));
    }

    private static function releases(stdClass $catalogue): void
    {
        $issued = Wire::utc($catalogue->issuedAt);
        $lastProduct = '';
        $lastVersion = '0.0.0';
        foreach (Wire::list($catalogue->releases, 0, ReferenceProfile::CATALOGUE_RECORDS) as $release) {
            $release = Wire::object($release, ['target', 'status', 'withdrawnAt']);
            Wire::includes($release->status, ['published', 'withdrawn']);
            $target = self::target($release->target, $catalogue);
            $published = Wire::utc($target->publishedAt);
            if ($published > $issued) {
                throw new ProtocolError('invalid_release_time');
            }
            if ($release->status === 'withdrawn') {
                $withdrawn = Wire::utc($release->withdrawnAt);
                if ($withdrawn < $published || $withdrawn > $issued) {
                    throw new ProtocolError('invalid_release_time');
                }
            } elseif ($release->withdrawnAt !== null) {
                throw new ProtocolError('invalid_release_state');
            }

            $order = strcmp($target->productId, $lastProduct);
            if ($order < 0 || ($order === 0 && version_compare($target->extension->version, $lastVersion) <= 0)) {
                throw new ProtocolError('invalid_document_order');
            }

            $lastProduct = $target->productId;
            $lastVersion = $target->extension->version;
        }
    }

    private static function target(mixed $value, stdClass $catalogue): stdClass
    {
        $target = Wire::object($value, [
            'repositoryId', 'publisherId', 'productId', 'extension', 'owner',
            'package', 'compatibility', 'requires', 'publishedAt', 'access',
        ]);
        if ($target->publisherId !== $catalogue->publisherId || $target->repositoryId !== $catalogue->repositoryId
            || !str_starts_with(Wire::product($target->productId), $catalogue->publisherId . '/')
        ) {
            throw new ProtocolError('document_scope_mismatch');
        }

        $extension = self::extension($target->extension);
        $package = Wire::object($target->package, ['format', 'archiveSha256', 'archiveBytes', 'treeSha256']);
        Wire::includes($package->format, ['annabel-extension-ustar/1']);
        Wire::digest($package->archiveSha256);
        $bytes = Wire::integer($package->archiveBytes, 512, $extension->kind === 'theme' ? 68_224_000 : 17_368_576);
        if ($bytes % 512 !== 0) {
            throw new ProtocolError('invalid_archive_length');
        }

        self::owner($target->owner, $extension, Wire::digest($package->treeSha256));
        self::compatibility($target);
        self::requires($target);
        Wire::includes($target->access, ['free', 'entitlement']);

        return $target;
    }

    private static function extension(mixed $value): stdClass
    {
        $extension = Wire::object($value, ['kind', 'id', 'version', 'authorApi', 'manifestSchema', 'dataSchema']);
        Wire::includes($extension->kind, ['module', 'theme', 'component']);
        Wire::pattern($extension->version, Wire::VERSION);
        Wire::includes($extension->authorApi, [1]);
        Wire::includes($extension->manifestSchema, [$extension->kind === 'module' ? 2 : 1]);

        if ($extension->kind === 'module') {
            self::externalModule($extension->id);
        } else {
            if (str_starts_with(Wire::product($extension->id), 'annabel/')) {
                throw new ProtocolError('invalid_extension_id');
            }
        }

        if ($extension->kind === 'component') {
            Wire::integer($extension->dataSchema, 1, 2_147_483_647);
        } else {
            Wire::includes($extension->dataSchema, [null]);
        }

        return $extension;
    }

    private static function owner(mixed $value, stdClass $extension, string $tree): void
    {
        if ($extension->kind !== 'component') {
            Wire::includes($value, [null]);

            return;
        }

        $owner = Wire::object($value, ['id', 'version', 'manifestSchema', 'treeSha256', 'subtreePath', 'subtreeSha256']);
        self::externalModule($owner->id);
        Wire::pattern($owner->version, Wire::VERSION);
        Wire::includes($owner->manifestSchema, [1, 2]);
        Wire::includes($owner->treeSha256, [$tree]);
        Wire::pattern($owner->subtreePath, '[A-Za-z0-9][A-Za-z0-9_.-]*(?:/[A-Za-z0-9][A-Za-z0-9_.-]*)*', 240);
        Wire::digest($owner->subtreeSha256);

        if ($owner->manifestSchema === 1 && (
            $owner->id !== 'example/content-reference' || $extension->id !== 'example/faq'
            || $owner->version !== $extension->version || $owner->subtreePath !== 'components/faq'
            || (self::FAQ[$owner->version] ?? null) !== [$extension->dataSchema, $tree, $owner->subtreeSha256]
        )) {
            throw new ProtocolError('legacy_carrier_not_allowed');
        }
    }

    private static function externalModule(mixed $id): void
    {
        $module = Wire::pattern($id, Wire::SEGMENT . '/' . Wire::SEGMENT, 100);
        if (in_array(explode('/', $module, 2)[0], ['annabel', 'core', 'system', 'ui'], true)) {
            throw new ProtocolError('invalid_extension_id');
        }
    }

    private static function compatibility(stdClass $target): void
    {
        $compatibility = Wire::object($target->compatibility, ['module', 'theme', 'component']);
        $kind = $target->extension->kind;
        if ($kind === 'module' || $kind === 'component') {
            $module = Wire::object($compatibility->module, ['cms', 'framework', 'php']);
            if ($target->owner?->manifestSchema === 1) {
                self::range($module->cms, legacy: true);
                Wire::includes($module->framework, [null]);
                Wire::includes($module->php, [null]);
            } else {
                self::range($module->cms);
                self::range($module->framework);
                self::range($module->php, php: true);
            }
        } else {
            Wire::includes($compatibility->module, [null]);
        }

        if ($kind === 'theme') {
            $theme = Wire::object($compatibility->theme, ['cmsVersion', 'uiRazor']);
            self::versionWindow($theme->cmsVersion, 'minInclusive');
            Wire::pattern($theme->uiRazor, Wire::VERSION);
        } else {
            Wire::includes($compatibility->theme, [null]);
        }

        if ($kind === 'component') {
            $component = Wire::object($compatibility->component, ['cms', 'uiRazor']);
            self::versionWindow($component->cms, 'min');
            Wire::pattern($component->uiRazor, Wire::VERSION);
        } else {
            Wire::includes($compatibility->component, [null]);
        }
    }

    private static function range(mixed $value, bool $php = false, bool $legacy = false): void
    {
        if (!$php && $value === '*') {
            return;
        }

        $term = '(?:>=|<=|>|<|=)?' . Wire::VERSION;
        $range = Wire::pattern($value, $term . '(?: ' . $term . '){0,3}');
        if ($legacy) {
            return;
        }

        $lower = [0, 0, 0];
        $upper = array_fill(0, 3, self::VERSION_PART_MAX);
        foreach (explode(' ', $range) as $constraint) {
            preg_match('/\A(>=|<=|>|<|=)?([0-9.]+)\z/D', $constraint, $parts);
            $version = array_map('intval', explode('.', $parts[2]));
            $operator = $parts[1] ?: '=';
            if ($operator === '=' || $operator === '>=' || $operator === '>') {
                $lower = max($lower, $operator === '>' ? self::adjacentVersion($version, 1) : $version);
            }
            if ($operator === '=' || $operator === '<=' || $operator === '<') {
                $upper = min($upper, $operator === '<' ? self::adjacentVersion($version, -1) : $version);
            }
        }
        if ($lower > $upper || ($php && $lower < [8, 2, 0])) {
            throw new ProtocolError('invalid_module_constraint');
        }
    }

    /**
     * @param list<int> $version
     * @return list<int>
     */
    private static function adjacentVersion(array $version, int $step): array
    {
        for ($position = 2; $position >= 0; --$position) {
            $version[$position] += $step;
            if ($version[$position] >= 0 && $version[$position] <= self::VERSION_PART_MAX) {
                return $version;
            }
            $version[$position] = $step > 0 ? 0 : self::VERSION_PART_MAX;
        }

        throw new ProtocolError('invalid_module_constraint');
    }

    private static function versionWindow(mixed $value, string $min): void
    {
        if ($value === null) {
            return;
        }

        $interval = Wire::object($value, [$min, 'maxExclusive']);
        if (version_compare(Wire::pattern($interval->$min, Wire::VERSION), Wire::pattern($interval->maxExclusive, Wire::VERSION)) >= 0) {
            throw new ProtocolError('invalid_version_window');
        }
    }

    private static function requires(stdClass $target): void
    {
        $requires = Wire::object($target->requires, ['modules', 'capabilities', 'resources']);
        if (!$requires->modules instanceof stdClass) {
            throw new ProtocolError('invalid_module_dependencies');
        }
        $modules = get_object_vars($requires->modules);
        if (count($modules) > ReferenceProfile::MODULE_DEPENDENCIES) {
            throw new ProtocolError('invalid_module_dependencies');
        }

        $segment = '[A-Za-z][A-Za-z0-9_]*(?:-[A-Za-z0-9_]+)*';
        $legacy = $target->owner?->manifestSchema === 1;
        foreach ($modules as $id => $constraint) {
            Wire::pattern($id, $segment . '(?:/' . $segment . ')?', 100);
            self::range($constraint, legacy: $legacy);
        }

        $capabilities = Wire::list($requires->capabilities, 0, ReferenceProfile::CAPABILITIES);
        foreach ($capabilities as $id) {
            Wire::pattern($id, '[a-z][a-z0-9.-]*', 64);
        }
        Wire::ordered($capabilities);

        $resources = Wire::list($requires->resources, 0, ReferenceProfile::RESOURCE_REFS);
        foreach ($resources as $id) {
            Wire::pattern($id, Wire::SEGMENT . '(?:/' . Wire::SEGMENT . ')+:' . Wire::SEGMENT, 128);
        }
        Wire::ordered($resources);
    }
}
