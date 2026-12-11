---
title: "Getting started"
description: "First standalone usage of codemonster-ru/ssr-bridge"
order: 1
---

# Getting started

`codemonster-ru/ssr-bridge` calls a Node SSR service or local SSR process from
PHP and returns rendered HTML.

## Basic usage

Connect the bridge to an SSR process and use it to render component payloads.

```php
use Codemonster\Ssr\SsrBridge;

$bridge = new SsrBridge([
    'transport' => 'http',
    'url' => 'http://127.0.0.1:13714/render',
]);

$html = $bridge->render('Home', ['name' => 'Ada']);
```

In the default local transport, the bridge runs the CLI from the installed
`@codemonster-ru/ssr-service` npm package at
`node_modules/@codemonster-ru/ssr-service/dist/bin/cli.js`. Set `script` to
override this path when using a custom renderer.

## HTTP renderer

For HTTP transport, set `url` to the HTTP or HTTPS base URL of a renderer
you trust. The bridge sends the component and props to its `/render` endpoint.
Only successful responses are returned as HTML. Redirect responses fail
without sending a request to the redirect destination.
