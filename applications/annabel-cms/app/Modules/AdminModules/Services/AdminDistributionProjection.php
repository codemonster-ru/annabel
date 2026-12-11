<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminModules\Services;

use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\Services\ModuleInstallationRegistry;
use Codemonster\Cms\Support\Components\ComponentRegistry;
use Codemonster\Cms\Support\Distribution\Licensing\Entitlement;
use Codemonster\Cms\Support\Distribution\Licensing\LicenseProjection;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Distribution\Participation\PolicySnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Cms\Support\Lifecycle\ExtensionLifecycleCoordinator;
use Codemonster\Cms\Support\Themes\ThemeDeployment;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Cms\Support\Themes\ThemeState;
use Codemonster\DateTime\SystemClock;
use Composer\InstalledVersions;
use JsonException;
use RuntimeException;
use stdClass;

final readonly class AdminDistributionProjection
{
    private const PAGE_SIZE = 12;

    public function __construct(
        private ModuleManager $modules,
        private ModuleInstallationRegistry $installations,
        private ThemeDeployment $themes,
        private ThemeState $themeState,
    ) {
    }

    /** @param array{module:bool,theme:bool,license:bool,manageModule:bool,manageTheme:bool} $access
     * @return array<string,mixed>
     */
    public function read(string $scope, int $page, array $access, ?string $focus): array
    {
        $base = base_path();
        $context = $policy = null;
        $status = 'participation_unavailable';
        try {
            $context = ParticipationContext::read($base);
            $policy = $context->authority->current();
            $status = match (true) {
                $policy->body->scope->freshnessRef === null => 'metadata_unknown',
                $context->authority->hasCurrentMetadata($policy) => 'verified',
                default => 'participation_stale',
            };
        } catch (RuntimeException|JsonException $error) {
            $status = match ($error->getMessage()) {
                'participation_stale' => 'participation_stale',
                'participation_release_mismatch' => 'participation_release_mismatch',
                default => 'participation_unavailable',
            };
        }
        $targets = $policy?->body->targets ?? [];
        $deadline = $targets === [] ? null : $targets[0]->receipt->deadline;
        $now = time();
        if ($policy !== null && $status === 'verified') {
            try {
                $now = (new DecisionClock(new SystemClock()))->sample($policy->body->scope->clockFloor, true);
                if ($deadline !== null && $now >= $deadline) {
                    $status = 'metadata_stale';
                }
            } catch (ProtocolError) {
                $status = 'clock_discrepancy';
            }
        }
        $details = [];
        if ($context !== null && $policy !== null && in_array($status, ['verified', 'metadata_stale'], true)) {
            try {
                $details = $context->authority->adminEvidence()->catalogue($policy);
            } catch (RuntimeException|JsonException) {
                $status = 'trust_failure';
            }
        }
        $header = [
            'state' => $status,
            'publisherId' => $policy?->body->scope->publisherId,
            'repositoryId' => $policy?->body->scope->repositoryId,
            'generation' => $policy?->body->generation,
            'lastVerifiedAt' => self::instant($policy?->body->scope->clockFloor ?? null),
            'deadline' => self::instant($deadline),
        ];

        $licenses = null;
        $binding = 'unknown';
        if ($context !== null && $access['license'] && ($scope === 'licenses' || $targets !== [])) {
            try {
                $licenses = $context->licensing();
                $binding = 'confirmed';
            } catch (RuntimeException|JsonException) {
                $binding = 'unconfirmed';
            }
        }
        if ($scope === 'licenses') {
            $products = [];
            foreach ($targets as $target) {
                if ($target->access === 'entitlement') {
                    $products[$target->productId] = $target->productId;
                }
            }
            ksort($products, SORT_STRING);
            $result = $this->result($header, $products, $page);
            $result['rows'] = array_map(fn (string $product): array => [
                'productId' => $product,
                'binding' => $binding,
                ...$this->license($licenses, $product),
            ], $result['rows']);

            return $result;
        }

        $records = $access['module'] ? $this->installations->records() : null;
        $themeRows = [];
        $selectedTheme = null;
        if ($access['theme'] && in_array($scope, ['all', 'theme'], true)) {
            try {
                $themeRows = $this->themes->snapshot()['themes'];
                $selectedTheme = $this->themeState->active();
            } catch (RuntimeException|JsonException) {
                // Deployment write or an invalid active generation may hide theme state.
            }
        }

        $domain = $this->installed($records, $themeRows, $selectedTheme);
        $items = $this->items($scope, $targets, $policy, $domain);
        if ($focus !== null) {
            foreach ($items as $index => $item) {
                if ($item->targetRef === $focus) {
                    $page = intdiv($index, self::PAGE_SIZE) + 1;
                    break;
                }
            }
        }
        $result = $this->result($header, $items, $page);
        $modules = $records === null ? $this->modules : $this->modulesFor($result['rows'], $records);
        $observedLicenses = [];
        $components = null;
        $componentChecked = false;

        $result['rows'] = array_map(function (stdClass $row) use (
            $base,
            $context,
            $policy,
            $status,
            $now,
            $details,
            $domain,
            $access,
            $records,
            $themeRows,
            $licenses,
            $binding,
            $modules,
            &$observedLicenses,
            &$components,
            &$componentChecked,
        ): array {
            $ref = $row->targetRef;
            $target = $ref === null ? null : ($details[$ref] ?? null);
            $carrier = $row->ownerPin;
            $installed = $domain[$row->kind . '/' . $row->id] ?? null;
            $version = $carrier->version ?? $row->version;
            $owner = $carrier->id ?? $row->id;
            $admitted = false;
            if ($ref !== null && $row->kind === 'theme') {
                $theme = $themeRows[$row->id] ?? null;
                $admitted = $theme !== null && $theme['digest'] === $row->treeSha256 && $theme['version'] === $version;
            } elseif ($ref !== null && $records !== null) {
                $candidate = $modules->verifiedAdmission($owner, $row->treeSha256);
                $admitted = $candidate !== null && $candidate->version === $version;
                if ($carrier !== null) {
                    $installed = null;
                    // A disabled or missing extension cannot be an eligible component owner.
                    if (($records[$owner]['is_enabled'] ?? false) || $this->modules->isReleaseModule($owner)) {
                        if (!$componentChecked) {
                            $componentChecked = true;
                            try {
                                $components = ComponentRegistry::load(
                                    $base,
                                    (string) env('CMS_ASSET_GENERATION'),
                                    (string) env('CMS_COMPONENT_REGISTRY_SHA256'),
                                    $modules->eligible($records)->modules,
                                );
                            } catch (RuntimeException|JsonException) {
                                // Component enrollment must come from the active registry.
                            }
                        }
                        try {
                            $enrolled = $components?->get($row->id);
                            if ($enrolled !== null && $enrolled->owner->id === $owner) {
                                $installed = ['version' => $enrolled->owner->version, 'digest' => $enrolled->owner->digest, 'active' => true];
                            }
                        } catch (RuntimeException|JsonException) {
                        }
                    }
                }
            }
            $handoff = null;
            if ($context !== null && $policy !== null && $ref !== null && !$admitted) {
                try {
                    $handoff = $context->authority->adminEvidence()->handoffTime($policy->body->scope->qualification->releaseSha256, $ref);
                } catch (RuntimeException|JsonException) {
                    // Damaged display evidence cannot report a verified handoff.
                }
            }

            $compatibility = $target === null ? 'compatibility_unknown' : $this->compatibility($target, $records);
            $eligibility = match ($row->access) {
                'free' => 'free', 'entitlement' => 'unknown', default => null,
            };
            $licenseDeadline = null;
            $updateWindow = null;
            if ($row->access === 'entitlement') {
                $observation = $observedLicenses[$row->productId] ??= $this->license($licenses, $row->productId);
                $eligibility = !$access['license'] ? 'restricted' : ($binding === 'unconfirmed' ? 'binding_unconfirmed' : $observation['state']);
                $licenseDeadline = $observation['effectiveDeadline'] ?? null;
                $updateWindow = $observation['updateWindow'] ?? null;
                if ($eligibility === 'valid' && is_string($row->publishedAt ?? null)) {
                    try {
                        Entitlement::requireRelease((object) $observation, $row->productId, $ref, $row->publishedAt, 'install');
                        $eligibility = 'eligible';
                    } catch (ProtocolError $error) {
                        $eligibility = $error->getMessage() === 'entitlement_release_ineligible' ? 'outside_update_window' : 'right_required';
                    }
                }
            }
            $candidate = match (true) {
                $admitted => 'admitted',
                $handoff !== null => 'verified_candidate',
                default => 'candidate_missing',
            };
            $accessToOperation = $row->kind === 'theme' ? $access['manageTheme'] : $access['manageModule'];
            $currentVersion = $carrier === null ? ($installed['version'] ?? null) : ($records[$owner]['installed_version'] ?? null);
            $operator = match (true) {
                $ref === null => $row->origin,
                $row->withdrawnAt !== null => 'withdrawn',
                $status !== 'verified' => $status,
                $compatibility !== 'compatible' => $compatibility,
                !in_array($eligibility, ['free', 'eligible'], true) => $eligibility,
                $candidate !== 'admitted' => $candidate,
                !ExtensionLifecycleCoordinator::configured() => 'participation_unavailable',
                !$accessToOperation => 'restricted',
                ($installed['active'] ?? false) && $row->kind === 'theme' && $installed['digest'] === $row->treeSha256 => 'already_active',
                $row->kind !== 'theme' && $currentVersion !== null && version_compare($version, $currentVersion, '<=') => 'already_installed',
                default => 'preview',
            };
            $deadline = $row->receipt->deadline ?? null;
            if ($licenseDeadline !== null && $deadline !== null) {
                $deadline = min($deadline, $licenseDeadline);
            }

            return [
                'id' => $row->id, 'kind' => $row->kind, 'origin' => $row->origin,
                'productId' => $row->productId, 'targetRef' => $ref, 'version' => $row->version,
                'archiveSha256' => $target?->package->archiveSha256, 'treeSha256' => $row->treeSha256,
                'access' => $row->access, 'withdrawnAt' => $row->withdrawnAt, 'compatibility' => $compatibility,
                'eligibility' => $eligibility, 'candidate' => $ref === null ? null : $candidate, 'handoffAt' => self::instant($handoff),
                'deadline' => self::instant($deadline), 'updateWindowExpired' => $updateWindow !== null && $now >= Wire::utc($updateWindow->end),
                'installed' => $installed,
                'carrier' => $carrier === null ? null : ['id' => $owner, 'version' => $version, 'digest' => $carrier->treeSha256,
                    'installed' => $domain['module/' . $owner] ?? null],
                'operator' => $operator,
                'action' => $operator !== 'preview' ? null : ($row->kind === 'theme' ? 'activate' : ($currentVersion === null ? 'install' : 'update')),
            ];
        }, $result['rows']);

        return $result;
    }

    /**
     * @param list<stdClass> $rows
     * @param array<string,array<string,mixed>> $records
     */
    private function modulesFor(array $rows, array $records): ModuleManager
    {
        $owners = [];
        $needsRegistry = false;
        foreach ($rows as $row) {
            if ($row->targetRef === null || $row->kind === 'theme') {
                continue;
            }
            $owner = $row->ownerPin->id ?? $row->id;
            $owners[$owner] = true;
            if ($row->ownerPin !== null && (($records[$owner]['is_enabled'] ?? false) || $this->modules->isReleaseModule($owner))) {
                $needsRegistry = true;
            }
        }
        if ($needsRegistry) {
            foreach ($records as $id => $record) {
                if ($record['is_enabled'] && !$this->modules->isReleaseModule($id)) {
                    $owners[$id] = true;
                }
            }
        }

        return $owners === [] ? $this->modules : $this->modules->distributionInventory($owners);
    }

    /** @return array<string,mixed> */
    private function license(?LicenseProjection $view, string $product): array
    {
        try {
            return $view?->observe($product) ?? ['state' => 'unknown'];
        } catch (RuntimeException|JsonException $error) {
            return ['state' => match ($error->getMessage()) {
                'entitlement_required' => 'unknown',
                'clock_discrepancy' => 'clock_discrepancy',
                default => 'trust_failure',
            }];
        }
    }

    /** @param array<string,array<string,mixed>>|null $records */
    private function compatibility(stdClass $target, ?array $records): string
    {
        $cms = (string) config('cms.version');
        $module = $target->compatibility->module;
        $theme = $target->compatibility->theme;
        $component = $target->compatibility->component;
        if ($module !== null && !ModuleManifest::supports($cms, $module->cms)) {
            return 'incompatible_cms';
        }
        if ($module?->framework !== null && !ModuleManifest::supports(
            ltrim((string) InstalledVersions::getPrettyVersion('codemonster-ru/annabel'), 'v'),
            $module->framework,
        )) {
            return 'incompatible_framework';
        }
        if ($module?->php !== null && !ModuleManifest::supports(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION, $module->php)) {
            return 'incompatible_php';
        }
        $ui = $theme->uiRazor ?? $component->uiRazor ?? null;
        if ($ui !== null && $ui !== ThemeMetadata::UI) {
            return 'incompatible_ui';
        }
        $range = $theme->cmsVersion ?? $component->cms ?? null;
        if ($range !== null && (version_compare($cms, $range->minInclusive ?? $range->min, '<') || version_compare($cms, $range->maxExclusive, '>='))) {
            return 'incompatible_cms';
        }
        foreach ($target->requires->modules as $id => $constraint) {
            if ($records === null) {
                return 'compatibility_unknown';
            }
            $installed = $records[$id]['installed_version'] ?? null;
            if (!is_string($installed) || !ModuleManifest::supports($installed, $constraint)) {
                return 'incompatible_dependency';
            }
        }

        return 'compatible';
    }

    /** @return array<string,array{version:mixed,digest:mixed,active:bool}>
     * @param array<string,array<string,mixed>>|null $records
     * @param array<string,array<string,mixed>> $themes
     * @param array<string,mixed>|null $active
     */
    private function installed(?array $records, array $themes, ?array $active): array
    {
        $rows = [];
        foreach ($records ?? [] as $id => $record) {
            if (!$this->modules->isReleaseModule($id)) {
                $rows['module/' . $id] = ['version' => $record['installed_version'], 'digest' => $record['artifact_digest'],
                    'active' => (bool) $record['is_enabled']];
            }
        }
        foreach ($themes as $id => $theme) {
            $rows['theme/' . $id] = ['version' => $theme['version'], 'digest' => $theme['digest'],
                'active' => $id === ($active['theme_id'] ?? null) && $theme['digest'] === ($active['artifact_digest'] ?? null)];
        }

        return $rows;
    }

    /** @param list<stdClass> $targets
     * @param array<string,array{version:mixed,digest:mixed,active:bool}> $domain
     * @return list<stdClass>
     */
    private function items(string $scope, array $targets, ?PolicySnapshot $policy, array $domain): array
    {
        $items = $listed = $aliases = [];
        foreach ($policy?->body->coverage->aliases ?? [] as $alias) {
            $aliases[$alias->kind . '/' . $alias->id] = $alias->productId;
        }
        foreach ($targets as $target) {
            if ($scope === 'all' || $target->kind === $scope || ($scope === 'module' && $target->kind === 'component')) {
                $items[] = (object) [...get_object_vars($target), 'origin' => 'governed'];
                $listed[$target->kind . '/' . $target->id] = true;
            }
        }
        foreach ($domain as $identity => $installed) {
            [$kind, $id] = explode('/', $identity, 2);
            if (($scope !== $kind && $scope !== 'all') || isset($listed[$identity])) {
                continue;
            }
            $origin = match (true) {
                $policy === null => 'publisher_unknown',
                isset($aliases[$identity]) => 'governed',
                in_array(explode('/', $id, 2)[0], $policy->body->coverage->reservedNamespaces, true) => 'publisher_unknown',
                default => 'independent',
            };
            $items[] = (object) ['kind' => $kind, 'id' => $id, 'origin' => $origin, 'productId' => $aliases[$identity] ?? null,
                'version' => $installed['version'], 'targetRef' => null, 'treeSha256' => null,
                'ownerPin' => null, 'access' => null, 'withdrawnAt' => null];
        }
        usort($items, static fn (stdClass $a, stdClass $b): int => [$a->kind, $a->id, $a->version, $a->targetRef] <=> [$b->kind, $b->id, $b->version, $b->targetRef]);

        return $items;
    }

    /**
     * @template T
     * @param array<string,mixed> $header
     * @param array<array-key,T> $items
     * @return array{projection:array<string,mixed>,page:int,pageSize:int,total:int,rows:list<T>}
     */
    private function result(array $header, array $items, int $page): array
    {
        $total = count($items);
        $page = max(1, min($page, (int) ceil($total / self::PAGE_SIZE)));

        return [
            'projection' => $header, 'page' => $page, 'pageSize' => self::PAGE_SIZE, 'total' => $total,
            'rows' => array_values(array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)),
        ];
    }

    private static function instant(?int $time): ?string
    {
        return $time === null || $time === 0 ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
