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
    'url' => 'http://127.0.0.1:13714',
]);

$html = $bridge->render('Home', ['name' => 'Ada']);
```

Set `url` to the base URL of a renderer you trust with the component payload.
The bridge appends `/render` to this URL.

In the default local transport, the bridge runs the CLI from the installed
`@codemonster-ru/ssr-service` npm package at
`node_modules/@codemonster-ru/ssr-service/dist/bin/cli.js`. Set `script` to
override this path when using a custom renderer.

## HTTP renderer

For HTTP transport, set `url` to the HTTP or HTTPS base URL of a renderer
you trust. The bridge sends the component and props to its `/render` endpoint.
Only successful responses are returned as HTML. Redirect responses fail
without sending a request to the redirect destination.

## Local renderer limits

Local rendering accepts three positive integer settings.

| Setting | Default | Scope |
| --- | ---: | --- |
| `local_timeout_ms` | 10,000 | Runtime of the renderer in milliseconds, including transfer of its input and output |
| `local_max_input_bytes` | 4,194,304 | Encoded JSON payload |
| `local_max_output_bytes` | 8,388,608 | Combined renderer stdout and stderr |

These settings accept values from 1 through 2,147,483,647. Limit failures
throw a `RuntimeException` and return no partial HTML. The input limit applies
after JSON encoding. The output limit applies to accepted renderer bytes.
Runtime buffers and PHP memory use are separate from that limit.

PHP needs access to a writable temporary directory. PHP waits for the Node
launcher, which enforces the deadline while running the direct renderer and
waits for that process to exit. Launcher startup, stalls in PHP or the
launcher, and operating-system delays are outside the renderer deadline.
Custom renderers must manage processes they start themselves. Ordinary
renderer failures throw `Local SSR failed.` without the renderer's diagnostics,
which may contain rendered data.
