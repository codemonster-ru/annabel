<?php

declare(strict_types=1);

namespace Codemonster\Razor\Components\Compilation;

use Closure;
use Codemonster\Razor\Components\Contracts\ComponentResolverInterface;
use Codemonster\Razor\Components\Parsing\ComponentParser;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\Internal\CompiledTemplate;
use Codemonster\Razor\Internal\SourceFragment;

final readonly class ComponentTemplateCompiler
{
    public function __construct(
        private ComponentParser $parser,
        private ComponentInvocationCompiler $invocations,
        private ComponentResolverInterface $resolver,
    ) {
    }

    /** @param Closure(string): string $compileRazor */
    public function compile(
        string $source,
        Closure $compileRazor,
        string $file = 'Razor template',
        int $lineOffset = 0,
    ): string {
        $compiled = new CompiledTemplate();
        $this->emit(
            new SourceFragment($source, $lineOffset + 1),
            $file,
            $compiled,
            static function (SourceFragment $fragment) use ($compileRazor, $compiled): void {
                $compiled->write($compileRazor($fragment->text));
            },
        );

        return $compiled->php;
    }

    /**
     * @internal
     * @param Closure(SourceFragment): void $compileRazor
     */
    public function emit(SourceFragment $fragment, string $file, CompiledTemplate $compiled, Closure $compileRazor): void
    {
        $source = $fragment->text;
        $cursor = 0;
        $plainStart = 0;
        $length = strlen($source);

        while ($cursor < $length) {
            $start = strpos($source, '<', $cursor);

            if ($start === false) {
                break;
            }

            try {
                $parsed = $this->parser->locate($source, $start);
            } catch (RazorException $exception) {
                throw $this->diagnostic($exception, $file, $fragment, $start);
            }

            if ($parsed === null) {
                if (preg_match('/\G<\/([a-z][a-z0-9]*(?:-[a-z0-9]+)+)\s*>/', $source, $match, 0, $start) === 1
                    && $this->resolver->handles($match[1])) {
                    throw $this->diagnostic(
                        new RazorException("Unexpected Razor component closing tag [</{$match[1]}>]."),
                        $file,
                        $fragment,
                        $start,
                    );
                }

                if (str_starts_with(substr($source, $start), '<razor-slot')) {
                    throw $this->diagnostic(
                        new RazorException('A Razor named slot must be a direct child of a component.'),
                        $file,
                        $fragment,
                        $start,
                    );
                }

                $cursor = $start + 1;
                continue;
            }

            [$invocation, $bodyOffset] = $parsed;

            if ($this->resolver->resolve($invocation->tag) === null) {
                throw $this->diagnostic(
                    new RazorException("Unknown Razor component [{$invocation->tag}]."),
                    $file,
                    $fragment,
                    $start,
                );
            }

            $compileRazor($fragment->slice($plainStart, $start - $plainStart));

            try {
                $this->invocations->emit(
                    $invocation,
                    $fragment->slice($bodyOffset, strlen($invocation->content ?? '')),
                    $fragment->slice($start, 1),
                    $compiled,
                    fn (SourceFragment $body) => $this->emit($body, $file, $compiled, $compileRazor),
                );
            } catch (RazorException $exception) {
                throw $this->diagnostic($exception, $file, $fragment, $start);
            }

            $plainStart = $invocation->endOffset;
            $cursor = $plainStart;
        }

        $compileRazor($fragment->slice($plainStart));
    }

    private function diagnostic(
        RazorException $exception,
        string $file,
        SourceFragment $source,
        int $offset,
    ): RazorException {
        if (preg_match('~(?: in |\[)' . preg_quote($file, '~') . ':\d+(?:\]| \(component boundary\))?$~', $exception->getMessage()) === 1) {
            return $exception;
        }

        $line = $source->line($offset);

        return new RazorException($exception->getMessage() . " in {$file}:{$line} (component boundary)", 0, $exception);
    }
}
