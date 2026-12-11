<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Package\PackageBuilder;
use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageLayout;
use Codemonster\Cms\Support\Distribution\Package\PackageWorkspace;
use PHPUnit\Framework\Attributes\DataProvider;

final class PackageBoundsTest extends PackageTestCase
{
    /** @return iterable<string, array{PackageKind}> */
    public static function externalKinds(): iterable
    {
        yield 'module' => [PackageKind::Module];
        yield 'theme' => [PackageKind::Theme];
    }

    #[DataProvider('externalKinds')]
    public function testOuterEntryDepthAndPayloadBounds(PackageKind $kind): void
    {
        $full = new PackageLayout($kind, null);
        for ($i = 1; $i <= $kind->entries(); ++$i) {
            $full->add('entry-' . $i, true, 0);
        }
        $this->rejects('package_entry_limit', fn () => $full->add('another', true, 0));

        $deep = new PackageLayout($kind, null);
        $path = 'first';
        for ($i = 1; $i <= 12; ++$i) {
            $deep->add($path, true, 0);
            $path .= '/next';
        }
        $this->rejects('package_depth_limit', fn () => $deep->add($path, true, 0));

        $bytes = new PackageLayout($kind, null);
        $bytes->add('asset', false, $kind->payloadBytes());
        $this->rejects('package_payload_limit', fn () => $bytes->add('extra', false, 1));
    }

    public function testComponentCountsDepthAndPayloadIndependentlyOfCarrier(): void
    {
        $count = $this->subtree();
        for ($i = 1; $i <= 128; ++$i) {
            $count->add('components/faq/node-' . $i, true, 0);
        }
        $this->rejects('package_subtree_limit', fn () => $count->add('components/faq/extra', true, 0));

        $depth = $this->subtree();
        $path = 'components/faq/one';
        for ($i = 1; $i <= 8; ++$i) {
            $depth->add($path, true, 0);
            $path .= '/next';
        }
        $this->rejects('package_subtree_limit', fn () => $depth->add($path, true, 0));

        $bytes = $this->subtree();
        $bytes->add('components/faq/view', false, 2 * 1024 * 1024);
        $this->rejects('package_subtree_limit', fn () => $bytes->add('components/faq/extra', false, 1));
    }

    public function testPathSegmentAndOverallBounds(): void
    {
        PackageLayout::path(str_repeat('a', 100) . '/' . str_repeat('b', 100) . '/' . str_repeat('c', 38));
        $this->rejects('package_path_invalid', fn () => PackageLayout::path(str_repeat('a', 101)));
        $this->rejects('package_path_invalid', fn () => PackageLayout::path(str_repeat('a', 100) . '/' . str_repeat('b', 100) . '/' . str_repeat('c', 39)));
        $this->rejects('package_path_invalid', fn () => PackageLayout::path("part/\u{0430}"));
        $this->rejects('package_path_invalid', fn () => PackageLayout::path("part/\tname"));
    }

    public function testExactWrapperLimitReachesJcsAndOneOverStopsAtLength(): void
    {
        $built = $this->minimal();
        $outside = str_pad('{}', 65_536);
        foreach ([$outside, $outside . ' '] as $index => $wrapper) {
            $code = $index === 0 ? 'package_wrapper_invalid' : 'package_wrapper_limit';
            $this->rejects($code, fn () => $this->extractBytes(self::archive($wrapper, []), $this->projection($built)));
        }
        $this->noCandidate();
    }

    public function testApprovedAlignedArchiveLengthsArePreservedInTargetValidation(): void
    {
        $targets = [$this->projection($this->minimal()), $this->projection((new PackageBuilder())->build(
            self::fixtures() . '/themes/fieldnotes',
            $this->output,
            PackageKind::Theme,
            'codemonster/fieldnotes',
        ))];
        foreach ($targets as $target) {
            $kind = PackageKind::from($target->extension->kind);
            $bound = $kind === PackageKind::Theme ? 68_224_000 : 17_368_576;
            $target->package->archiveBytes = $bound;
            self::assertSame($bound, $this->target($target)->archiveBytes);
            $target->package->archiveBytes = $bound + 512;
            $this->rejects('package_target_invalid', fn () => $this->target($target));
        }
    }

    public function testAttemptBudgetExhaustionLeavesUnrelatedFilesUntouched(): void
    {
        $built = $this->minimal();
        $target = $this->target($this->projection($built));
        file_put_contents($this->staging . '/unrelated', 'keep');
        $extractor = new PackageExtractor();
        $this->rejects('package_disk_limit', fn () => $extractor->extract($built['path'], $target, $this->staging, 40_959));
        self::assertFileDoesNotExist($this->staging . '/' . $target->slot);
        self::assertSame([], glob($this->staging . '/.attempt-*'));
        self::assertSame('keep', file_get_contents($this->staging . '/unrelated'));
        $result = $extractor->extract($built['path'], $target, $this->staging, 40_960);
        self::assertFalse($result['existing']);
        self::assertFileExists($result['path'] . '/artifact/module.json');
    }

    public function testMetadataBudgetAtTheExactCapAndOneByteOver(): void
    {
        $workspace = new PackageWorkspace($this->output);
        try {
            $workspace->reserve(PackageKind::METADATA_BYTES, metadata: true);
            $this->rejects('package_disk_limit', fn () => $workspace->reserve(1, metadata: true));
        } finally {
            $workspace->clean();
        }
    }

    private function subtree(): PackageLayout
    {
        $layout = new PackageLayout(PackageKind::Component, 'components/faq');
        $layout->add('components', true, 0);
        $layout->add('components/faq', true, 0);

        return $layout;
    }
}
