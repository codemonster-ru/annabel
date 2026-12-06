<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/** Internal validation primitives shared by the closed wire schemas. */
final class Wire
{
    public const VERSION = '(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})\.(?:0|[1-9][0-9]{0,8})';

    public const SEGMENT = '[a-z][a-z0-9]*(?:-[a-z0-9]+)*';

    /** @param list<string> $fields */
    public static function object(mixed $value, array $fields): stdClass
    {
        if (!$value instanceof stdClass || count(get_object_vars($value)) !== count($fields)) {
            throw new ProtocolError('invalid_document_shape');
        }

        foreach ($fields as $field) {
            if (!property_exists($value, $field)) {
                throw new ProtocolError('invalid_document_shape');
            }
        }

        return $value;
    }

    /** @return list<mixed> */
    public static function list(mixed $value, int $min, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
            throw new ProtocolError('invalid_document_list');
        }

        return $value;
    }

    public static function integer(mixed $value, int $min = 1, int $max = ReferenceProfile::MAX_INTEGER): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ProtocolError('invalid_document_integer');
        }

        return $value;
    }

    public static function pattern(mixed $value, string $pattern, int $max = ReferenceProfile::STRING_BYTES): string
    {
        if (!is_string($value) || strlen($value) > $max || preg_match('~\A(?:' . $pattern . ')\z~D', $value) !== 1) {
            throw new ProtocolError('invalid_document_string');
        }

        return $value;
    }

    public static function segment(mixed $value): string
    {
        return self::pattern($value, self::SEGMENT, 32);
    }

    public static function product(mixed $value): string
    {
        $product = self::pattern($value, self::SEGMENT . '/' . self::SEGMENT, 65);
        foreach (explode('/', $product) as $segment) {
            self::segment($segment);
        }

        return $product;
    }

    public static function digest(mixed $value): string
    {
        return self::pattern($value, '[a-f0-9]{64}', 64);
    }

    public static function identity(mixed $value): string
    {
        return self::pattern($value, '[a-f0-9]{32}', 32);
    }

    public static function utc(mixed $value): int
    {
        $text = self::pattern($value, '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z', 20);
        $format = 'Y-m-d\TH:i:s\Z';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $text, new DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $text || str_starts_with($text, '0000')) {
            throw new ProtocolError('invalid_document_time');
        }

        return $date->getTimestamp();
    }

    public static function base64(mixed $value, int $bytes): string
    {
        $length = intdiv($bytes * 8 + 5, 6);
        $text = self::pattern($value, '[A-Za-z0-9_-]{' . $length . '}', $length);
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);
        if ($decoded === false || strlen($decoded) !== $bytes || self::encode64($decoded) !== $text) {
            throw new ProtocolError('invalid_document_base64');
        }

        return $decoded;
    }

    public static function encode64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return array{sha256: string, bytes: int} */
    public static function ref(mixed $value, int $limit): array
    {
        return self::reference(self::object($value, ['bytes', 'sha256']), $limit);
    }

    /** @return array{sha256: string, bytes: int} */
    public static function reference(stdClass $value, int $limit): array
    {
        return ['sha256' => self::digest($value->sha256), 'bytes' => self::integer($value->bytes, 1, $limit)];
    }

    /** @param list<mixed> $values */
    public static function includes(mixed $value, array $values): void
    {
        if (!in_array($value, $values, true)) {
            throw new ProtocolError('invalid_document_value');
        }
    }

    /** @param list<string> $values */
    public static function ordered(array $values): void
    {
        $previous = null;
        foreach ($values as $value) {
            if ($previous !== null && strcmp($previous, $value) >= 0) {
                throw new ProtocolError('invalid_document_order');
            }

            $previous = $value;
        }
    }
}
