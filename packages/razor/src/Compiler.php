<?php

declare(strict_types=1);

namespace Codemonster\Razor;

use Codemonster\Razor\Components\Compilation\ComponentInvocationCompiler;
use Codemonster\Razor\Components\Compilation\ComponentPropCompiler;
use Codemonster\Razor\Components\Compilation\ComponentTemplateCompiler;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Components\Contracts\ComponentResolverInterface;
use Codemonster\Razor\Components\Parsing\ComponentParser;
use Codemonster\Razor\Components\Parsing\ComponentSlotParser;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\Internal\CompiledTemplate;
use Codemonster\Razor\Internal\SourceFragment;
use Codemonster\Razor\Internal\SourceSnapshots;

final class Compiler
{
    private const CACHE_VERSION = '4';

    private readonly string $cachePath;
    private readonly ComponentResolverInterface $components;
    private readonly ComponentTemplateCompiler $componentCompiler;

    public function __construct(string $cachePath, ?ComponentResolverInterface $components = null)
    {
        $this->cachePath = rtrim($cachePath, DIRECTORY_SEPARATOR);

        if ($this->cachePath === '') {
            throw new RazorException('The Razor cache path must not be empty.');
        }

        if (!is_dir($this->cachePath) && !@mkdir($this->cachePath, 0775, true) && !is_dir($this->cachePath)) {
            throw new RazorException("Unable to create Razor cache directory: {$this->cachePath}");
        }

        if (!is_writable($this->cachePath)) {
            throw new RazorException("Razor cache directory is not writable: {$this->cachePath}");
        }

        $this->components = $components ?? new ComponentRegistry();
        $parser = new ComponentParser($this->components);
        $this->componentCompiler = new ComponentTemplateCompiler(
            $parser,
            new ComponentInvocationCompiler(
                new ComponentPropCompiler(),
                new ComponentSlotParser($parser),
            ),
            $this->components,
        );
    }

    public function compile(string $file): string
    {
        $realFile = realpath($file);

        if ($realFile === false || !is_file($realFile) || !is_readable($realFile)) {
            throw new RazorException("Unable to read Razor template: {$file}");
        }

        $snapshot = SourceSnapshots::current()?->read($realFile);
        $source = $snapshot['bytes'] ?? file_get_contents($realFile);

        if ($source === false) {
            throw new RazorException("Unable to read Razor template: {$realFile}");
        }

        $signature = hash(
            'sha256',
            ($snapshot === null ? self::CACHE_VERSION : self::CACHE_VERSION . ':snapshot')
                . "\0" . $this->components->cacheSignature() . "\0" . $realFile . "\0" . ($snapshot['digest'] ?? $source),
        );
        $cacheFile = $this->cachePath . DIRECTORY_SEPARATOR . $signature . '.php';
        $marker = "<?php /* razor-cache:{$signature} */";

        if ($this->cacheIsFresh($cacheFile, $marker)) {
            return $cacheFile;
        }

        // PHP consumes the first newline after a closing tag. Keep a dedicated
        // separator so the template's leading whitespace remains unchanged.
        $template = new CompiledTemplate();
        $this->componentCompiler->emit(
            new SourceFragment($source),
            $realFile,
            $template,
            fn (SourceFragment $fragment) => $this->compileRazorSource($fragment, $realFile, $template),
        );
        $compiled = $marker . ' /* razor-map:' . $template->encodedMap() . " */ ?>\n" . $template->php;
        $temporary = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            if (file_put_contents($temporary, $compiled, LOCK_EX) === false) {
                throw new RazorException("Unable to write compiled Razor template: {$temporary}");
            }

            if (!@rename($temporary, $cacheFile)) {
                throw new RazorException("Unable to publish compiled Razor template: {$cacheFile}");
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return $cacheFile;
    }

    private function cacheIsFresh(string $cacheFile, string $marker): bool
    {
        if (!is_file($cacheFile) || !is_readable($cacheFile)) {
            return false;
        }

        $handle = @fopen($cacheFile, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            return fread($handle, max(1, strlen($marker))) === $marker;
        } finally {
            fclose($handle);
        }
    }

    private function compileRazorSource(SourceFragment $fragment, string $file, CompiledTemplate $compiled): void
    {
        $source = $fragment->text;
        $length = strlen($source);
        $plainStart = 0;

        // Flush unchanged bytes in runs. Each separately copied expression keeps
        // its own origin even if its opening whitespace was trimmed.
        $emit = static function (int $start, int $end, string|SourceFragment ...$chunks) use ($compiled, $fragment, $source, &$plainStart): void {
            $compiled->write(substr($source, $plainStart, $start - $plainStart), $fragment, $plainStart, true);
            foreach ($chunks as $chunk) {
                if ($chunk instanceof SourceFragment) {
                    $compiled->write($chunk->text, $chunk, exact: true);
                } else {
                    $compiled->write($chunk, $fragment, $start);
                }
            }
            $plainStart = $end;
        };

        for ($offset = 0; $offset < $length;) {
            $start = $offset;

            if (substr($source, $offset, 4) === '{{--') {
                $end = strpos($source, '--}}', $offset + 4);
                if ($end === false) {
                    throw $this->syntaxError($file, $fragment, $offset, 'Unclosed Razor comment.');
                }

                $offset = $end + 4;
                $emit($start, $offset, str_repeat("\n", substr_count(substr($source, $start, $offset - $start), "\n")));
                continue;
            }

            $raw = substr($source, $offset, 3) === '{!!';
            if ($raw || substr($source, $offset, 2) === '{{') {
                [$expression, $offset] = $this->readEcho(
                    $fragment,
                    $offset + ($raw ? 3 : 2),
                    $raw ? '!!}' : '}}',
                    $file,
                    $start,
                );
                $emit($start, $offset, $raw ? '<?= $__razor->raw(' : '<?= $__razor->escape(', $expression, ') ?>');
                continue;
            }

            if ($source[$offset] !== '@') {
                $offset++;
                continue;
            }

            if (substr($source, $offset, 3) === '@{{') {
                $offset += 3;
                $emit($start, $offset, '{{');
                continue;
            }

            if (($source[$offset + 1] ?? '') === '@') {
                $offset += 2;
                $emit($start, $offset, '@');
                continue;
            }

            if (preg_match('/\G@([A-Za-z_][A-Za-z0-9_]*)/', $source, $match, 0, $offset) !== 1) {
                $offset++;
                continue;
            }

            $directive = $match[1];
            $offset = $this->skipHorizontalWhitespace($source, $offset + strlen($match[0]));

            if (in_array($directive, ['if', 'elseif', 'foreach', 'for', 'while', 'switch'], true)) {
                [$arguments, $offset] = $this->readDirectiveArguments($fragment, $offset, $file, $start);
                $emit($start, $offset, "<?php {$directive} (", $arguments, '): ?>');
                continue;
            }

            if (in_array($directive, ['endif', 'endforeach', 'endfor', 'endwhile', 'endswitch'], true)) {
                $emit($start, $offset, "<?php {$directive}; ?>");
                continue;
            }

            if ($directive === 'else' || $directive === 'default') {
                $emit($start, $offset, "<?php {$directive}: ?>");
                continue;
            }

            if ($directive === 'case') {
                [$arguments, $offset] = $this->readDirectiveArguments($fragment, $offset, $file, $start);
                $emit($start, $offset, '<?php case ', $arguments, ': ?>');
                continue;
            }

            if (in_array($directive, ['break', 'continue'], true)) {
                if (($source[$offset] ?? '') === '(') {
                    [$arguments, $offset] = $this->readDirectiveArguments($fragment, $offset, $file, $start);
                    $emit($start, $offset, '<?php if (', $arguments, ") { {$directive}; } ?>");
                } else {
                    $emit($start, $offset, "<?php {$directive}; ?>");
                }

                continue;
            }

            if ($directive === 'include') {
                [$arguments, $offset] = $this->readDirectiveArguments($fragment, $offset, $file, $start);
                $parts = $this->splitArguments($arguments, $file, $fragment, $start);

                if (count($parts) > 2) {
                    throw $this->syntaxError($file, $fragment, $start, '@include expects a view and optional data array.');
                }

                $emit($start, $offset, '<?= $__razor->includeView(', $parts[0], ', $__razorData, ', $parts[1] ?? '[]', ') ?>');
                continue;
            }

            if (in_array($directive, ['extends', 'section', 'yield'], true)) {
                [$arguments, $offset] = $this->readDirectiveArguments($fragment, $offset, $file, $start);
                $prefix = match ($directive) {
                    'extends' => '<?php $__razor->extend(',
                    'section' => '<?php $__razor->startSection(',
                    'yield' => '<?= $__razor->yieldSection(',
                };
                $emit($start, $offset, $prefix, $arguments, $directive === 'yield' ? ') ?>' : '); ?>');
                continue;
            }

            if ($directive === 'endsection') {
                $emit($start, $offset, '<?php $__razor->endSection(); ?>');
            }
        }

        $compiled->write(substr($source, $plainStart), $fragment, $plainStart, true);
    }

    /** @return array{SourceFragment, int} */
    private function readEcho(
        SourceFragment $fragment,
        int $offset,
        string $terminator,
        string $file,
        int $start,
    ): array {
        $source = $fragment->text;
        $end = $this->findTerminator($source, $offset, $terminator);

        if ($end === null) {
            throw $this->syntaxError($file, $fragment, $start, "Unclosed {$terminator} expression.");
        }

        $expression = $this->trimmed($fragment->slice($offset, $end - $offset));

        if ($expression->text === '') {
            throw $this->syntaxError($file, $fragment, $start, 'Razor output expression must not be empty.');
        }

        return [$expression, $end + strlen($terminator)];
    }

    private function findTerminator(string $source, int $offset, string $terminator): ?int
    {
        $quote = null;
        $escaped = false;
        $length = strlen($source);

        for ($index = $offset; $index < $length; $index++) {
            $character = $source[$index];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
                continue;
            }

            if (substr($source, $index, strlen($terminator)) === $terminator) {
                return $index;
            }
        }

        return null;
    }

    /** @return array{SourceFragment, int} */
    private function readDirectiveArguments(
        SourceFragment $fragment,
        int $offset,
        string $file,
        int $start,
    ): array {
        $source = $fragment->text;
        if (($source[$offset] ?? '') !== '(') {
            throw $this->syntaxError($file, $fragment, $start, 'Razor directive expects parentheses.');
        }

        $closing = $this->findClosingParenthesis($source, $offset);

        if ($closing === null) {
            throw $this->syntaxError($file, $fragment, $start, 'Unclosed Razor directive arguments.');
        }

        $arguments = $this->trimmed($fragment->slice($offset + 1, $closing - $offset - 1));

        if ($arguments->text === '') {
            throw $this->syntaxError($file, $fragment, $start, 'Razor directive arguments must not be empty.');
        }

        return [$arguments, $closing + 1];
    }

    private function findClosingParenthesis(string $source, int $offset): ?int
    {
        $depth = 0;
        $quote = null;
        $escaped = false;
        $lineComment = false;
        $blockComment = false;
        $length = strlen($source);

        for ($index = $offset; $index < $length; $index++) {
            $character = $source[$index];
            $next = $source[$index + 1] ?? '';

            if ($lineComment) {
                if ($character === "\n") {
                    $lineComment = false;
                }

                continue;
            }

            if ($blockComment) {
                if ($character === '*' && $next === '/') {
                    $blockComment = false;
                    $index++;
                }

                continue;
            }

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"' || $character === '`') {
                $quote = $character;
                continue;
            }

            if (($character === '/' && $next === '/') || $character === '#') {
                $lineComment = true;
                $index += $character === '/' ? 1 : 0;
                continue;
            }

            if ($character === '/' && $next === '*') {
                $blockComment = true;
                $index++;
                continue;
            }

            if ($character === '(') {
                $depth++;
                continue;
            }

            if ($character === ')') {
                $depth--;

                if ($depth === 0) {
                    return $index;
                }
            }
        }

        return null;
    }

    /** @return non-empty-list<SourceFragment> */
    private function splitArguments(SourceFragment $argument, string $file, SourceFragment $fragment, int $start): array
    {
        $arguments = $argument->text;
        $parts = [];
        $partStart = 0;
        $stack = [];
        $quote = null;
        $escaped = false;
        $length = strlen($arguments);

        for ($index = 0; $index < $length; $index++) {
            $character = $arguments[$index];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
                continue;
            }

            if (in_array($character, ['(', '[', '{'], true)) {
                $stack[] = $character;
                continue;
            }

            if (in_array($character, [')', ']', '}'], true)) {
                array_pop($stack);
                continue;
            }

            if ($character === ',' && $stack === []) {
                $parts[] = $this->trimmed($argument->slice($partStart, $index - $partStart));
                $partStart = $index + 1;
            }
        }

        $parts[] = $this->trimmed($argument->slice($partStart));

        if (in_array('', array_column($parts, 'text'), true)) {
            throw $this->syntaxError($file, $fragment, $start, 'Razor directive contains an empty argument.');
        }

        return $parts;
    }

    private function skipHorizontalWhitespace(string $source, int $offset): int
    {
        $length = strlen($source);

        while ($offset < $length && ($source[$offset] === ' ' || $source[$offset] === "\t")) {
            $offset++;
        }

        return $offset;
    }

    private function trimmed(SourceFragment $fragment): SourceFragment
    {
        $leadingTrimmed = ltrim($fragment->text);
        $offset = strlen($fragment->text) - strlen($leadingTrimmed);

        return $fragment->slice($offset, strlen(rtrim($leadingTrimmed)));
    }

    private function syntaxError(string $file, SourceFragment $fragment, int $offset, string $message): RazorException
    {
        $line = $fragment->line($offset);

        return new RazorException("{$message} [{$file}:{$line}]");
    }
}
