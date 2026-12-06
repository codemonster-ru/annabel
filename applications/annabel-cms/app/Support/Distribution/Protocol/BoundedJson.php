<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use JsonException;

/** Lexical validation before allocating the decoded document or invoking JCS. */
final class BoundedJson
{
    private int $offset = 0;

    private int $nodes = 0;

    private function __construct(
        private readonly string $bytes,
        private readonly int $depthLimit,
        private readonly int $nodeLimit,
    ) {
    }

    public static function validate(string $bytes, int $byteLimit, int $depthLimit, int $nodeLimit): void
    {
        if (strlen($bytes) > $byteLimit) {
            throw new ProtocolError('json_byte_limit');
        }
        if ($bytes === '' || str_starts_with($bytes, "\xef\xbb\xbf") || preg_match('//u', $bytes) !== 1) {
            throw new ProtocolError('invalid_json_encoding');
        }

        $scanner = new self($bytes, $depthLimit, $nodeLimit);
        $scanner->value(0);
        if ($scanner->peek() !== null) {
            throw new ProtocolError('invalid_json_grammar');
        }
    }

    private function value(int $depth): void
    {
        $this->countNode();
        match ($this->peek()) {
            '{' => $this->object($depth + 1),
            '[' => $this->list($depth + 1),
            '"' => $this->string(),
            't' => $this->literal('true'),
            'f' => $this->literal('false'),
            'n' => $this->literal('null'),
            default => $this->integer(),
        };
    }

    private function object(int $depth): void
    {
        $this->enter($depth);
        if ($this->peek() === '}') {
            ++$this->offset;

            return;
        }

        $keys = [];
        do {
            if ($this->peek() !== '"') {
                throw new ProtocolError('invalid_json_grammar');
            }

            $this->countNode();
            // The prefix prevents PHP from converting numeric-looking keys to ints.
            $key = ':' . $this->string();
            if (isset($keys[$key])) {
                throw new ProtocolError('duplicate_json_key');
            }

            $keys[$key] = true;
            if ($this->peek() !== ':') {
                throw new ProtocolError('invalid_json_grammar');
            }
            ++$this->offset;
            $this->value($depth);
        } while ($this->another('}'));
    }

    private function list(int $depth): void
    {
        $this->enter($depth);
        if ($this->peek() === ']') {
            ++$this->offset;

            return;
        }

        do {
            $this->value($depth);
        } while ($this->another(']'));
    }

    private function enter(int $depth): void
    {
        if ($depth > $this->depthLimit) {
            throw new ProtocolError('json_depth_limit');
        }
        ++$this->offset;
    }

    private function another(string $closer): bool
    {
        $next = $this->peek();
        if ($next !== $closer && $next !== ',') {
            throw new ProtocolError('invalid_json_grammar');
        }

        ++$this->offset;

        return $next === ',';
    }

    private function string(): string
    {
        $start = $this->offset++;
        // A decoded byte can consume at most six bytes in a JSON string literal.
        $limit = min(strlen($this->bytes), $start + 2 + 6 * ReferenceProfile::STRING_BYTES);
        while ($this->offset < $limit) {
            $this->offset += strcspn($this->bytes, "\"\\", $this->offset, $limit - $this->offset);
            if ($this->offset === $limit) {
                break;
            }
            if ($this->bytes[$this->offset++] === '"') {
                try {
                    $value = json_decode(substr($this->bytes, $start, $this->offset - $start), flags: JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new ProtocolError('invalid_json_string');
                }

                if (!is_string($value) || strlen($value) > ReferenceProfile::STRING_BYTES) {
                    throw new ProtocolError('json_string_limit');
                }

                return $value;
            }

            // Skip the escaped byte. JSON decoding of this one token checks the escape.
            ++$this->offset;
        }

        throw new ProtocolError($limit < strlen($this->bytes) ? 'json_string_limit' : 'invalid_json_string');
    }

    private function integer(): void
    {
        $length = strspn($this->bytes, '0123456789', $this->offset);
        if ($length === 0 || $length > 16 || ($length > 1 && $this->bytes[$this->offset] === '0')) {
            throw new ProtocolError('invalid_json_integer');
        }

        $lexeme = substr($this->bytes, $this->offset, $length);
        if ($length === 16 && strcmp($lexeme, '9007199254740991') > 0) {
            throw new ProtocolError('invalid_json_integer');
        }

        $this->offset += $length;
        if (str_contains('.eE', $this->bytes[$this->offset] ?? "\0")) {
            throw new ProtocolError('invalid_json_integer');
        }
    }

    private function literal(string $literal): void
    {
        if (substr_compare($this->bytes, $literal, $this->offset, strlen($literal)) !== 0) {
            throw new ProtocolError('invalid_json_grammar');
        }

        $this->offset += strlen($literal);
    }

    private function peek(): ?string
    {
        $this->offset += strspn($this->bytes, " \t\r\n", $this->offset);

        return $this->bytes[$this->offset] ?? null;
    }

    private function countNode(): void
    {
        if (++$this->nodes > $this->nodeLimit) {
            throw new ProtocolError('json_node_limit');
        }
    }
}
