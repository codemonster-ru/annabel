<?php

declare(strict_types=1);

namespace Codemonster\Razor\Internal;

/** @internal Keeps generated PHP byte-for-byte apart from metadata in the cache header. */
final class CompiledTemplate
{
    public string $php = '';

    private int $line = 2;

    /** @var array<int, array<int, bool>> Generated line => source line => exact. */
    private array $origins = [];

    public function write(string $php, ?SourceFragment $source = null, int $offset = 0, bool $exact = false): void
    {
        $this->php .= $php;

        if ($source === null) {
            $this->line += substr_count($php, "\n");

            return;
        }

        $parts = explode("\n", $php);
        foreach ($parts as $index => $part) {
            if (trim($part) !== '') {
                $leading = strlen($part) - strlen(ltrim($part));
                $line = $source->line($offset + ($exact ? $leading : 0));
                $origins = &$this->origins[$this->line + $index];
                $origins[$line] = $exact || ($origins[$line] ?? false);
                if ($exact) {
                    // A removed named slot can join nonadjacent source on a
                    // single generated line, so both ends must agree.
                    $origins[$source->line($offset + strlen(rtrim($part)) - 1)] = true;
                }
                unset($origins);
            }

            if ($exact) {
                $offset += strlen($part) + 1;
            }
        }

        $this->line += count($parts) - 1;
    }

    public function encodedMap(): string
    {
        $map = [];

        foreach ($this->origins as $generated => $origins) {
            $exact = array_filter($origins);
            $first = array_key_first($origins);
            if ($first !== null) {
                $map[$generated] = [count($exact) === 1 ? array_key_first($exact) : null, $first];
            }
        }

        return base64_encode(json_encode($map, JSON_THROW_ON_ERROR));
    }

    /** @return array{int|null, int}|null Exact source line if available, then nearest boundary. */
    public static function sourceLine(string $compiled, int $line): ?array
    {
        $handle = @fopen($compiled, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $header = fgets($handle);
        } finally {
            fclose($handle);
        }

        if ($header === false || preg_match('~/\* razor-map:([A-Za-z0-9+/=]+) \*/~', $header, $match) !== 1) {
            return null;
        }

        $decoded = base64_decode($match[1], true);
        $map = $decoded === false ? null : json_decode($decoded, true);

        $entry = is_array($map) ? ($map[$line] ?? null) : null;
        if (!is_array($entry) || !array_key_exists(0, $entry) || !is_int($entry[1] ?? null)) {
            return null;
        }

        return [is_int($entry[0]) ? $entry[0] : null, $entry[1]];
    }
}
