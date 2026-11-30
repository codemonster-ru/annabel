<?php

declare(strict_types=1);

namespace Codemonster\Razor\Internal;

/** @internal An unchanged slice, or a concatenation of slices, of an authored template. */
final readonly class SourceFragment
{
    /** @var list<int> */
    private array $newlines;

    /** @param list<array{int, int}> $origins Local byte offset and corresponding parent byte offset. */
    public function __construct(
        public string $text,
        private int $firstLine = 1,
        private ?self $parent = null,
        private array $origins = [],
    ) {
        $newlines = [];
        if ($parent === null) {
            for ($search = 0; ($newline = strpos($text, "\n", $search)) !== false; $search = $newline + 1) {
                $newlines[] = $newline;
            }
        }
        $this->newlines = $newlines;
    }

    public function line(int $offset): int
    {
        if ($this->parent === null) {
            $first = 0;
            $end = count($this->newlines);
            while ($first < $end) {
                $middle = intdiv($first + $end, 2);
                if ($this->newlines[$middle] < $offset) {
                    $first = $middle + 1;
                } else {
                    $end = $middle;
                }
            }

            return $this->firstLine + $first;
        }

        for ($index = count($this->origins) - 1; $index >= 0; $index--) {
            [$local, $origin] = $this->origins[$index];
            if ($offset >= $local) {
                return $this->parent->line($origin + $offset - $local);
            }
        }

        return $this->parent->line(0);
    }

    public function slice(int $start, ?int $length = null): self
    {
        return new self(substr($this->text, $start, $length), parent: $this, origins: [[0, $start]]);
    }

    /** @param list<array{int, int}> $ranges Byte offset and length. */
    public function select(array $ranges): self
    {
        $text = '';
        $origins = [];

        foreach ($ranges as [$offset, $length]) {
            if ($length > 0) {
                $origins[] = [strlen($text), $offset];
                $text .= substr($this->text, $offset, $length);
            }
        }

        return new self($text, parent: $this, origins: $origins);
    }
}
