<?php

namespace Codemonster\Cms\Support;

use Codemonster\Http\Request;
use Codemonster\Http\Response;

final class WriteRevision
{
    public static function expected(Request $request): ?int
    {
        $value = $request->input('revision');
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $revision = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($revision) ? $revision : null;
    }

    public static function required(): Response
    {
        return Response::json([
            'message' => 'Reload the record before making this change.',
            'code' => 'revision_required',
            'errors' => ['revision' => ['A valid record revision is required.']],
        ], 422);
    }

    public static function conflict(): Response
    {
        return Response::json([
            'message' => 'The record changed. Reload it before saving.',
            'code' => 'revision_conflict',
        ], 409);
    }
}
