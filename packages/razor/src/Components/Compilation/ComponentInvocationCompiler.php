<?php

declare(strict_types=1);

namespace Codemonster\Razor\Components\Compilation;

use Closure;
use Codemonster\Razor\Components\Parsing\ComponentInvocation;
use Codemonster\Razor\Components\Parsing\ComponentSlotParser;
use Codemonster\Razor\Internal\CompiledTemplate;
use Codemonster\Razor\Internal\SourceFragment;

final readonly class ComponentInvocationCompiler
{
    public function __construct(
        private ComponentPropCompiler $props,
        private ComponentSlotParser $slots,
    ) {
    }

    /** @param Closure(string): string $compileContent */
    public function compile(ComponentInvocation $invocation, Closure $compileContent): string
    {
        $compiled = new CompiledTemplate();
        $this->emit(
            $invocation,
            new SourceFragment($invocation->content ?? ''),
            new SourceFragment(''),
            $compiled,
            static function (SourceFragment $fragment) use ($compileContent, $compiled): void {
                $compiled->write($compileContent($fragment->text));
            },
        );

        return $compiled->php;
    }

    /**
     * @internal
     * @param Closure(SourceFragment): void $compileContent
     */
    public function emit(
        ComponentInvocation $invocation,
        SourceFragment $body,
        SourceFragment $opening,
        CompiledTemplate $compiled,
        Closure $compileContent,
    ): void {
        $compiled->write(
            '<?= $__razor->renderComponent(' . var_export($invocation->tag, true) . ', '
            . $this->props->compile($invocation->attributes) . ', [',
            $opening,
        );
        if ($invocation->content !== null) {
            [$default, $named] = $this->slots->ranges($body->text);
            $this->emitSlot('default', $body->select($default), $compiled, $compileContent);

            foreach ($named as $name => [$offset, $length]) {
                $compiled->write(', ');
                $this->emitSlot($name, $body->slice($offset, $length), $compiled, $compileContent);
            }
        }

        $compiled->write(']) ?>', $opening);
    }

    /** @param Closure(SourceFragment): void $compileContent */
    private function emitSlot(string $name, SourceFragment $fragment, CompiledTemplate $compiled, Closure $compileContent): void
    {
        $compiled->write(
            var_export($name, true) . ' => $__razor->componentSlot(get_defined_vars(), '
            . 'static function (array $__razorSlotScope) use ($__razor): void {'
            . ' extract($__razorSlotScope, EXTR_SKIP); ?>',
        );
        $compileContent($fragment);
        $compiled->write('<?php }, ' . var_export($name, true) . ')');
    }
}
