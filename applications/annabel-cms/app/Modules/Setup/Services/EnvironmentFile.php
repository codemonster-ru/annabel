<?php

namespace Codemonster\Cms\Modules\Setup\Services;

use Codemonster\Cms\Support\Installation\PrivateFile;
use Codemonster\Cms\Support\Installation\SetupFailure;

final class EnvironmentFile
{
    public const PATH = 'storage/app/setup/environment.json';

    private const KEYS = [
        'CMS_INSTALLATION_ID', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT',
        'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
    ];

    public function __construct(private readonly string $path)
    {
    }

    /** @return array<string, string>|null */
    public function read(): ?array
    {
        if (is_link(dirname($this->path))) {
            throw new SetupFailure('configuration_unreadable');
        }
        $values = PrivateFile::read($this->path);

        return $values === null ? null : self::validate($values);
    }

    /** @param array<string, string> $values */
    public function write(#[\SensitiveParameter] array $values): void
    {
        if (file_exists($this->path) && !is_file($this->path)) {
            throw new SetupFailure('configuration_unwritable', 503);
        }
        PrivateFile::write($this->path, self::validate($values));
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    private static function validate(#[\SensitiveParameter] array $values): array
    {
        if (count($values) !== count(self::KEYS)) {
            throw new SetupFailure('configuration_invalid', 422);
        }
        $validated = [];
        foreach (self::KEYS as $key) {
            $value = $values[$key] ?? null;
            if (!is_string($value)) {
                throw new SetupFailure('configuration_invalid', 422);
            }
            $validated[$key] = $value;
        }
        if ($validated['DB_CONNECTION'] !== 'mysql'
            || preg_match('/\A[a-f0-9]{32}\z/', $validated['CMS_INSTALLATION_ID']) !== 1
            || !ctype_digit($validated['DB_PORT'])
        ) {
            throw new SetupFailure('configuration_invalid', 422);
        }

        return $validated;
    }
}
