<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Package;

enum PackageKind: string
{
    case Module = 'module';
    case Theme = 'theme';
    case Component = 'component';

    public const FORMAT = 'annabel-extension-ustar/1';
    public const MEDIA_TYPE = 'application/x-tar';
    public const CHUNK_BYTES = 65_536;
    public const TEMP_BYTES = 150_994_944;
    public const METADATA_BYTES = 16_777_216;
    public const SUBTREE_ENTRIES = 128;
    public const SUBTREE_LEVELS = 8;
    public const SUBTREE_BYTES = 2_097_152;

    public function archiveBytes(): int
    {
        return $this === self::Theme ? 68_224_000 : 17_368_576;
    }

    public function entries(): int
    {
        return $this === self::Theme ? 1024 : 512;
    }

    public function payloadBytes(): int
    {
        return $this === self::Theme ? 67_108_864 : 16_777_216;
    }
}
