<?php

declare(strict_types=1);

namespace Codemonster\Distribution;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Distribution\Continuity\AuditDirectories;
use PDO;
use stdClass;

final readonly class Config
{
    private stdClass $values;

    public function __construct(string $filename)
    {
        $this->values = self::object(self::file($filename, 16_384));
    }

    public function text(string $key): string
    {
        return Wire::pattern($this->values->$key ?? null, '[\x21-\x7e]+', 1024);
    }

    public function flag(string $key): bool
    {
        $value = $this->values->$key ?? null;
        if (!is_bool($value)) {
            throw new ProtocolError('configuration_unavailable');
        }
        return $value;
    }

    public function scope(): Scope
    {
        $scope = Wire::object($this->values->scope ?? null,
            ['repositoryId', 'publisherId', 'issuerId', 'licensedProducts', 'allowReferenceCarriers']);
        $products = array_map(Wire::product(...), Wire::list($scope->licensedProducts, 0, 2048));
        if (!is_bool($scope->allowReferenceCarriers)) {
            throw new ProtocolError('configuration_unavailable');
        }

        return new Scope(Wire::segment($scope->repositoryId), Wire::segment($scope->publisherId), Wire::segment($scope->issuerId),
            $products, $scope->allowReferenceCarriers);
    }

    public function auditDirectories(): AuditDirectories
    {
        $access = $this->text('auditDirectory');

        return new AuditDirectories($access, rtrim(dirname($access), '/') . '/operation-audit');
    }

    public function database(): PDO
    {
        $dsn = $this->text('dsn');
        $user = $this->text('dbUser');
        if (!str_starts_with($dsn, 'mysql:') || $user === 'root') {
            throw new ProtocolError('configuration_unavailable');
        }
        $password = rtrim(self::file($this->text('dbPasswordFile'), 1024), "\r\n");
        return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 4]);
    }

    public static function object(string $bytes): stdClass
    {
        $value = json_decode($bytes, false, 32, JSON_THROW_ON_ERROR);
        if (!$value instanceof stdClass) {
            throw new ProtocolError('invalid_request');
        }
        return $value;
    }

    /** @return array{bytes:int,sha256:string} */
    public static function pin(string $filename): array
    {
        $ref = Wire::object(self::object(self::file($filename, 1024)), ['bytes', 'sha256']);
        return ['bytes' => Wire::integer($ref->bytes, 1, 65_536), 'sha256' => Wire::digest($ref->sha256)];
    }

    public static function file(string $filename, int $max): string
    {
        $file = PackageFiles::open($filename);
        try {
            return self::read($file, $max);
        } finally {
            fclose($file);
        }
    }

    /** @param resource $input */
    public static function read($input, int $max): string
    {
        $data = stream_get_contents($input, $max + 1);
        if ($data === false || $data === '' || strlen($data) > $max) {
            throw new ProtocolError('invalid_request');
        }
        return $data;
    }

    public static function privateResult(string $filename, string $bytes): void
    {
        PackageFiles::directory(dirname($filename));
        $mask = umask(0077);
        try {
            $file = @fopen($filename, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new ProtocolError('conflict');
        }
        try {
            PackageFiles::write($file, $bytes);
            PackageFiles::sync($file);
        } finally {
            fclose($file);
        }
        PackageFiles::syncDirectory(dirname($filename));
    }
}
