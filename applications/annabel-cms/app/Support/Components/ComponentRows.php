<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Components;

use Generator;

final class ComponentRows
{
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
