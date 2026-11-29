<?php

namespace Codemonster\Cms\Modules\Core;

final class ModuleOperationLock
{
    /** @var resource */
    private $handle;

    public function __construct(string $base, public readonly bool $exclusive)
    {
        $directory = $base . '/storage/app';
        if ((!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))
            || realpath($directory) !== $directory
        ) {
            throw new ModuleBootFailure('module_lock_unavailable');
        }
        $file = $directory . '/module-operation.lock';
        if (is_link($file) || (!is_file($file) && file_exists($file))) {
            throw new ModuleBootFailure('module_lock_unavailable');
        }
        $handle = @fopen($file, 'c+b');
        if ($handle === false) {
            throw new ModuleBootFailure('module_lock_unavailable');
        }
        $stat = fstat($handle);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
            || !flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)
        ) {
            fclose($handle);
            throw new ModuleBootFailure('module_operation_busy');
        }
        $this->handle = $handle;
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}
