<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Assets;

use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\FailureDiagnostics;
use Codemonster\Http\Response;

final class AssetRuntime
{
    public const SHELL_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'",
    ];

    public function __construct(private readonly ModuleManager $modules)
    {
    }

    public function configured(): bool
    {
        return !in_array(PHP_SAPI, ['cli', 'cli-server'], true)
            || env('CMS_ASSET_STORE') !== null || env('CMS_ASSET_GENERATION') !== null;
    }

    public function catalogue(AssetScope $scope): AssetCatalogue
    {
        $store = env('CMS_ASSET_STORE');
        $generation = env('CMS_ASSET_GENERATION');
        if (!is_string($store) || !is_string($generation) || !AssetRules::validDigest($generation)) {
            throw new AssetFailure('asset_generation_configuration_invalid');
        }

        return AssetCatalogue::read($store, $generation, $scope);
    }

    /** @param array<string,mixed>|null $theme */
    public function collector(AssetScope $scope, ?array $theme = null, ?AssetCatalogue $catalogue = null): AssetCollector
    {
        $catalogue ??= $this->catalogue($scope);
        if ($catalogue->scope !== $scope) {
            throw new AssetFailure('asset_scope_mismatch');
        }
        $owners = [];
        if ($scope === AssetScope::Public) {
            foreach ($this->modules->definitions() as $module) {
                if (!$module->system && $module->digest !== null) {
                    $owners['module/' . strtolower($module->name)] = ['version' => $module->version, 'digest' => $module->digest];
                }
            }
            if ($theme !== null && $catalogue->themeRegistry !== null) {
                $owners['theme/' . $theme['id']] = ['version' => $theme['version'], 'digest' => $theme['digest']];
            }
        }

        return new AssetCollector($catalogue, $owners);
    }

    /** @return array{head: string, body: string, generation: string} */
    public function tags(AssetScope $scope, string ...$ids): array
    {
        $collector = $this->collector($scope);
        $collector->require(...$ids);
        $plan = $collector->freeze();
        $renderer = new AssetRenderer();

        return ['head' => $renderer->head($plan), 'body' => $renderer->body($plan), 'generation' => $plan->generation];
    }

    /** @param array<string, string> $headers */
    public static function failure(AssetFailure $failure, array $headers = []): Response
    {
        $reference = bin2hex(random_bytes(8));
        FailureDiagnostics::record('Annabel asset resolution', $reference, 503, $failure);

        return new Response('Required frontend resources are unavailable.', 503, [
            'Cache-Control' => 'private, no-store',
            'X-Annabel-Error-Code' => 'asset_generation_unavailable',
            'X-Annabel-Reference' => $reference,
        ] + $headers);
    }
}
