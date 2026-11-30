<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use stdClass;

final class ThemeMetadata
{
    public const SYSTEM = 'annabel/system';
    public const API = 1;
    public const UI = '2.0.0';
    public const SEGMENT = '[a-z][a-z0-9]*(?:-[a-z0-9]+)*';

    public static function segment(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 32 && preg_match('~\A' . self::SEGMENT . '\z~D', $value) === 1;
    }

    public static function id(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $segments = explode('/', $value);

        return count($segments) === 2 && self::segment($segments[0]) && self::segment($segments[1]);
    }

    public static function version(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}\z/D', $value) === 1;
    }

    public static function path(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 240
            && preg_match('~\A[A-Za-z0-9][A-Za-z0-9_.-]*(?:/[A-Za-z0-9][A-Za-z0-9_.-]*)*\z~D', $value) === 1;
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, mixed>
     */
    public static function object(mixed $value, array $required = [], array $optional = []): array
    {
        if (!$value instanceof stdClass) {
            throw new ThemeFailure('theme_metadata_object_required');
        }
        $fields = get_object_vars($value);
        if (array_diff($required, array_keys($fields)) || array_diff(array_keys($fields), [...$required, ...$optional])) {
            throw new ThemeFailure('theme_metadata_fields_invalid');
        }

        return $fields;
    }

    public static function text(mixed $value, int $length, bool $multiline = false, bool $required = true): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > $length
            || preg_match('/[\p{Cc}\p{Cf}]/u', $multiline ? str_replace("\n", '', $value) : $value)
            || ($required && trim($value) === '')
        ) {
            throw new ThemeFailure('theme_metadata_text_invalid');
        }

        return trim($value);
    }

    public static function locale(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 20 && preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/D', $value) === 1
            ? strtolower($value) : null;
    }
}
