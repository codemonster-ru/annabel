<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Lifecycle;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\Lifecycle\DeploymentTransition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeploymentTransitionTest extends TestCase
{
    public function testBindingContainsExactDescriptionPlanAndRecoveryPoint(): void
    {
        $bytes = AssetRules::encode(self::description());
        $transition = DeploymentTransition::decode($bytes);
        $id = str_repeat('6', 32);
        $plan = str_repeat('7', 64);
        $recovery = str_repeat('8', 64);

        self::assertSame(self::description(), $transition->description());
        self::assertSame(hash('sha256', $bytes), $transition->digest);
        self::assertSame([
            'version' => 1,
            'operation' => $id,
            'plan' => $plan,
            'description' => hash('sha256', $bytes),
            'recovery' => $recovery,
        ], $transition->binding($id, $plan, $recovery));
        self::assertNotSame($transition->digest, DeploymentTransition::decode($bytes . "\n")->digest);
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsUnreviewedOrAmbiguousMetadata(string $bytes): void
    {
        $this->expectException(ModuleBootFailure::class);
        $this->expectExceptionMessage('extension_transition_manifest_invalid');
        DeploymentTransition::decode($bytes);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidMetadata(): iterable
    {
        $valid = self::description();
        $keys = AssetRules::encode($valid);
        yield 'duplicate key' => ['{"version":1,' . substr($keys, 1)];
        yield 'unknown manifest version' => [AssetRules::encode(['version' => 2] + $valid)];
        yield 'unknown action' => [AssetRules::encode(['action' => 'shell'] + $valid)];
        yield 'skips required checkpoint' => [AssetRules::encode(['checkpoints' => ['reopen_observed']] + $valid)];
        yield 'compatible transition changes documents' => [AssetRules::encode([
            'target' => ['pages' => str_repeat('9', 64)] + $valid['target'],
        ] + $valid)];
        yield 'path or callback field' => [AssetRules::encode([
            'target' => ['command' => '/tmp/callback.php'] + $valid['target'],
        ] + $valid)];
    }

    /** @return array<string,mixed> */
    private static function description(): array
    {
        $source = [
            'release' => str_repeat('b', 64),
            'assets' => str_repeat('c', 64),
            'registry' => str_repeat('d', 64),
            'owner' => ['version' => '1.0.0', 'digest' => str_repeat('e', 64), 'enabled' => true],
            'theme' => [
                'id' => 'annabel/system', 'version' => '1.0.0', 'digest' => str_repeat('f', 64),
                'selectionRevision' => 3, 'settingsRevision' => 1, 'schema' => str_repeat('1', 64),
            ],
            'pages' => str_repeat('2', 64),
        ];

        return [
            'version' => 1, 'installation' => str_repeat('a', 32), 'database' => str_repeat('3', 64),
            'module' => 'northstar/noticeboard', 'action' => 'update', 'source' => $source,
            'target' => [
                'release' => str_repeat('4', 64), 'assets' => str_repeat('5', 64),
                'owner' => ['version' => '1.0.1', 'digest' => str_repeat('0', 64), 'enabled' => true],
            ] + $source,
            'schema' => str_repeat('1', 64), 'component' => 'compatible',
            'checkpoints' => [
                'target_staging_verified', 'schema_installed_disabled', 'asset_activation',
                'theme_reconciled', 'target_owner_verified', 'target_readiness',
                'reopen_authorized', 'reopen_observed',
            ],
        ];
    }
}
