<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

final class ReferenceProfile
{
    public const MAX_INTEGER = 9_007_199_254_740_991;

    public const FUTURE_SKEW = 300;

    public const ACTIVATION_AUTHORIZATION_SECONDS = 86_400;

    public const DOWNLOAD_AUTHORIZATION_SECONDS = 900;

    public const ROOT_STEPS = 32;

    public const ROOT_KEYS = 16;

    public const ROOT_SIGNATURES = 6;

    public const CATALOGUE_RECORDS = 1000;

    public const JSON_DEPTH = 32;

    public const STRING_BYTES = 512;

    public const WRAPPER_BYTES = 65_536;

    public const WRAPPER_DEPTH = 16;

    public const WRAPPER_NODES = 2048;

    public const RESPONSE_FRAME_BYTES = 53_248;

    public const MODULE_DEPENDENCIES = 64;

    public const CAPABILITIES = 8;

    public const RESOURCE_REFS = 16;

    public static function requirePlatform(): void
    {
        if (PHP_INT_SIZE !== 8 || !extension_loaded('hash') || !extension_loaded('mbstring')
            || !extension_loaded('sodium') || !function_exists('sodium_crypto_sign_verify_detached')
        ) {
            throw new ProtocolError('protocol_platform_unavailable');
        }
    }
}
