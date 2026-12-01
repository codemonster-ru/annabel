# Changelog

All notable changes to this project will be documented in this file.

## [2.3.0] - 2026-12-01

### Added

- Add `RenderScope::run()` to reuse source snapshots and SHA-256 digests
  across synchronous Razor engines within one operation.
- Add `RenderScope::verifySource()` for trusted locators that verify an
  independently expected digest against the bytes used by the compiler.

## [2.2.0] - 2026-11-30

### Added

- Add opt-in Razor rendering with independent final, per-capture, and
  aggregate HTML byte limits, including synchronous nested engines.
- Preserve the original output writer's source location and discard
  rejected output before reporting the limit failure.

## [2.1.1] - 2026-11-30

### Fixed

- Report original Razor template lines before, within, and after components,
  including nested, named, and default slots.
- Preserve the original exception and the known view, layout, component,
  and slot boundaries when rendering fails.
- Give different generated PHP bytes distinct cache paths, including when
  OPcache timestamp validation is disabled.
- Explain the existing RazorEngine dependency on View 2.1.0 when loading it
  with View 2.0.0. The component API continues to support View 2.0.0.

## [2.1.0] - 2026-08-12

### Added

- Added registered, prefix-owned self-closing and paired components.
- Added static, expression, and boolean component props.
- Added lazy default and named slots with nested component support.
- Added component providers, resolver contracts, and registration-aware template caching.
- Added the explicit `RenderedHtml` trust boundary for component and slot composition.
- Added template-aware diagnostics for unknown and malformed components.

### Security

- Kept ordinary props and interpolated slot values escaped while allowing only explicit
  `RenderedHtml` values to compose without double escaping.

## [2.0.0] - 2026-08-10

### Added

- Added explicit raw output with `{!! ... !!}` while keeping `{{ ... }}` escaped.
- Added `@elseif`, `@else`, `@for`, `@while`, `@switch`, `@break`, and `@continue` directives.
- Added nested layouts and sections through `@extends`, `@section`, `@endsection`, and `@yield`.
- Added explicit include data that overrides inherited template data.
- Added Razor comments, escaped at signs, and literal client-side double braces.
- Added template-aware syntax errors and strict handling of unsupported output values.

### Changed

- Replaced regular-expression directive compilation with a balanced expression parser.
- Made compiled-template publication atomic and cache invalidation content-based.
- Restored output buffers reliably when rendering fails.

### Removed

- Removed implicit exposure of all runtime variables to included templates.

## [1.1.0] - 2025-10-14

### Added

- Implemented `SupportsInspectionInterface` to allow engine introspection.
- Added `getLocator()` and `getExtensions()` methods to `PhpEngine`.
- Improved compatibility with the Annabel framework — `View` can now automatically detect and select engines by template file extension (e.g. `.razor.php`, `.php`).

## [1.0.0] - 2025-10-09

### Added

- First stable version of the Razor templating engine.
- Compatibility with the [`codemonster-ru/view`](https://github.com/codemonster-ru/view`) package.
- Directive support:
- `{{ $variable }}` — safe variable output.
- `@if` / `@endif` — conditional blocks.
- `@foreach` / `@endforeach` — loops.
- `@include` — inserting other templates.
- Caching of compiled templates.
- PHPUnit tests.
- Full README and documentation.
