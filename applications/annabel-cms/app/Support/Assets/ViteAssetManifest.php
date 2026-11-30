<?php

namespace Codemonster\Cms\Support\Assets;

use Codemonster\Cms\Modules\Core\ArtifactIntegrity;
use RuntimeException;

final class ViteAssetManifest
{
    private const PACKAGE_SCOPE = '@codemonster-ru/';

    // Vite checks the full chunk graph. Recognize literal ESM specifiers here without treating
    // quoted text and comments in a deployed bundle as imports.
    private const UNRESOLVED_IMPORT_PATTERN = <<<'REGEX'
        ~
        (?<![\w$.])
        (?: (?:import|from) (?&trivia) ['"] | import (?&trivia) \( (?&trivia) ['"`] )
        @codemonster-ru/
        | /\* [\s\S]*? \*/ (*SKIP)(*FAIL)
        | // [^\r\n]* (*SKIP)(*FAIL)
        | " (?: \\[\s\S] | [^"\\]++ )* " (*SKIP)(*FAIL)
        | ' (?: \\[\s\S] | [^'\\]++ )* ' (*SKIP)(*FAIL)
        | ` (?: \\[\s\S] | [^`\\]++ )* ` (*SKIP)(*FAIL)
        (?(DEFINE) (?<trivia> (?: \s++ | /\* [\s\S]*? \*/ | // [^\r\n]* )*+ ))
        ~x
        REGEX;

    public function __construct(
        private string $publicPath,
        private string $publicUrl,
        private string $entry,
        private ?string $faviconEntry = null,
    ) {
        $this->publicPath = rtrim($this->publicPath, '/');
        $this->publicUrl = '/' . trim($this->publicUrl, '/');
    }

    /**
     * @return array{script: string, styles: list<string>, favicon: string|null}
     */
    public function entrypoints(string $missingMessage, string $invalidMessage): array
    {
        $entry = $this->inventory($missingMessage, $invalidMessage);

        return [
            'script' => $this->url($entry['script']),
            'styles' => array_map($this->url(...), $entry['styles']),
            'favicon' => $entry['favicon'] === null ? null : $this->url($entry['favicon']),
        ];
    }

    /** @return array{script: string, styles: list<string>, favicon: string|null, files: list<string>} */
    public function inventory(string $missingMessage, string $invalidMessage): array
    {
        if (!is_file($this->publicPath . '/.vite/manifest.json')) {
            throw new RuntimeException($missingMessage);
        }

        try {
            $manifest = $this->manifest();
            $files = [];
            foreach ($manifest as $chunk) {
                foreach ($this->validateChunk($chunk, $manifest) as $file) {
                    $files[$file] = true;
                }
            }
            $entry = $manifest[$this->entry] ?? null;
            if (!is_array($entry) || !is_string($entry['file'] ?? null) || !str_ends_with($entry['file'], '.js')) {
                throw new RuntimeException('Invalid asset entry.');
            }
            if (!$this->isValidBundle($this->publicPath . '/' . $entry['file'])) {
                throw new RuntimeException('Invalid JavaScript bundle.');
            }

            return [
                'script' => $entry['file'],
                'styles' => $this->styles($manifest, $this->entry),
                'favicon' => $this->favicon($manifest),
                'files' => array_keys($files),
            ];
        } catch (RuntimeException | \JsonException $failure) {
            throw new RuntimeException($invalidMessage, previous: $failure);
        }
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $path = ArtifactIntegrity::path($this->publicPath, '.vite/manifest.json');
        $contents = file_get_contents($path, length: AssetRules::MAX_CATALOGUE + 1);
        $manifest = is_string($contents) && strlen($contents) <= AssetRules::MAX_CATALOGUE
            ? json_decode($contents, true, flags: JSON_THROW_ON_ERROR) : null;
        if (!is_array($manifest)) {
            throw new RuntimeException('Invalid asset manifest.');
        }

        return $manifest;
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    private function validateChunk(mixed $chunk, array $manifest): array
    {
        if (!is_array($chunk) || !is_string($chunk['file'] ?? null)) {
            throw new RuntimeException('Invalid manifest chunk.');
        }

        ArtifactIntegrity::path($this->publicPath, $chunk['file']);
        $files = [$chunk['file']];
        foreach (['imports', 'dynamicImports', 'css', 'assets'] as $field) {
            $references = $chunk[$field] ?? [];
            if (!is_array($references) || !array_is_list($references)) {
                throw new RuntimeException('Invalid manifest reference list.');
            }
            foreach ($references as $reference) {
                if (!is_string($reference)) {
                    throw new RuntimeException('Invalid manifest reference.');
                }
                if ($field === 'imports' || $field === 'dynamicImports') {
                    $dependency = $manifest[$reference] ?? null;
                    if (!is_array($dependency) || !is_string($dependency['file'] ?? null)
                        || !str_ends_with($dependency['file'], '.js')
                    ) {
                        throw new RuntimeException('Missing JavaScript chunk.');
                    }
                } else {
                    ArtifactIntegrity::path($this->publicPath, $reference);
                    $files[] = $reference;
                }
            }
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    private function styles(array $manifest, string $entry): array
    {
        $styles = [];
        $seenEntries = [];
        $seenStyles = [];

        $this->collectStyles($manifest, $entry, $styles, $seenEntries, $seenStyles);

        return $styles;
    }

    /**
     * @param array<string, mixed> $manifest
     * @param list<string> $styles
     * @param array<string, true> $seenEntries
     * @param array<string, true> $seenStyles
     */
    private function collectStyles(
        array $manifest,
        string $entry,
        array &$styles,
        array &$seenEntries,
        array &$seenStyles,
    ): void {
        if (isset($seenEntries[$entry])) {
            return;
        }

        $seenEntries[$entry] = true;
        $chunk = $manifest[$entry] ?? null;

        if (!is_array($chunk)) {
            return;
        }

        foreach ((array) ($chunk['imports'] ?? []) as $import) {
            if (is_string($import)) {
                $this->collectStyles($manifest, $import, $styles, $seenEntries, $seenStyles);
            }
        }

        foreach ((array) ($chunk['css'] ?? []) as $css) {
            if (is_string($css) && !isset($seenStyles[$css])) {
                $seenStyles[$css] = true;
                $styles[] = $css;
            }
        }
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function favicon(array $manifest): ?string
    {
        if ($this->faviconEntry === null) {
            return null;
        }

        $entry = $manifest[$this->faviconEntry] ?? null;
        $file = is_array($entry) ? ($entry['file'] ?? null) : null;

        return is_string($file) && $file !== '' ? $file : null;
    }

    private function url(string $file): string
    {
        return $this->publicUrl . '/' . $file;
    }

    private function isValidBundle(string $bundlePath): bool
    {
        if (!is_file($bundlePath)) {
            return false;
        }

        $contents = file_get_contents($bundlePath);

        return is_string($contents)
            && (!str_contains($contents, self::PACKAGE_SCOPE)
                || preg_match(self::UNRESOLVED_IMPORT_PATTERN, $contents) === 0);
    }
}
