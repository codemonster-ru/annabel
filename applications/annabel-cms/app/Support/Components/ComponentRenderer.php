<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Support\Assets\AssetCollector;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\FailureDiagnostics;
use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Cms\Support\Publications\PublishedPublications;
use Codemonster\Cms\Support\RuntimeDirectory;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use Codemonster\Http\Response;
use Codemonster\Razor\Components\ComponentRegistry as UiRegistry;
use Codemonster\Razor\Components\RenderedHtml;
use Codemonster\Razor\RazorEngine;
use Composer\InstalledVersions;
use stdClass;
use Throwable;

/** @phpstan-import-type Listing from PublishedPublications */
final readonly class ComponentRenderer
{
    public function __construct(private UiRegistry $ui)
    {
    }

    /** @param Listing|null $publications */
    public function render(
        stdClass $document,
        ComponentRegistry $registry,
        string $locale,
        ?AssetCollector $collector,
        string $role = 'public',
        int $maxBytes = ComponentDocument::HTML_BYTES,
        ?array $publications = null,
    ): RenderedHtml {
        $definitions = [];
        foreach ($document->blocks as $block) {
            if (!isset($definitions[$block->type])) {
                $definition = $registry->get($block->type);
                $definitions[$block->type] = $definition;
                $collector?->require(...$definition->requirements);
            }
        }
        $location = new ComponentLocator();
        $prepared = [];
        $html = '';
        $mediaReferences = $role === 'content-preview' ? [] : MediaLibrary::references($document);
        $media = $mediaReferences === [] ? [] : app(MediaLibrary::class)->renderItems($mediaReferences);
        foreach ($document->blocks as $block) {
            $definition = $definitions[$block->type];
            $begun = false;
            try {
                $prepared[$block->type] ??= [
                    $registry->root($definition),
                    $this->engine($location, $registry->generation, $definition, $role),
                    ComponentTexts::for($definition, $locale),
                ];
                [$root, $engine, $texts] = $prepared[$block->type];
                $location->begin($root, $definition->templates);
                $begun = true;
                $remaining = $maxBytes - strlen($html);
                $data = $this->data($block, $definition, $locale, $role, $texts, $remaining);
                if ($block->type === MediaLibrary::COMPONENT) {
                    $data['media'] = $media[$block->data->mediaId ?? ''] ?? null;
                }
                if ($block->type === PublishedPublications::FEED) {
                    $data['listing'] = $publications;
                }
                $fragment = $engine->renderBounded(
                    'component.main',
                    ComponentOutput::limits($remaining),
                    $data,
                );
                $html .= $fragment;
            } catch (Throwable $error) {
                throw $this->diagnostic($error, $definition, $begun ? $location : null);
            }
        }

        return RenderedHtml::fromTrustedString($html);
    }

    private function engine(ComponentLocator $locator, string $generation, stdClass $definition, string $role): RazorEngine
    {
        $base = base_path();
        $identity = hash('sha256', implode("\0", [
            $base, $generation, $definition->digest, $definition->owner->digest ?? 'release',
            InstalledVersions::getReference('codemonster-ru/razor'), $this->ui->cacheSignature(), 'component-lookup-v1', $role,
        ]));
        $cache = RuntimeDirectory::prepare($base, 'storage/cache/components/' . $identity);

        return new RazorEngine($locator, 'razor.php', $cache, $this->ui);
    }

    /** @return array<string, mixed> */
    private function data(stdClass $block, stdClass $definition, string $locale, string $role, ComponentTexts $texts, int $remaining): array
    {
        $preview = $role === 'content-preview';
        $fragments = [];
        foreach ($definition->dataSchema->fields as $field) {
            $value = $block->data->{$field->key} ?? null;
            if ($field->type === 'richText' && $value !== null) {
                $fragment = RichText::html($value, $preview, $remaining);
                $fragments[$field->key] = $fragment;
                $remaining -= strlen($fragment->value());
            }
        }

        return [
            'contentData' => self::values($block->data), 'settings' => (array) $block->settings,
            'context' => new ComponentRenderContext($locale, $preview, 'component-' . $block->id),
            'texts' => $texts, 'fragments' => $fragments,
        ];
    }

    private static function values(mixed $value): mixed
    {
        return $value instanceof stdClass || is_array($value) ? array_map(self::values(...), (array) $value) : $value;
    }

    private function diagnostic(Throwable $error, stdClass $definition, ?ComponentLocator $locator): ComponentFailure
    {
        $status = 500;
        for ($part = $error; $part !== null; $part = $part->getPrevious()) {
            if ($part instanceof ComponentFailure) {
                $status = $part->status;
            }
        }

        return new ComponentFailure('component_render', status: $status, previous: $error, diagnostics: [
            'component' => $definition->id, 'version' => $definition->version, 'digest' => $definition->digest,
            'source' => FailureDiagnostics::templateLocation($error, $locator?->sources() ?? []), 'boundary' => $locator?->boundary,
        ]);
    }

    /** @param array<string,string> $headers */
    public static function failure(ComponentFailure $error, array $headers, int|string|null $pageId = null): Response
    {
        $reference = bin2hex(random_bytes(8));
        $status = $error->status === 503 ? 503 : 500;
        $cause = $error;
        while ($cause->getPrevious() !== null) {
            $cause = $cause->getPrevious();
        }
        $details = $error->diagnostics;
        $source = $details['source'] ?? null;
        $source = is_array($source) && ThemeMetadata::path($source['file'] ?? null) && is_int($source['line'] ?? null)
            && in_array($source['precision'] ?? null, ['at', 'near'], true)
            ? ['file' => $source['file'], 'line' => $source['line'], 'precision' => $source['precision']] : null;
        FailureDiagnostics::record('Annabel component', $reference, $status, $error, [
            'component' => ThemeMetadata::id($details['component'] ?? null) ? $details['component'] : null,
            'version' => ThemeMetadata::version($details['version'] ?? null) ? $details['version'] : null,
            'digest' => AssetRules::validDigest($details['digest'] ?? null) ? $details['digest'] : null,
            'boundary' => ThemeMetadata::path($details['boundary'] ?? null) ? $details['boundary'] : null,
            'source' => $source, 'cause' => get_debug_type($cause), 'exceptionLine' => $cause->getLine(),
        ]);

        return new Response('Page content is unavailable.', $status, [
            'X-Annabel-Reference' => $reference, 'X-Annabel-Error-Code' => 'content_unavailable',
            'Cache-Control' => 'private, no-store',
        ] + $headers);
    }
}
