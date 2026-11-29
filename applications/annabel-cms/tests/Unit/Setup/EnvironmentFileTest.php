<?php

namespace Codemonster\Cms\Tests\Unit\Setup;

use Codemonster\Cms\Modules\Setup\Services\EnvironmentFile;
use Codemonster\Cms\Support\Installation\PrivateFile;
use Codemonster\Cms\Support\Installation\SetupFailure;
use PHPUnit\Framework\TestCase;

final class EnvironmentFileTest extends TestCase
{
    public function testPrivateDatabaseConfigurationTreatsCredentialsAsLiteralData(): void
    {
        $directory = sys_get_temp_dir() . '/annabel-installation-env-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $path = $directory . '/environment.json';
        $environment = new EnvironmentFile($path);

        try {
            self::assertNull($environment->read());
            $values = [
                'CMS_INSTALLATION_ID' => str_repeat('a', 32),
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '3306',
                'DB_DATABASE' => 'sample',
                'DB_USERNAME' => 'sample',
                'DB_PASSWORD' => 'literal-$HOME-"-\\',
            ];
            $environment->write($values);
            self::assertSame($values, $environment->read());
            self::assertSame(0600, fileperms($path) & 0777);
            PrivateFile::write($path, $values + ['CMS_MODULE_SCHEMA_MAINTENANCE' => 'true']);
            $this->expectException(SetupFailure::class);
            $environment->read();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
