# Build an Annabel CMS theme

Use Razor 2.1.0 and published UI Razor 2.0.0. Reserve a stable vendor/name
identity, then write a `theme.json` and the three required views. Copy
[Minimal](../../applications/annabel-cms/tests/fixtures/themes/minimal)
for a complete example using only the shared UI styles. Copy
[Fieldnotes](../../applications/annabel-cms/tests/fixtures/themes/fieldnotes)
for a separate Home, partial, EN/RU catalogues, settings and declared
CSS and JavaScript. Its Home enhances a native Razor checkbox using the
published Vanilla forms Runtime from the same generation. These are
independent fixtures and enter the runtime
only after operator admission. The built-in
[System theme](../../applications/annabel-cms/resources/themes/system)
defines the initial public appearance.

Use the public Razor bindings. For example, the page controls structure
and escaping while the CMS controls visibility and status.

```html
@extends('layout.default')
@section('content')
    <cm-card element="article">
        <razor-slot name="header"><h1>{{ $page->title }}</h1></razor-slot>
        <p class="article-text">{{ $page->content->text }}</p>
    </cm-card>
@endsection
```

Set `white-space: pre-line` for the text class in an external stylesheet.
Require assets before calling `$assets->head()` in the layout. Return a
single accessible document with `@yield('content')` in the main landmark.
Use the theme context for presentation only. Localize theme text and
labels, and preserve the site's declared content language. Escape the
result of translations and settings. For a localized fragment, set its
language to `$texts->localeFor($key)` when available.

Prebuild CSS and JavaScript and include their relative resources in the
manifest. Recompute SHA-256 when bytes change. Theme selectors should
target their own `data-theme-id` and use canonical UI tokens. Settings may
choose predefined palette classes/attributes while strict public CSP
remains enabled. Design and test the ordinary page without JavaScript.
Fieldnotes uses a native disclosure and changes its prompt with a
Home-only module.

Keep provider registration and business logic in CMS modules. Only use
literal local partial and layout names. The supported author bindings
and constraints are in [ANN-004](theme-standard.md). Coordinate admission,
publication and verification with the [operator guide](theme-operations.md).
