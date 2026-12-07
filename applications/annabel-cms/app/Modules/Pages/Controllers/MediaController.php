<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Pages\Controllers;

use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Http\Response;

final readonly class MediaController
{
    public function __construct(private MediaLibrary $media)
    {
    }

    public function show(string $id): Response
    {
        return $this->media->serve($id, published: true);
    }
}
