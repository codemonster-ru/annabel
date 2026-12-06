<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Package\PackageBuilder;
use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Package\UstarHeader;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class PackageRefusalTest extends PackageTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function invalidArchives(): iterable
    {
        yield 'magic' => ['magic', 'package_header_noncanonical'];
        yield 'version' => ['version', 'package_header_noncanonical'];
        yield 'checksum' => ['checksum', 'package_header_noncanonical'];
        yield 'numeric encoding' => ['numeric', 'package_header_noncanonical'];
        yield 'header mode' => ['mode', 'package_header_noncanonical'];
        yield 'alternative prefix' => ['prefix', 'package_header_noncanonical'];
        yield 'GNU or PAX type' => ['pax', 'package_entry_type'];
        yield 'symbolic link type' => ['symlink', 'package_entry_type'];
        yield 'hardlink type' => ['hardlink', 'package_entry_type'];
        yield 'FIFO type' => ['fifo', 'package_entry_type'];
        yield 'file padding' => ['padding', 'package_padding_invalid'];
        yield 'missing parent' => ['parent', 'package_parent_missing'];
        yield 'order' => ['order', 'package_order'];
        yield 'duplicate path' => ['duplicate', 'package_path_collision'];
        yield 'ASCII case fold' => ['case', 'package_path_collision'];
        yield 'file-directory conflict' => ['file-directory', 'package_path_collision'];
        yield 'path through regular file' => ['file-parent', 'package_parent_missing'];
        yield 'traversal' => ['traversal', 'package_path_invalid'];
        yield 'absolute' => ['absolute', 'package_path_invalid'];
        yield 'backslash' => ['backslash', 'package_path_invalid'];
        yield 'drive prefix' => ['drive', 'package_path_invalid'];
        yield 'empty segment' => ['empty', 'package_path_invalid'];
        yield 'DOS device' => ['device', 'package_path_invalid'];
        yield 'trailing dot' => ['dot', 'package_path_invalid'];
        yield 'truncated header' => ['header-eof', 'package_header_truncated'];
        yield 'truncated body' => ['body-eof', 'package_body_truncated'];
        yield 'wrong end block' => ['end', 'package_end_blocks'];
        yield 'extra zero block' => ['trailing', 'package_trailing_bytes'];
        yield 'oversized wrapper' => ['wrapper-limit', 'package_wrapper_limit'];
        yield 'wrong wrapper' => ['wrapper', 'package_wrapper_mismatch'];
        yield 'compressed stream' => ['gzip', 'package_entry_type'];
        yield 'nested archive with declared source suffix' => ['nested', 'package_nested_archive'];
        yield 'unexpected author layout' => ['unexpected', 'package_unexpected_entry'];
        yield 'literal environment file' => ['environment', 'package_path_invalid'];
        yield 'forbidden private credential suffix' => ['credential', 'package_path_forbidden'];
    }

    #[DataProvider('invalidArchives')]
    public function testMalformedArchivesNeverPublish(string $case, string $failure): void
    {
        $minimal = $this->minimal();
        $raw = file_get_contents($minimal['path']);
        $wrapper = $minimal['wrapper'];
        $module = self::member('artifact/module.json', file_get_contents(self::fixtures() . '/modules-v2/minimal/module.json'));
        $src = self::member('artifact/src', null);
        $empty = self::member('artifact/src/.gitkeep', '');
        $before = $this->area . '/outside-refusal-fixture';
        file_put_contents($before, 'unrelated bytes');
        $direct = 'artifact/src/';
        $archive = match ($case) {
            'magic' => substr_replace($raw, 'X', 257, 1),
            'version' => substr_replace($raw, 'X', 263, 1),
            'checksum' => substr_replace($raw, 'X', 148, 1),
            'numeric' => substr_replace($raw, ' ', 124, 1),
            'mode' => self::rewriteFirstHeader($raw, 100, "0000777\0"),
            'prefix' => self::rewriteFirstHeader(self::rewriteFirstHeader($raw, 0, str_pad('json', 100, "\0")), 345, str_pad('package.', 155, "\0")),
            'pax' => substr_replace($raw, 'x', 1536 + 156, 1),
            'symlink' => substr_replace($raw, '2', 1536 + 156, 1),
            'hardlink' => substr_replace($raw, '1', 1536 + 156, 1),
            'fifo' => substr_replace($raw, '6', 1536 + 156, 1),
            'padding' => substr_replace($raw, 'X', 1023, 1),
            'parent' => self::archive($wrapper, [$module, $empty]),
            'order' => self::archive($wrapper, [$src, $empty, $module]),
            'duplicate' => self::archive($wrapper, [$module, $src, $empty, $empty]),
            'case' => self::archive($wrapper, [$module, $src, self::member($direct . 'Name.php', ''), self::member($direct . 'name.php', '')]),
            'file-directory' => self::archive($wrapper, [$module, $src, self::member($direct . 'item', null), self::member($direct . 'item', '')]),
            'file-parent' => self::archive($wrapper, [$module, $src, self::member($direct . 'item', ''), self::member($direct . 'item/file.php', '')]),
            'traversal' => self::archive($wrapper, [$module, $src, self::member('artifact/../outside-refusal-fixture', 'different bytes')]),
            'absolute' => self::archive($wrapper, [$module, $src, self::member('/' . basename($before), '')]),
            'backslash' => self::archive($wrapper, [$module, $src, self::member($direct . 'dir\\name.php', '')]),
            'drive' => self::archive($wrapper, [$module, $src, self::member('artifact/C:/file.php', '')]),
            'empty' => self::archive($wrapper, [$module, $src, self::member($direct . '/name.php', '')]),
            'device' => self::archive($wrapper, [$module, $src, self::member($direct . 'CoM4.notes.php', '')]),
            'dot' => self::archive($wrapper, [$module, $src, self::member($direct . 'name.php.', '')]),
            'header-eof' => substr($raw, 0, -1024),
            'body-eof' => self::member('package.json', $wrapper) . self::member('artifact', null)
                . (new UstarHeader('artifact/module.json', false, 1024))->encode() . str_repeat('x', 512),
            'end' => substr_replace($raw, 'X', -512, 1),
            'trailing' => $raw . str_repeat("\0", 512),
            'wrapper-limit' => self::archive(str_repeat('x', 65537), [$module]),
            'wrapper' => self::archive(str_replace('codemonster/minimal', 'codemonster/another', $wrapper), [$module, $src, $empty]),
            'gzip' => str_pad(gzencode($raw), 2048, "\0"),
            'nested' => self::archive($wrapper, [$module, $src, $empty, self::member($direct . 'nested.php', $raw)]),
            'unexpected' => self::archive($wrapper, [$module, $src, $empty, self::member($direct . 'admin.js', 'console.log("fixture");')]),
            'environment' => self::archive($wrapper, [self::member('artifact/.env', 'FIXTURE=1'), $module, $src, $empty]),
            'credential' => self::archive($wrapper, [$module, $src, $empty, self::member($direct . 'deploy.key', 'fixture')]),
            default => self::fail('Unknown archive fixture ' . $case),
        };

        $this->rejects($failure, fn () => $this->extractBytes($archive, $this->projection($minimal)));
        $this->noCandidate();
        self::assertSame('unrelated bytes', file_get_contents($before));
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongProjections(): iterable
    {
        yield 'tree' => ['tree', 'package_tree_digest'];
        yield 'identity' => ['id', 'package_manifest_identity'];
        yield 'compatibility' => ['compatibility', 'package_manifest_projection'];
        yield 'requires' => ['requires', 'package_manifest_projection'];
    }

    #[DataProvider('wrongProjections')]
    public function testExactTreeIdentityAndProjection(string $case, string $code): void
    {
        $built = $this->minimal();
        $projection = $this->projection($built);
        $wrapper = $this->codec->wrapper($built['wrapper']);
        switch ($case) {
            case 'tree':
                $projection->package->treeSha256 = $wrapper->treeSha256 = str_repeat('a', 64);
                break;
            case 'id':
                $projection->extension->id = $wrapper->extension->id = 'example/another';
                break;
            case 'compatibility':
                $projection->compatibility->module->cms = '>=1.2.0 <2.0.0';
                break;
            case 'requires':
                $projection->requires->modules->Pages = '*';
                break;
        }
        $bytes = self::member('package.json', $this->codec->encode($wrapper)) . substr(file_get_contents($built['path']), 1024);
        $this->rejects($code, fn () => $this->extractBytes($bytes, $projection));
        $this->noCandidate();
    }

    public function testComponentOwnerAndSubtreeAreIndependentPins(): void
    {
        $tree = $this->area . '/modern';
        self::copy(self::fixtures() . '/modules/content-reference', $tree);
        $manifest = json_decode(file_get_contents(self::fixtures() . '/modules-v2/minimal/module.json'), flags: JSON_THROW_ON_ERROR);
        $manifest->id = 'example/content-reference';
        $manifest->namespace = 'AnnabelExtension\\Example\\ContentReference';
        file_put_contents($tree . '/module.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $built = (new PackageBuilder())->build($tree, $this->output, PackageKind::Component, 'codemonster/faq', 'components/faq');
        $canonical = file_get_contents($built['path']);
        $length = strlen($built['wrapper']);
        $afterWrapper = UstarHeader::BLOCK + $length + UstarHeader::padding($length);
        foreach (['subtreeSha256' => str_repeat('b', 64), 'id' => 'example/other-owner'] as $field => $value) {
            $wrapper = $this->codec->wrapper($built['wrapper']);
            $projection = $this->projection($built);
            $projection->owner->$field = $wrapper->owner->$field = $value;
            $bytes = self::member('package.json', $this->codec->encode($wrapper)) . substr($canonical, $afterWrapper);
            $code = $field === 'id' ? 'package_manifest_identity' : 'package_subtree_digest';
            $this->rejects($code, fn () => $this->extractBytes($bytes, $projection));
            $this->noCandidate();
        }
    }

    public function testArchiveLengthAndDigestAreCheckedBeforeExtraction(): void
    {
        $built = $this->minimal();
        $projection = $this->projection($built);
        $target = $this->target($projection);
        $bad = $this->area . '/wrong-bytes.tar';
        $raw = file_get_contents($built['path']);
        file_put_contents($bad, substr($raw, 0, -43));
        $extractor = new PackageExtractor();
        $this->rejects('package_archive_length', fn () => $extractor->extract($bad, $target, $this->staging));
        file_put_contents($bad, substr_replace($raw, 'X', 0, 1));
        $this->rejects('package_archive_digest', fn () => $extractor->extract($bad, $target, $this->staging));
        $this->rejects('package_target_ref', fn () => new PackageTarget($target->canonical, str_repeat('0', 64)));
        $this->noCandidate();
    }

    private static function rewriteFirstHeader(string $archive, int $offset, string $value): string
    {
        $block = substr_replace(substr($archive, 0, 512), $value, $offset, strlen($value));
        $block = substr_replace($block, str_repeat(' ', 8), 148, 8);
        $block = substr_replace($block, sprintf('%06o', array_sum(unpack('C*', $block))) . "\0 ", 148, 8);

        return $block . substr($archive, 512);
    }
}
