<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Participation;

use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Support\Distribution\Package\PackageError;
use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageTree;

final readonly class AuthorityFiles
{
    public function __construct(private string $root, private int $operator)
    {
        try {
            for ($directory = $root; ; $directory = dirname($directory)) {
                $stat = PackageFiles::directory($directory);
                if (($stat['uid'] !== 0 && $stat['uid'] !== $operator)
                    || (($stat['mode'] & 0022) !== 0 && ($directory === $root || ($stat['mode'] & 01000) === 0))
                ) {
                    throw new ModuleBootFailure('participation_storage_unprotected');
                }
                if ($directory === '/') {
                    break;
                }
            }
        } catch (PackageError) {
            throw new ModuleBootFailure('participation_unavailable');
        }
    }

    public function bytes(string $name, int $maxBytes): ?string
    {
        $path = $this->path($name);
        try {
            if (PackageFiles::info($path) === null) {
                return null;
            }
            $stat = PackageFiles::file($path);
            if ($stat['uid'] !== $this->operator || ($stat['mode'] & 0777) !== 0440 || $stat['size'] < 1 || $stat['size'] > $maxBytes) {
                throw new ModuleBootFailure('participation_unavailable');
            }
            $input = PackageFiles::open($path, $stat);
            try {
                $body = '';
                PackageFiles::transfer($input, $stat['size'], static function (string $chunk) use (&$body): void {
                    $body .= $chunk;
                });
                PackageFiles::eof($input);
                PackageFiles::unchanged($input, $path, $stat);

                return $body;
            } finally {
                fclose($input);
            }
        } catch (PackageError) {
            throw new ModuleBootFailure('participation_unavailable');
        }
    }

    /** Caller holds the installation-wide lock and has checked the old pointer. */
    public function publish(string $name, string $bytes): void
    {
        if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== $this->operator) {
            throw new ModuleBootFailure('participation_operator_required');
        }
        $target = $this->path($name);
        $temporary = $this->root . '/.' . bin2hex(random_bytes(16)) . '.tmp';
        try {
            $output = PackageFiles::create($temporary);
            try {
                PackageFiles::write($output, $bytes);
                PackageTree::protect($temporary, 0440);
                PackageFiles::sync($output);
            } finally {
                fclose($output);
            }
            if (!@rename($temporary, $target)) {
                throw new ModuleBootFailure('participation_publication_failed');
            }
            PackageFiles::syncDirectory($this->root);
        } catch (PackageError) {
            throw new ModuleBootFailure('participation_publication_failed');
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function path(string $name): string
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9.-]{0,80}\z/D', $name)) {
            throw new ModuleBootFailure('participation_unavailable');
        }

        return $this->root . '/' . $name;
    }
}
