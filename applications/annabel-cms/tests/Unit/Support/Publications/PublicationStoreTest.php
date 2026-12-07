<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Publications;

use Codemonster\Cms\Support\Publications\PublicationStore;
use Codemonster\Cms\Support\Publications\PublicationValidation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicationStoreTest extends TestCase
{
    public function testAcceptsEquivalentJsonAndFormMetadata(): void
    {
        $store = new PublicationStore();
        $cover = str_repeat('a', 32);
        $input = ['kind' => 'news', 'excerpt' => ' Анонс ', 'author' => ' Автор ', 'cover_media_id' => $cover, 'category_ids' => [9, '4', 9]];
        $expected = ['kind' => 'news', 'excerpt' => 'Анонс', 'author' => 'Автор', 'cover_media_id' => $cover, 'category_ids' => [4, 9]];

        self::assertSame($expected, $store->decode($input));
        self::assertSame($expected, $store->decode(json_encode($input, JSON_THROW_ON_ERROR)));
        self::assertNull($store->decode('null'));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidMetadata(): iterable
    {
        yield 'malformed object' => ['{', 'publication.kind'];
        yield 'unknown kind' => [['kind' => 'video'], 'publication.kind'];
        yield 'unknown input field' => [['kind' => 'news', 'owner_id' => 1], 'publication.kind'];
        yield 'oversized excerpt' => [['kind' => 'news', 'excerpt' => str_repeat('Ж', 501)], 'publication.excerpt'];
        yield 'control character in byline' => [['kind' => 'news', 'author' => "Author\0"], 'publication.author'];
        yield 'non-media identifier' => [['kind' => 'news', 'cover_media_id' => 'cover.png'], 'publication.cover_media_id'];
        yield 'invalid category id' => [['kind' => 'news', 'category_ids' => [0]], 'publication.category_ids'];
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsInvalidMetadataAtTheCorrectField(mixed $input, string $field): void
    {
        try {
            (new PublicationStore())->decode($input);
            self::fail('Invalid publication input was accepted.');
        } catch (PublicationValidation $error) {
            self::assertSame($field, $error->field);
        }
    }
}
