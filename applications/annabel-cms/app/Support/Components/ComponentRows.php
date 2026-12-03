<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Generator;
use HashContext;

final class ComponentRows
{
    /** @param array{id:int|string,revision:int|string,content:string,content_document:string} $row */
    public static function appendFingerprint(HashContext $hash, array $row): void
    {
        hash_update($hash, json_encode([
            (string) $row['id'], (string) $row['revision'],
            hash('sha256', $row['content_document']), hash('sha256', $row['content']),
        ], JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return Generator<int, array{id:int|string,revision:int|string,content:string,content_document:string}> */
    public static function structured(): Generator
    {
        $after = 0;
        $limit = ComponentDocument::MAX_BYTES;
        do {
            $rows = db()->table('pages')->select(['id', 'revision'])
                ->selectRaw("CASE WHEN LENGTH(content) <= $limit THEN content END AS content")
                ->selectRaw("CASE WHEN LENGTH(content_document) <= $limit THEN content_document END AS content_document")
                ->where('id', '>', $after)->whereNotNull('content_document')->orderBy('id')->limit(16)->get();
            foreach ($rows as $row) {
                if (!is_string($row['content']) || !is_string($row['content_document'])) {
                    throw new ComponentFailure('persisted_document_size', status: 500);
                }
                $after = $row['id'];
                yield $row;
            }
        } while ($rows !== []);
    }
}
