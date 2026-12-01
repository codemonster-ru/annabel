<?php

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Modules\Core\ModuleLoadPlan;
use PHPUnit\Framework\TestCase;

final class ModuleLoadPlanTest extends TestCase
{
    public function testSchemaTwoSortsDependencyKeysAndSchemaOneRetainsDeclarationOrder(): void
    {
        $providers = [
            'sample/y' => new ModuleDefinition('sample/y', '1.0.0', '/y'),
            'sample/z' => new ModuleDefinition('sample/z', '1.0.0', '/z'),
        ];
        foreach ([
            [1, ['sample/z', 'sample/y'], ['sample/z', 'sample/y', 'sample/a']],
            [2, ['sample/z', 'sample/y'], ['sample/y', 'sample/z', 'sample/a']],
            [2, ['sample/y', 'sample/z'], ['sample/y', 'sample/z', 'sample/a']],
        ] as [$schema, $dependencies, $expected]) {
            $consumer = new ModuleDefinition('sample/a', '1.0.0', '/a', $dependencies, schemaVersion: $schema);
            self::assertSame($expected, array_keys(ModuleLoadPlan::resolve($providers + ['sample/a' => $consumer])->modules));
        }
    }

    public function testOrdersVerifiedDependenciesAndExcludesTheAffectedBranches(): void
    {
        $plan = ModuleLoadPlan::resolve([
            'base' => new ModuleDefinition('base', '1.1.0', '/example'),
            'valid' => new ModuleDefinition('valid', '1.0.0', '/example', ['base'], constraints: ['base' => '>=1.0.0 <2.0.0']),
            'cycle-a' => new ModuleDefinition('cycle-a', '1.0.0', '/example', ['cycle-b']),
            'cycle-b' => new ModuleDefinition('cycle-b', '1.0.0', '/example', ['cycle-a']),
            'disabled' => new ModuleDefinition('disabled', '1.0.0', '/example', ['inactive']),
            'version' => new ModuleDefinition('version', '1.0.0', '/example', ['base'], constraints: ['base' => '2.0.0']),
            'dependent' => new ModuleDefinition('dependent', '1.0.0', '/example', ['disabled']),
        ]);
        self::assertSame(['base', 'valid'], array_keys($plan->modules));
        self::assertSame('cyclic_dependency', $plan->issues['cycle-a']);
        self::assertSame('unavailable_dependency', $plan->issues['dependent']);
        self::assertSame('unavailable_dependency', $plan->issues['version']);
    }
}
