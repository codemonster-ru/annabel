<?php

namespace AnnabelExtension\Example\Demo;

use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Assets\AssetScope;
use Codemonster\Http\Response;

final class Screen
{
    public function index(): Response
    {
        $assets = app(AssetRuntime::class);
        $tags = $assets->configured() ? $assets->tags(AssetScope::Public, 'module/example/demo:script', 'core/pages:forms') : null;

        return new Response(view('example--demo::demo', ['value' => 'S3 reference module', 'tags' => $tags]), 200, [
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'none'; object-src 'none'; base-uri 'none'; form-action 'self'",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
