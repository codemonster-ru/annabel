<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Package\PackageBuilder;
use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class PackageFilesystemTest extends PackageTestCase
{
    /** @return iterable<string, array{string}> */
    public static function specialFiles(): iterable
    {
        yield 'symlink' => ['symlink'];
        yield 'hardlink' => ['hardlink'];
        yield 'fifo' => ['fifo'];
    }

    #[DataProvider('specialFiles')]
    public function testBuilderRefusesNonOwnedSourceEntries(string $type): void
    {
        $source = $this->area . '/author';
        self::copy(self::fixtures() . '/modules-v2/minimal', $source);
        $witness = $this->area . '/outside-proof';
        file_put_contents($witness, 'preserve');
        $path = $source . '/src/Link.php';
        if ($type === 'symlink') {
            self::assertTrue(symlink($witness, $path));
        } elseif ($type === 'hardlink') {
            self::assertTrue(link($witness, $path));
        } else {
            if (!function_exists('posix_mkfifo')) {
                self::markTestSkipped('Native POSIX FIFO fixture is unavailable.');
            }
            self::assertTrue(posix_mkfifo($path, 0600));
        }

        $this->rejects('package_file_untrusted', fn () => $this->minimal($source));
        self::assertSame('preserve', file_get_contents($witness));
        self::assertSame([], glob($this->output . '/.attempt-*'));
    }

    public function testProviderTemplatesMigrationsAndSeedsRemainInert(): void
    {
        $source = $this->area . '/author';
        self::copy(self::fixtures() . '/modules-v2/minimal', $source);
        $sentinel = $this->area . '/executed';
        $php = '<?php file_put_contents(' . var_export($sentinel, true) . ', "executed");';
        mkdir($source . '/views');
        mkdir($source . '/database/migrations', 0700, true);
        mkdir($source . '/database/seeds');
        file_put_contents($source . '/src/Provider.php', $php);
        file_put_contents($source . '/views/index.razor.php', $php);
        file_put_contents($source . '/database/migrations/2026_12_03_000000_example_minimal_probe.php', $php);
        file_put_contents($source . '/database/seeds/ExampleSeed.php', $php);
        $manifest = json_decode(file_get_contents($source . '/module.json'), flags: JSON_THROW_ON_ERROR);
        $manifest->provider = 'AnnabelExtension\\Example\\Minimal\\Provider';
        $manifest->views = 'views';
        $manifest->migrations = 'database/migrations';
        $manifest->seeds = 'database/seeds';
        $manifest->tables = ['m_example_minimal_probe'];
        file_put_contents($source . '/module.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $built = $this->minimal($source);
        self::assertFileDoesNotExist($sentinel);

        $target = $this->target($this->projection($built));
        $result = (new PackageExtractor())->extract($built['path'], $target, $this->staging);
        self::assertSame($php, file_get_contents($result['path'] . '/artifact/src/Provider.php'));
        self::assertSame($php, file_get_contents($result['path'] . '/artifact/views/index.razor.php'));
        self::assertFileDoesNotExist($sentinel);
    }

    public function testExistingDestinationConflictsRemainUntouched(): void
    {
        $source = $this->area . '/author';
        self::copy(self::fixtures() . '/modules-v2/minimal', $source);
        $one = $this->minimal($source);
        $first = $this->target($this->projection($one));
        $extractor = new PackageExtractor();
        $sealed = $extractor->extract($one['path'], $first, $this->staging);
        $head = file_get_contents($sealed['path'] . '/target.json');

        file_put_contents($source . '/src/Extra.php', "<?php\n");
        $two = $this->minimal($source);
        $second = $this->target($this->projection($two));
        self::assertSame($first->slot, $second->slot);
        self::assertNotSame($first->targetRef, $second->targetRef);
        $this->rejects('package_destination_conflict', fn () => $extractor->extract($two['path'], $second, $this->staging));
        self::assertSame($head, file_get_contents($sealed['path'] . '/target.json'));
        self::assertFileDoesNotExist($sealed['path'] . '/artifact/src/Extra.php');

        $artifact = $sealed['path'] . '/artifact';
        chmod($artifact . '/module.json', 0600);
        file_put_contents($artifact . '/module.json', "changed\n");
        chmod($artifact . '/module.json', 0400);
        $this->rejects('package_destination_conflict', fn () => $extractor->extract($one['path'], $first, $this->staging));
        self::assertSame("changed\n", file_get_contents($artifact . '/module.json'));
        self::assertSame([], glob($this->staging . '/.attempt-*'));
    }

    public function testSymlinkStagingRootDoesNotWriteToItsTarget(): void
    {
        $built = $this->minimal();
        $outside = $this->directory('outside');
        file_put_contents($outside . '/keep', 'untouched');
        $path = $this->area . '/linked-stage';
        symlink($outside, $path);

        $this->rejects('package_directory_untrusted', fn () => (new PackageExtractor())->extract(
            $built['path'],
            $this->target($this->projection($built)),
            $path,
        ));
        self::assertSame(['.', '..', 'keep'], scandir($outside));
        self::assertSame('untouched', file_get_contents($outside . '/keep'));
    }

    public function testThemeKeepsItsTighterRazorFileLimit(): void
    {
        $source = $this->area . '/theme';
        self::copy(self::fixtures() . '/themes/fieldnotes', $source);
        $path = $source . '/views/pages/article.razor.php';
        file_put_contents($path, str_pad(file_get_contents($path), 262145));
        $this->rejects('package_manifest_invalid', fn () => (new PackageBuilder())->build(
            $source,
            $this->output,
            PackageKind::Theme,
            'codemonster/fieldnotes',
        ));
        self::assertSame([], glob($this->output . '/*.tar'));
    }

    public function testComponentCannotRequestAnUndeclaredOwnerResource(): void
    {
        $source = $this->area . '/carrier';
        self::copy(self::fixtures() . '/modules/content-reference', $source);
        $module = json_decode(file_get_contents(self::fixtures() . '/modules-v2/minimal/module.json'), flags: JSON_THROW_ON_ERROR);
        $module->id = 'example/content-reference';
        $module->namespace = 'AnnabelExtension\\Example\\ContentReference';
        file_put_contents($source . '/module.json', json_encode($module, JSON_THROW_ON_ERROR));
        $descriptor = $source . '/components/faq/component.json';
        $component = json_decode(file_get_contents($descriptor), flags: JSON_THROW_ON_ERROR);
        $component->assets->required = ['module/example/content-reference:missing'];
        file_put_contents($descriptor, json_encode($component, JSON_THROW_ON_ERROR));
        $this->rejects('package_asset_dependency', fn () => (new PackageBuilder())->build(
            $source,
            $this->output,
            PackageKind::Component,
            'codemonster/faq',
            'components/faq',
        ));
    }
}
