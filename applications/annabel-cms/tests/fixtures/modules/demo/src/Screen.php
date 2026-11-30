<?php

namespace AnnabelExtension\Example\Demo;

use Codemonster\Http\Response;

final class Screen
{
    public function index(): Response
    {
        return new Response(view('example--demo::demo', ['value' => 'S3 reference module']));
    }
}
