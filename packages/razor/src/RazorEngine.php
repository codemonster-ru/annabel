<?php

declare(strict_types=1);

namespace Codemonster\Razor;

use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Components\Contracts\ComponentResolverInterface;
use Codemonster\Razor\Exceptions\OutputLimitExceeded;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\Internal\CompiledTemplate;
use Codemonster\Razor\Internal\OutputBuffer;
use Codemonster\Razor\Internal\RenderBudget;
use Codemonster\Razor\Internal\RenderContext;
use Codemonster\Razor\Internal\RenderFailure;
use Codemonster\View\Contracts\SupportsInspectionInterface;
use Codemonster\View\EngineInterface;
use Codemonster\View\Locator\LocatorInterface;
use Error;
use ParseError;
use Throwable;

if (!interface_exists(SupportsInspectionInterface::class)) {
    throw new Error('RazorEngine requires codemonster-ru/view 2.1.0 or later for engine inspection.');
}

class RazorEngine implements EngineInterface, SupportsInspectionInterface
{
    protected LocatorInterface $locator;
    protected Compiler $compiler;
    protected ComponentResolverInterface $components;

    /** @var list<string> */
    protected array $extensions;

    /**
     * @param string|list<string> $extensions
     */
    public function __construct(
        LocatorInterface $locator,
        array|string $extensions = 'razor.php',
        ?string $cachePath = null,
        ?ComponentResolverInterface $components = null,
    ) {
        $this->locator = $locator;
        $this->extensions = array_values((array) $extensions);
        $this->components = $components ?? new ComponentRegistry();
        $this->compiler = new Compiler($cachePath ?? sys_get_temp_dir() . '/razor_cache', $this->components);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $view, array $data = []): string
    {
        return $this->renderView($view, $data);
    }

    /** @param array<string, mixed> $data */
    private function renderView(string $view, array $data): string
    {
        $context = new RenderContext(
            fn (string $name, array $scope, RenderContext $runtime): string => $this->evaluate($name, $scope, $runtime),
            $this->components,
            RenderBudget::current(),
        );

        return $context->render($view, $data);
    }

    /** @param array<string, mixed> $data */
    public function renderBounded(string $view, RenderLimits $limits, array $data = []): string
    {
        return RenderBudget::run($limits, fn (): string => $this->renderView($view, $data));
    }

    public function getLocator(): LocatorInterface
    {
        return $this->locator;
    }

    /** @return list<string> */
    public function getExtensions(): array
    {
        return $this->extensions;
    }

    /** @param array<string, mixed> $data */
    private function evaluate(string $view, array $data, RenderContext $__razor): string
    {
        try {
            $path = $this->locator->resolve($view, $this->extensions);
        } catch (Throwable $exception) {
            throw RenderFailure::at($exception, 'Unable to resolve Razor view [' . $view . '].');
        }

        try {
            $compiled = $this->compiler->compile($path);
        } catch (Throwable $exception) {
            throw RenderFailure::at($exception, 'Unable to compile Razor view [' . $view . '].');
        }

        $__razorData = $data;
        extract($data, EXTR_SKIP);
        $bufferLevel = ob_get_level();

        try {
            if ($__razor->budget() === null) {
                ob_start();
                include $compiled;
                $content = ob_get_clean();
            } else {
                $__razorOutput = OutputBuffer::open($__razor->budget());
                include $compiled;
                $content = OutputBuffer::close($__razorOutput);
            }

            if ($content === false) {
                throw new RazorException('Unable to read rendered Razor output for [' . $view . '].');
            }

            return $content;
        } catch (Throwable $exception) {
            OutputBuffer::discardAbove($bufferLevel);
            $__razor->discardSectionsAbove($bufferLevel);

            $location = $this->diagnosticLocation($exception, $path, $compiled, $__razor->budget());

            $action = $exception instanceof ParseError && $exception->getFile() === (realpath($compiled) ?: $compiled)
                ? 'Unable to parse generated PHP for Razor view '
                : 'Unable to render Razor view ';

            throw RenderFailure::at($exception, $action . '[' . $view . ']. Source' . $location . '.');
        }
    }

    private function diagnosticLocation(Throwable $exception, string $source, string $compiled, ?RenderBudget $budget): string
    {
        $source = realpath($source) ?: $source;
        $compiled = realpath($compiled) ?: $compiled;
        $cause = $exception instanceof RenderFailure ? ($exception->getPrevious() ?? $exception) : $exception;
        if ($cause instanceof OutputLimitExceeded) {
            $writeLine = $budget?->writeLine($compiled);
            $lines = $writeLine === null ? null : CompiledTemplate::sourceLine($compiled, $writeLine);
            if ($lines !== null) {
                return $lines[0] === null
                    ? ' near [' . $source . ':' . $lines[1] . ']'
                    : ' at [' . $source . ':' . $lines[0] . ']';
            }
        }
        if ($cause->getFile() === $compiled) {
            $lines = CompiledTemplate::sourceLine($compiled, $cause->getLine());
            if ($lines !== null) {
                return $lines[0] === null
                    ? ' near [' . $source . ':' . $lines[1] . ']'
                    : ' at [' . $source . ':' . $lines[0] . ']';
            }
        }

        foreach ($cause->getTrace() as $frame) {
            if (($frame['file'] ?? null) === $compiled && isset($frame['line'])) {
                $lines = CompiledTemplate::sourceLine($compiled, $frame['line']);
                if ($lines !== null) {
                    return ' near [' . $source . ':' . $lines[1] . ']';
                }
            }
        }

        return ' [' . $source . ']';
    }
}
