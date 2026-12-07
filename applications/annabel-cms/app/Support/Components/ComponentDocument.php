<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Cms\Support\Media\MediaStorage;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Cms\Support\Themes\ThemeMetadata;
use RuntimeException;
use stdClass;

final class ComponentDocument
{
    public const MAX_BYTES = 262144;
    public const TRANSPORT_BYTES = 524288;
    public const HTML_BYTES = 1048576;

    public static function decode(string $raw): stdClass
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new ComponentFailure('document_size');
        }
        try {
            $document = StrictJson::decode($raw, 24);
        } catch (RuntimeException $error) {
            throw new ComponentFailure('document_json', previous: $error);
        }
        ComponentSchema::shape($document, ['version', 'blocks'], [], 'content_document');
        if ($document->version !== 1 || !is_array($document->blocks) || count($document->blocks) > 128) {
            throw new ComponentFailure('document_version_or_count');
        }
        $remaining = 8192;
        self::countNodes($document, $remaining);

        return $document;
    }

    public static function validate(string $raw, ComponentRegistry $registry): stdClass
    {
        $document = self::decode($raw);
        $ids = [];
        $blocks = [];
        foreach ($document->blocks as $block) {
            ComponentSchema::shape($block, ['id', 'type', 'schemaVersion', 'data', 'settings'], [], 'content_document.blocks');
            $id = $block->id;
            if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $id)
                || isset($ids[$id]) || !ThemeMetadata::id($block->type)
            ) {
                throw new ComponentFailure('invalid_instance_identity');
            }
            $ids[$id] = true;
            $definition = $registry->get($block->type);
            $at = 'content_document.blocks.' . $id;
            if ($block->schemaVersion !== $definition->instanceSchemaVersion) {
                throw new ComponentFailure('instance_schema_version', $at);
            }
            $nodes = 0;
            $data = ComponentSchema::object($definition->dataSchema->fields, $block->data, $at . '.data', $nodes);
            $settings = ComponentSchema::object($definition->settingsSchema->fields, $block->settings, $at . '.settings', $nodes);
            self::validateActions($block->type, $data, $at . '.data');
            if ($block->type === MediaLibrary::COMPONENT && !MediaStorage::validId($data->mediaId ?? null)) {
                throw new ComponentFailure('media_invalid_reference', $at . '.data.mediaId');
            }
            $canonical = (object) ['id' => $id, 'type' => $block->type, 'schemaVersion' => $block->schemaVersion,
                'data' => $data, 'settings' => $settings];
            if (strlen(self::encode($canonical)) > 131072) {
                throw new ComponentFailure('instance_size', $at);
            }
            $blocks[] = $canonical;
        }
        $canonical = (object) ['version' => 1, 'blocks' => $blocks];
        if (strlen(self::encode($canonical)) > self::MAX_BYTES) {
            throw new ComponentFailure('canonical_document_size');
        }

        return $canonical;
    }

    public static function projection(stdClass $document, ComponentRegistry $registry): string
    {
        $blocks = [];
        foreach ($document->blocks as $block) {
            $fields = [];
            foreach ($registry->get($block->type)->dataSchema->fields as $field) {
                $value = $block->data->{$field->key} ?? null;
                if ($value !== null) {
                    $fields[] = $field->type === 'richText' ? RichText::plain($value) : self::plain($value);
                }
            }
            $blocks[] = implode("\n", $fields);
        }
        $projection = implode("\n\n", $blocks);
        if (strlen($projection) > self::MAX_BYTES) {
            throw new ComponentFailure('projection_size');
        }

        return $projection;
    }

    public static function persisted(string $raw, string $projection, ComponentRegistry $registry): stdClass
    {
        try {
            $document = self::validate($raw, $registry);
            if (self::projection($document, $registry) !== $projection || self::encode($document) !== $raw) {
                throw new ComponentFailure('persisted_representation_mismatch');
            }
        } catch (ComponentFailure $error) {
            if ($error->status === 503) {
                throw $error;
            }
            throw new ComponentFailure($error->getMessage(), $error->field, 500, $error);
        }

        return $document;
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function countNodes(mixed $value, int &$remaining): void
    {
        if (--$remaining < 0) {
            throw new ComponentFailure('document_node_limit');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $child) {
                self::countNodes($child, $remaining);
            }
        }
    }

    private static function plain(mixed $value): string
    {
        if (is_array($value) || $value instanceof stdClass) {
            $items = [];
            foreach ($value as $item) {
                if ($item !== null) {
                    $items[] = self::plain($item);
                }
            }

            return implode("\n", $items);
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    private static function validateActions(string $type, stdClass $data, string $path): void
    {
        if ($type === 'annabel/hero') {
            self::actionPair($data, $path);
        } elseif ($type === 'annabel/features') {
            foreach ($data->items as $index => $item) {
                self::actionPair($item, $path . '.items.' . $index);
            }
        }
    }

    private static function actionPair(stdClass $data, string $path): void
    {
        if (isset($data->actionLabel) !== isset($data->actionUrl)) {
            throw new ComponentFailure('action_pair_required', $path . (isset($data->actionLabel) ? '.actionUrl' : '.actionLabel'));
        }
    }
}
