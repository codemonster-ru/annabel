<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Accredify\JsonCanonicalize\JCS;
use Codemonster\Cms\Support\Distribution\Protocol\BoundedJson;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\Envelope;
use Codemonster\Cms\Support\Distribution\Protocol\OfflineRequest;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use PHPUnit\Framework\Attributes\DataProvider;

final class CanonicalWireTest extends ProtocolTestCase
{
    public function testRfc8785SortingSupplementaryKeysAndObjectSemantics(): void
    {
        $in = '{"\ufb33":1,"\u20ac":2,"\u0061":3,"\ud83d\ude00":4,"\u0080":5,"\u000d":6,"1":{},"0":[]}';
        $expected = '{"\r":6,"0":[],"1":{},"a":3,"' . "\u{80}" . '":5,"€":2,"😀":4,"דּ":1}';
        BoundedJson::validate($in, 4096, 32, 4096);
        self::assertSame($expected, (new JCS())->canonicalize($in));
        $decoded = json_decode($expected, false, 32, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $decoded->{'1'});
        self::assertSame([], $decoded->{'0'});
        self::assertSame($expected, $this->codec->encode($decoded));

        $exactString = '{"s":"' . str_repeat('é', intdiv(ReferenceProfile::STRING_BYTES, 2)) . '"}';
        BoundedJson::validate($exactString, 1024, 16, 8);
        self::assertSame($exactString, (new JCS())->canonicalize($exactString));
    }

    public function testRfc8785NumberVectorAtLibraryBoundary(): void
    {
        // Wire preflight remains stricter than the generalized RFC serializer.
        $source = '[333333333.33333329,1E30,4.50,2e-3,0.000000000000000000000000001]';
        self::assertSame('[333333333.3333333,1e+30,4.5,0.002,1e-27]', (new JCS())->canonicalize($source));
        BoundedJson::validate('{"v":9007199254740991}', 512, 32, 8);
        self::assertSame(ReferenceProfile::MAX_INTEGER, json_decode('{"v":9007199254740991}', false, 2, JSON_THROW_ON_ERROR)->v);
    }

    #[DataProvider('badJson')]
    public function testBoundedJsonRejections(string $bytes, string $code): void
    {
        $this->refused($code, static fn () => BoundedJson::validate($bytes, 20_000, 32, 4096));
    }

    /** @return array<string, array{string, string}> */
    public static function badJson(): array
    {
        return [
            'bom' => ["\xef\xbb\xbf{}", 'invalid_json_encoding'],
            'bad utf8' => ["{\"a\":\"\xff\"}", 'invalid_json_encoding'],
            'decoded alias' => ['{"1":{},"\u0031":[]}', 'duplicate_json_key'],
            'supplementary alias' => ['{"😀":1,"\ud83d\ude00":2}', 'duplicate_json_key'],
            'nested duplicate' => ['{"a":[{"a":1,"a":2}]}', 'duplicate_json_key'],
            'overflow' => ['{"x":9007199254740992}', 'invalid_json_integer'],
            'long integer' => ['{"x":10000000000000000}', 'invalid_json_integer'],
            'leading zero' => ['{"x":01}', 'invalid_json_integer'],
            'fraction' => ['{"x":1.0}', 'invalid_json_integer'],
            'exponent' => ['{"x":1e0}', 'invalid_json_integer'],
            'negative' => ['{"x":-1}', 'invalid_json_integer'],
            'negative zero' => ['{"x":-0}', 'invalid_json_integer'],
            'explicit plus' => ['{"x":+1}', 'invalid_json_integer'],
            'surrogate' => ['{"x":"\ud800"}', 'invalid_json_string'],
            'low surrogate' => ['{"x":"\udc00"}', 'invalid_json_string'],
            'bad escape' => ['{"x":"\q"}', 'invalid_json_string'],
            'control' => ["{\"x\":\"\x01\"}", 'invalid_json_string'],
            'trailing' => ['{}{}', 'invalid_json_grammar'],
            'trailing comma' => ['[0,]', 'invalid_json_integer'],
            'unquoted key' => ['{x:0}', 'invalid_json_grammar'],
            'mixed container' => ['{[]}', 'invalid_json_grammar'],
            'missing colon' => ['{"x" 1}', 'invalid_json_grammar'],
            'space only' => [' ', 'invalid_json_integer'],
            'long string' => ['{"x":"' . str_repeat('a', 513) . '"}', 'json_string_limit'],
            'unicode byte string' => ['{"x":"' . str_repeat('é', 257) . '"}', 'json_string_limit'],
        ];
    }

    #[DataProvider('limits')]
    public function testExactlyAtAndOneOverLimits(int $bytes, int $depth, int $nodes): void
    {
        $exactBytes = '{}' . str_repeat(' ', $bytes - 2);
        BoundedJson::validate($exactBytes, $bytes, $depth, $nodes);
        $this->refused('json_byte_limit', static fn () => BoundedJson::validate($exactBytes . ' ', $bytes, $depth, $nodes));

        $tree = str_repeat('[', $depth) . '0' . str_repeat(']', $depth);
        BoundedJson::validate($tree, $bytes, $depth, $nodes);
        $this->refused('json_depth_limit', static fn () => BoundedJson::validate('[' . $tree . ']', $bytes, $depth, $nodes));

        // Root object, property name and array are nodes as well as each value.
        $items = '{"x":[' . str_repeat('0,', $nodes - 4) . '0]}';
        BoundedJson::validate($items, $bytes, $depth, $nodes);
        $extra = substr($items, 0, -2) . ',0]}';
        $this->refused('json_node_limit', static fn () => BoundedJson::validate($extra, $bytes, $depth, $nodes));
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function limits(): iterable
    {
        foreach ([DocumentType::Catalogue, DocumentType::DistributionRoot, DocumentType::Freshness, DocumentType::Grant] as $type) {
            yield $type->value => [$type->bytes(), ReferenceProfile::JSON_DEPTH, $type->nodes()];
        }
        yield 'wrapper' => [ReferenceProfile::WRAPPER_BYTES, ReferenceProfile::WRAPPER_DEPTH, ReferenceProfile::WRAPPER_NODES];
    }

    public function testExactRequestVectorAndIndependentRfc8032Signature(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3) . '/fixtures/stage-10/license-request-vector.json');
        self::assertSame(653, strlen($raw));
        $request = (new OfflineRequest($this->codec, $this->scope))->verify($raw, $this->start->getTimestamp());
        self::assertSame('5b187c4cdec97f5168cfb2fe390c0f2a005840aede50366b2af57a234f8321ed', $request->sha256);
        self::assertSame('21fe31dfa154a261626bf854046fd2271b7bed4b6abe45aa58877ef47f9721b9', array_key_first($request->signatures));
        self::assertSame('ac0b9e255284828279866deb809d3f75b7702b823f96beb769affeb1ee57a6d8', hash('sha256', $request->payload));
        self::assertSame('34154c97b3616042010980f2ed79c4ce2d6103c82615471598ea155072dcdf3c', hash('sha256', Envelope::CONTEXT . $request->payload));

        $pair = sodium_crypto_sign_seed_keypair(hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60'));
        $secret = sodium_crypto_sign_secretkey($pair);
        self::assertSame(
            'e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e06522490155'
            . '5fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b',
            bin2hex(sodium_crypto_sign_detached('', $secret)),
        );
        self::assertSame(array_values($request->signatures)[0], sodium_crypto_sign_detached(Envelope::CONTEXT . $request->payload, $secret));
        sodium_memzero($secret);
        sodium_memzero($pair);

        $this->refused('noncanonical_json', fn () => $this->codec->decode($raw . "\n", DocumentType::Request));
        $issuedWrongType = str_replace('"license-request"', '"license-status"', $raw);
        $this->refused('invalid_document_type', fn () => $this->codec->decode($issuedWrongType, DocumentType::Request));
        $alternativeKey = $this->codec->encode((object) [
            'signatures' => [(object) ['kid' => array_key_first($request->signatures), 'sig' => Wire::encode64(str_repeat("\0", 64))]],
            'signed' => $request->signed,
        ]);
        $this->refused(
            'invalid_request_signature',
            fn () => (new OfflineRequest($this->codec, $this->scope))->verify($alternativeKey, $this->start->getTimestamp()),
        );
    }

    public function testUnknownFieldsAndNonCanonicalBase64(): void
    {
        $document = json_decode($this->catalogue([], 1), false, 32, JSON_THROW_ON_ERROR);
        $document->signed->unexpected = null;
        $this->refused('invalid_document_shape', fn () => $this->codec->decode($this->codec->encode($document), DocumentType::Catalogue));
        unset($document->signed->unexpected);
        $document->signed->format = 2;
        $this->refused('invalid_document_type', fn () => $this->codec->decode($this->codec->encode($document), DocumentType::Catalogue));
        $this->refused('invalid_document_base64', static fn () => Wire::base64(str_repeat('A', 42) . 'B', 32));
        $this->refused('invalid_document_string', static fn () => Wire::base64(str_repeat('A', 43) . '=', 32));
    }

    public function testClosedPackageWrappersForBothApprovedReferenceCarriers(): void
    {
        $pins = [
            ['1.0.0', 1, 'dfa8b0bc265a2b5509e31cbf9822a18756e3506e4f84ba6beebe87e6ffce813c',
                '59b4b9c02872ee8421ce11cec4b6c072ca8ed50df4f9b3295cfc773cab8624d7'],
            ['1.1.0', 2, '94406c260e8442255284afb2b2f5254cbd379ddb9ce35cbf47d25150fc610e49',
                '7b67482904e4b4ce6a1d3d41db1dbf5f0c80878885b571f01f5b755bc6a9f00e'],
        ];
        foreach ($pins as [$version, $schema, $tree, $subtree]) {
            $wrapper = (object) [
                'format' => 1, 'productId' => 'codemonster/faq', 'treeSha256' => $tree,
                'extension' => (object) [
                    'kind' => 'component', 'id' => 'example/faq', 'version' => $version,
                    'authorApi' => 1, 'manifestSchema' => 1, 'dataSchema' => $schema,
                ],
                'owner' => (object) [
                    'id' => 'example/content-reference', 'version' => $version, 'manifestSchema' => 1,
                    'treeSha256' => $tree, 'subtreePath' => 'components/faq', 'subtreeSha256' => $subtree,
                ],
            ];
            self::assertSame($subtree, $this->codec->wrapper($this->codec->encode($wrapper))->owner->subtreeSha256);
            $wrapper->owner->subtreeSha256 = str_repeat('0', 64);
            $this->refused('legacy_carrier_not_allowed', fn () => $this->codec->wrapper($this->codec->encode($wrapper)));
        }
    }

    public function testRootRoleAndCounterBoundsAreAppliedAfterByteValidation(): void
    {
        $type = DocumentType::DistributionRoot;
        $valid = $this->root(false);
        $root = json_decode($valid, false, 32, JSON_THROW_ON_ERROR);
        $root->signed->keys = array_fill(0, ReferenceProfile::ROOT_KEYS + 1, $root->signed->keys[0]);
        $this->refused('invalid_document_list', fn () => $this->codec->decode($this->codec->encode($root), $type));
        $root = json_decode($valid, false, 32, JSON_THROW_ON_ERROR);
        $root->signatures = array_fill(0, ReferenceProfile::ROOT_SIGNATURES + 1, $root->signatures[0]);
        $this->refused('invalid_document_list', fn () => $this->codec->decode($this->codec->encode($root), $type));
        $root = json_decode($valid, false, 32, JSON_THROW_ON_ERROR);
        $root->signed->rootVersion = 0;
        $this->refused('invalid_document_integer', fn () => $this->codec->decode($this->codec->encode($root), $type));
        $root = json_decode($valid, false, 32, JSON_THROW_ON_ERROR);
        $root->signed->roles->root->threshold = 0;
        $this->refused('invalid_document_value', fn () => $this->codec->decode($this->codec->encode($root), $type));
    }
}
