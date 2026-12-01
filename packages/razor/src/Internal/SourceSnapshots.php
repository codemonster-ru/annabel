<?php

declare(strict_types=1);

namespace Codemonster\Razor\Internal;

use Closure;
use Codemonster\Razor\Exceptions\RazorException;
use Fiber;
use LogicException;

/** @internal */
final class SourceSnapshots
{
    private static ?self $active = null;

    /** @var array<string, array{bytes:string, digest:string}> */
    private array $sources = [];

    /**
     * @template T
     * @param Closure(): T $render
     * @return T
     */
    public static function run(Closure $render): mixed
    {
        if (Fiber::getCurrent() !== null) {
            throw new LogicException('Razor source scopes require synchronous rendering outside Fibers.');
        }

        $previous = self::$active;
        self::$active = new self();
        try {
            return $render();
        } finally {
            self::$active = $previous;
        }
    }

    public static function current(): ?self
    {
        return self::$active !== null && Fiber::getCurrent() === null ? self::$active : null;
    }

    /** @return array{bytes:string, digest:string} */
    public function read(string $canonicalFile): array
    {
        if (isset($this->sources[$canonicalFile])) {
            return $this->sources[$canonicalFile];
        }

        $bytes = @file_get_contents($canonicalFile);
        if ($bytes === false) {
            throw new RazorException("Unable to read Razor template: {$canonicalFile}");
        }

        return $this->sources[$canonicalFile] = ['bytes' => $bytes, 'digest' => hash('sha256', $bytes)];
    }
}
