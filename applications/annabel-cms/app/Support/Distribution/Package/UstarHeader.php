<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

final readonly class UstarHeader
{
    public const BLOCK = 512;
    public const ZERO = "\0";

    public function __construct(public string $name, public bool $directory, public int $bytes)
    {
    }

    public static function read(string $raw): self
    {
        if (strlen($raw) !== self::BLOCK) {
            throw new PackageError('package_header_truncated');
        }

        $type = $raw[156];
        if ($type !== '0' && $type !== '5') {
            throw new PackageError('package_entry_type');
        }
        $size = substr($raw, 124, 12);
        if (preg_match('/\A[0-7]{11}\x00\z/D', $size) !== 1) {
            throw new PackageError('package_header_noncanonical');
        }
        $name = rtrim(substr($raw, 0, 100), self::ZERO);
        $prefix = rtrim(substr($raw, 345, 155), self::ZERO);
        $header = new self($prefix === '' ? $name : $prefix . '/' . $name, $type === '5', (int) octdec(substr($size, 0, 11)));
        if ($header->encode() !== $raw) {
            throw new PackageError('package_header_noncanonical');
        }

        return $header;
    }

    public function encode(): string
    {
        if ($this->name === '' || preg_match('/\A[\x21-\x7e]+\z/D', $this->name) !== 1
            || $this->bytes < 0 || $this->bytes > 8_589_934_591 || ($this->directory && $this->bytes !== 0)
        ) {
            throw new PackageError('package_header_invalid');
        }

        $name = $this->name;
        $prefix = '';
        if (strlen($name) > 100) {
            $split = strrpos(substr($name, 0, 156), '/');
            if ($split === false || $split === 0 || strlen($name) - $split - 1 > 100 || $split === strlen($name) - 1) {
                throw new PackageError('package_header_path');
            }
            $prefix = substr($name, 0, $split);
            $name = substr($name, $split + 1);
        }

        $raw = str_pad($name, 100, self::ZERO) . self::octal($this->directory ? 0755 : 0644, 8)
            . self::octal(0, 8) . self::octal(0, 8) . self::octal($this->bytes, 12) . self::octal(946_684_800, 12)
            . str_repeat(' ', 8) . ($this->directory ? '5' : '0') . str_repeat(self::ZERO, 100)
            . "ustar\0" . '00' . str_repeat(self::ZERO, 64) . self::octal(0, 8) . self::octal(0, 8)
            . str_pad($prefix, 155, self::ZERO) . str_repeat(self::ZERO, 12);

        $checksum = sprintf('%06o', array_sum(unpack('C*', $raw))) . "\0 ";

        return substr_replace($raw, $checksum, 148, 8);
    }

    public static function padding(int $bytes): int
    {
        return (self::BLOCK - $bytes % self::BLOCK) % self::BLOCK;
    }

    private static function octal(int $value, int $width): string
    {
        return str_pad(decoct($value), $width - 1, '0', STR_PAD_LEFT) . self::ZERO;
    }
}
