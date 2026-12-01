<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support;

use RuntimeException;
use stdClass;

final class StrictJson
{
    /** @return ($associative is true ? array<string, mixed> : stdClass) */
    public static function read(string $path, int $limit, int $depth, bool $associative = false): array|stdClass
    {
        $json = @file_get_contents($path, length: $limit + 1);
        if ($json === false || strlen($json) > $limit) {
            throw new RuntimeException('invalid_metadata_file');
        }

        return self::decode($json, $depth, $associative);
    }

    /** @return ($associative is true ? array<string, mixed> : stdClass) */
    public static function decode(string $json, int $depth, bool $associative = false): array|stdClass
    {
        if (!str_starts_with(ltrim($json), '{')) {
            throw new RuntimeException('invalid_metadata_file');
        }
        try {
            $data = json_decode($json, $associative, $depth + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('invalid_metadata_json', previous: $error);
        }

        // JSON decoding alone silently accepts duplicate object keys.
        $stack = [];
        $length = strlen($json);
        for ($offset = 0; $offset < $length; $offset++) {
            $offset += strcspn($json, '"{}[]', $offset);
            $token = $json[$offset] ?? null;
            if ($token === '{' || $token === '[') {
                $stack[] = [];
            } elseif ($token === '}' || $token === ']') {
                array_pop($stack);
            } elseif ($token === '"') {
                $start = $offset++;
                // The native decoder has already verified that each string terminates.
                $offset += strcspn($json, '"\\', $offset);
                while ($json[$offset] === '\\') {
                    $offset += 2;
                    $offset += strcspn($json, '"\\', $offset);
                }
                $next = $offset + 1;
                $next += strspn($json, " \t\r\n", $next);
                if (($json[$next] ?? null) !== ':') {
                    continue;
                }
                $key = json_decode(substr($json, $start, $offset - $start + 1), true, flags: JSON_THROW_ON_ERROR);
                $level = array_key_last($stack);
                if (isset($stack[$level][$key])) {
                    throw new RuntimeException('duplicate_metadata_key');
                }
                $stack[$level][$key] = true;
            }
        }

        return $data;
    }
}
