<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Codemonster\Cms\Support\Installation\PrivateFile;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Env\Env;

class EnvironmentFile
{
    public function __construct(private string $path)
    {
    }

    /** @param array<string, string> $values */
    public function write(#[\SensitiveParameter] array $values): void
    {
        if (is_link($this->path) || (file_exists($this->path) && !is_file($this->path))) {
            throw new SetupFailure('configuration_unwritable', 503);
        }
        $contents = is_file($this->path) ? @file_get_contents($this->path, false, null, 0, 65537) : '';
        if (!is_string($contents) || strlen($contents) > 65536) {
            throw new SetupFailure('configuration_unwritable', 503);
        }
        $temporary = dirname($this->path) . '/.env-setup-' . bin2hex(random_bytes(16));
        try {
            PrivateFile::replace($temporary, $contents);
            $placeholder = bin2hex(random_bytes(32));
            $staged = array_replace($values, ['DB_PASSWORD' => $placeholder]);
            Env::write($temporary, $staged, false);
            $candidate = file_get_contents($temporary);
            if ($candidate === false) {
                throw new SetupFailure('configuration_unwritable', 503);
            }
            // The published dotenv writer does not escape interpolation in passwords.
            $password = strtr($values['DB_PASSWORD'], [
                '\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\r" => '\\r', "\n" => '\\n',
            ]);
            $candidate = str_replace('DB_PASSWORD=' . $placeholder, 'DB_PASSWORD="' . $password . '"', $candidate, $replaced);
            if ($replaced !== 1) {
                throw new SetupFailure('configuration_invalid', 422);
            }
            $parsed = Env::parse($candidate, strict: true);
            foreach ($parsed as [$name, $value, $references]) {
                if (array_key_exists($name, $values) && ($value !== $values[$name] || $references !== [])) {
                    throw new SetupFailure('configuration_invalid', 422);
                }
            }
            if (array_diff_assoc($values, Env::parseToArray($candidate, strict: true)) !== []) {
                throw new SetupFailure('configuration_invalid', 422);
            }
            PrivateFile::replace($this->path, $candidate);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
