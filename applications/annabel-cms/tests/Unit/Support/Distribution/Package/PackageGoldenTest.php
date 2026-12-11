<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution\Package;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use Codemonster\Cms\Support\Distribution\Package\PackageBuilder;
use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\UstarHeader;
use Codemonster\Cms\Support\Themes\ThemeArtifact;
use PHPUnit\Framework\Attributes\DataProvider;

final class PackageGoldenTest extends PackageTestCase
{
    /** @return iterable<string, array{string}> */
    public static function vectors(): iterable
    {
        foreach (['minimal', 'faq1', 'faq2', 'fieldnotes'] as $label) {
            yield $label => [$label];
        }
    }

    #[DataProvider('vectors')]
    public function testTwoCleanBuildsAndSealedRevalidation(string $label): void
    {
        $vectors = json_decode(file_get_contents(self::fixtures() . '/stage-10/g2-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
        $ref = $vectors[$label];
        $fixture = self::fixtures() . '/' . $ref['source'];
        $first = $this->area . '/clean-a';
        $second = $this->area . '/clean-b';
        self::copy($fixture, $first);
        self::copy($fixture, $second, reverse: true);

        $builder = new PackageBuilder();
        $kind = PackageKind::from($ref['kind']);
        $subtree = $kind === PackageKind::Component ? 'components/faq' : null;
        $a = $builder->build($first, $this->directory('out-a'), $kind, $ref['product'], $subtree);
        $b = $builder->build($second, $this->directory('out-b'), $kind, $ref['product'], $subtree);
        self::assertFileEquals($a['path'], $b['path']);
        self::assertSame($a['inventory'], $b['inventory']);
        self::assertSame($ref['archiveSha256'], hash_file('sha256', $a['path']));
        self::assertSame($ref['bytes'], filesize($a['path']));
        self::assertSame($ref['wrapperSha256'], hash('sha256', $a['wrapper']));
        self::assertSame($ref['treeSha256'], $a['package']->treeSha256);
        $domain = $kind === PackageKind::Theme ? ThemeArtifact::prepare($first)['digest']
            : ArtifactIntegrity::moduleDigest($first, $kind === PackageKind::Module ? 2 : 1);
        self::assertSame($domain, $a['package']->treeSha256);
        if ($subtree !== null) {
            self::assertSame($ref['subtreeSha256'], ArtifactIntegrity::digest($first . '/' . $subtree));
            self::assertSame($ref['subtreeSha256'], $this->codec->wrapper($a['wrapper'])->owner->subtreeSha256);
        }

        $target = $this->target($this->projection($a));
        $extractor = new PackageExtractor();
        $result = $extractor->extract($a['path'], $target, $this->staging);
        self::assertFalse($result['existing']);
        self::assertSame($target->targetRef, $result['targetRef']);
        self::assertSame($ref['treeSha256'], ArtifactIntegrity::digest($result['path'] . '/artifact'));
        self::assertSame($a['wrapper'], file_get_contents($result['path'] . '/package.json'));
        self::assertSame($target->canonical, file_get_contents($result['path'] . '/target.json'));
        self::assertSame(0400, fileperms($result['path'] . '/package.json') & 0777);
        self::assertSame(0500, fileperms($result['path'] . '/artifact') & 0777);
        self::assertTrue($extractor->extract($b['path'], $target, $this->staging)['existing']);
        self::assertSame([], glob($this->staging . '/.attempt-*'));
    }

    public function testLongHeaderMatchesTheIndependentVector(): void
    {
        $vectors = json_decode(file_get_contents(self::fixtures() . '/stage-10/g2-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
        $path = 'artifact/' . str_repeat('a', 80) . '/' . str_repeat('b', 40);
        $raw = (new UstarHeader($path, false, 4))->encode();
        self::assertSame($vectors['longPrefix'], hash('sha256', $raw));
        self::assertSame("037670\0 ", substr($raw, 148, 8));
        self::assertSame($path, UstarHeader::read($raw)->name);
        self::assertSame(4, UstarHeader::read($raw)->bytes);

        $left = 'artifact/' . str_repeat('a', 55);
        $right = str_repeat('b', 55) . '/' . str_repeat('c', 30);
        $canonical = (new UstarHeader($left . '/' . $right, false, 4))->encode();
        $alternative = substr_replace($canonical, str_pad($right, 100, "\0"), 0, 100);
        $alternative = substr_replace($alternative, str_pad($left, 155, "\0"), 345, 155);
        $alternative = substr_replace($alternative, str_repeat(' ', 8), 148, 8);
        $alternative = substr_replace($alternative, sprintf('%06o', array_sum(unpack('C*', $alternative))) . "\0 ", 148, 8);
        $this->rejects('package_header_noncanonical', fn () => UstarHeader::read($alternative));
    }

    #[DataProvider('legacyCarriers')]
    public function testChangedLegacyTreeRefusesEvenAOneByteChange(string $fixture): void
    {
        $source = $this->area . '/legacy';
        self::copy(self::fixtures() . '/' . $fixture, $source);
        file_put_contents($source . '/components/faq/views/main.razor.php', ' ', FILE_APPEND);
        $this->rejects('package_wrapper_invalid', fn () => (new PackageBuilder())->build(
            $source,
            $this->output,
            PackageKind::Component,
            'codemonster/faq',
            'components/faq',
        ));
        self::assertSame([], glob($this->output . '/*.tar'));
    }

    /** @return iterable<array{string}> */
    public static function legacyCarriers(): iterable
    {
        yield ['modules/content-reference'];
        yield ['component-upgrades/content-reference-v2'];
    }
}
