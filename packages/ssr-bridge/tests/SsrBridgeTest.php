<?php

declare(strict_types=1);

use Codemonster\Ssr\SsrBridge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SsrBridge::class)]
final class SsrBridgeTest extends TestCase
{
    /** @param array<string, string> $config */
    #[Test]
    #[DataProvider('localScriptPaths')]
    public function localScriptPathMatchesThePublishedServiceOrAnExplicitOverride(array $config, string $expected): void
    {
        $bridge = new class ($config) extends SsrBridge {
            public function scriptPath(): string
            {
                return $this->config['script'];
            }
        };

        self::assertSame($expected, $bridge->scriptPath());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function localScriptPaths(): array
    {
        return [
            'published service' => [[], 'node_modules/@codemonster-ru/ssr-service/dist/bin/cli.js'],
            'configured override' => [['script' => 'vendor/custom-ssr.js'], 'vendor/custom-ssr.js'],
        ];
    }

    #[Test]
    public function unknownModeThrows(): void
    {
        try {
            $bridge = new SsrBridge([
                'mode' => 'foo',
                'script' => __FILE__,
            ]);
            $bridge->render('Home');

            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unknown SSR mode: foo', $e->getMessage());
        }
    }
}
