<?php

declare(strict_types=1);

namespace Codemonster\Razor\Internal;

use Closure;
use Codemonster\Razor\Exceptions\OutputLimitExceeded;
use Codemonster\Razor\RenderLimits;
use Fiber;

/**
 * @internal Operation state inherited by synchronous nested Razor engines.
 * @phpstan-type Overflow array{limit: 'buffer'|'aggregate', maxBytes: int, trace: list<array{file?: string, line?: int}>}
 */
final class RenderBudget
{
    /** @var array<int, self> */
    private static array $active = [];

    private int $bytes = 0;

    /** @var Overflow|null */
    private ?array $overflow = null;

    private function __construct(
        private readonly RenderLimits $limits,
        private readonly ?self $parent,
    ) {
    }

    /** @param Closure(): string $render */
    public static function run(RenderLimits $limits, Closure $render): string
    {
        $key = self::execution();
        $parent = self::$active[$key] ?? null;
        $scope = self::$active[$key] = new self($limits, $parent);

        try {
            $html = $render();
            $scope->check();
            if (strlen($html) > $limits->finalBytes) {
                throw new OutputLimitExceeded('final', $limits->finalBytes);
            }

            return $html;
        } finally {
            if ($parent === null) {
                unset(self::$active[$key]);
            } else {
                self::$active[$key] = $parent;
            }
        }
    }

    public static function current(): ?self
    {
        return self::$active === [] ? null : (self::$active[self::execution()] ?? null);
    }

    private static function execution(): int
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? 0 : spl_object_id($fiber);
    }

    public function accept(int $retained, int $written): bool
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if ($scope->overflow !== null) {
                return false;
            }
        }

        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if ($written > $scope->limits->bufferBytes - $retained) {
                $scope->fail('buffer', $scope->limits->bufferBytes);

                return false;
            }

            if ($written > $scope->limits->aggregateBytes - $scope->bytes) {
                $scope->fail('aggregate', $scope->limits->aggregateBytes);

                return false;
            }
        }

        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            $scope->bytes += $written;
        }

        return true;
    }

    /** @param 'buffer'|'aggregate' $limit */
    private function fail(string $limit, int $maximum): void
    {
        // Keep the writer's location without retaining the rejected PHP string.
        $this->overflow = [
            'limit' => $limit,
            'maxBytes' => $maximum,
            'trace' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
        ];
    }

    /** @return Overflow|null */
    private function overflow(): ?array
    {
        return $this->overflow ?? $this->parent?->overflow();
    }

    public function check(): void
    {
        $overflow = $this->overflow();
        if ($overflow !== null) {
            throw new OutputLimitExceeded($overflow['limit'], $overflow['maxBytes']);
        }
    }

    public function writeLine(string $compiled): ?int
    {
        foreach ($this->overflow()['trace'] ?? [] as $frame) {
            if (($frame['file'] ?? null) === $compiled) {
                return $frame['line'] ?? null;
            }
        }

        return null;
    }
}
