# codemonster-ru/razor

> [!IMPORTANT]
> This repository is read-only.
>
> Development happens in the [Annabel monorepo](https://github.com/codemonster-ru/annabel).
>
> Issues and pull requests should be opened there.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/codemonster-ru/razor.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/razor)
[![Total Downloads](https://img.shields.io/packagist/dt/codemonster-ru/razor.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/razor)
[![License](https://img.shields.io/packagist/l/codemonster-ru/razor.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/razor)

Razor-like template engine for PHP applications.

Razor 2.1 adds registered server-rendered components with typed provider contracts, props, lazy
default and named slots, nested composition, and an explicit trusted-HTML boundary.

## Get started

Use PHP 8.2 or later and Composer 2.

```bash
composer require codemonster-ru/razor
```

## Documentation

Standalone package documentation:
[docs.codemonster.net/razor](https://docs.codemonster.net/razor/getting-started)

Annabel framework documentation:
[Annabel getting started guide](https://docs.codemonster.net/annabel/getting-started)

## View compatibility

The package accepts View `^2.0` on PHP 8.2 through 8.5. The component registry,
component contracts, render context, and trusted HTML types work with View
2.0.0. They can be loaded without instantiating a view engine.

`RazorEngine` implements View's `SupportsInspectionInterface`, introduced in
View 2.1.0. Rendering through RazorEngine, including Framework and UI Razor
consumers, requires at least View 2.1.0. This requirement already applied to
Razor 2.1.0. Loading RazorEngine with View 2.0.0 raises an `Error` naming the
required version.

For an independent checkout using the published Composer repositories,
the lowest profile selects View 2.0.0 and exercises the supported components,
compiler, and the engine's unsupported-version diagnostic. Run the full
suite at the engine minimum and highest compatible dependencies.

```sh
composer update --prefer-lowest --prefer-stable
vendor/bin/phpunit tests/Components
vendor/bin/phpunit tests/ViewCompatibilityTest.php

composer update --prefer-lowest --prefer-stable --with=codemonster-ru/view:2.1.0
vendor/bin/phpunit

composer update
vendor/bin/phpunit
```

## Bounded rendering

Call `renderBounded` when the application needs an explicit HTML byte budget:

```php
use Codemonster\Razor\RenderLimits;

$html = $engine->renderBounded('page', new RenderLimits(
    finalBytes: 1_048_576,
    bufferBytes: 1_048_576,
    aggregateBytes: 8_388_608,
), ['title' => 'Example']);
```

- `finalBytes` limits the returned HTML after applying every layout. Zero
  allows an empty response. Rendering a section or moving it into a layout
  leaves the final count equal to bytes actually present in the returned HTML.
- `bufferBytes` limits each template, section, and evaluated lazy slot.
  `aggregateBytes` limits cumulative bytes accepted by all such captures in
  the operation, including a fragment written into another capture. Reusing
  a fragment counts each actual write. Unused lazy slots consume no budget.
  The capture limits must be positive. Every limit is inclusive.
- Synchronous nested Razor engines inherit the capture budgets, including
  consumers calling ordinary `render()` inside a component. An explicit
  nested `renderBounded()` adds child limits while also charging its writes
  to its parent. Catching a nested exception leaves an exceeded parent budget
  failed. Outside a bounded operation `render()` remains unchanged.
- A limit failure throws a `RazorException` with `OutputLimitExceeded` either
  as the exception or in its `getPrevious()` chain. Its `limit` is `final`,
  `buffer`, or `aggregate`, and `maxBytes` is the limit exceeded. Capture
  failures retain the first writer's source location where Razor can map it.
  The engine closes its own buffers before surfacing the failure. The caller
  must send the returned HTML only after successful rendering.

Razor captures every PHP output write with a one-byte flush threshold.
The handler records the first rejected write, discards it and discards any
following writes for that budget. Razor defers the exception until control
reaches a capture boundary it manages. Trusted PHP can continue executing
until that boundary. The API provides no CPU or elapsed-time limit.
Throwing from a PHP output handler can forward its original bytes to the
caller's output, which is why the handler only records the failure.

The capture limits apply to retained HTML payload. They provide no guarantee
for total peak PHP memory. A PHP expression can allocate a large string
before writing it. PHP can also allocate temporary space for a whole write
before invoking the handler.
Allocator overhead, temporary copies, application or provider allocations,
and output into unmanaged buffers remain outside the byte budgets. Keep
template and component execution synchronous and leave the output buffer
stack under Razor's control. PHP shares the output stack between Fibers, so
concurrent renders or suspension across Fiber switches are unsupported.
This API does not provide a sandbox for trusted PHP.

Bounded and ordinary rendering use the same generated PHP. They can use
the same compiled cache, including with OPcache timestamp checks disabled.

## Explicit source snapshots

Use `RenderScope::run()` around one synchronous page or preview operation
when it renders the same templates through several calls or engines:

```php
use Codemonster\Razor\RenderScope;

$html = RenderScope::run(static function () use ($engine, $limits): string {
    return $engine->renderBounded('header', $limits)
        . $engine->renderBounded('body', $limits);
});
```

The scope captures the bytes of each canonical local source file on first
read. Includes, layouts, section/slot bodies and other Razor engines called
by the operation use those same bytes if their locator still resolves the
same file. Lookups and compiled cache marker checks still run. The compiler
keeps separate cache identities for each source path and compiler/component
policy. Each call still executes its template with its own data and budgets.

A trusted locator can call `RenderScope::verifySource($canonicalPath, $sha256)`
after validating the path and its ownership. The method compares the
independently expected digest with the same bytes the compiler will use.
Each call compares its own expected digest. A previous successful check
grants no authority to a second caller. Outside a scope the method hashes the
file directly. It returns false if the file cannot be read or the digest
does not match. The locator remains responsible for the error it reports.

A successful snapshot stays fixed until the closure returns or throws.
Changes to bytes at the same path are observed in the next scope. If a
locator or the compiler can no longer resolve a file, rendering stops.
A failed read does not create a snapshot. An explicit nested scope starts
with its own snapshots and restores the outer scope on exit. Render one
request and one trust context per scope. Open separate scopes for public
and preview operations. No source bytes carry over between requests in a
long-lived process.

Regular rendering outside the scope keeps the existing freshness behavior.
A scope retains one copy of the source bytes per file until it ends. The
output limits do not bound that memory. This API is for synchronous
execution outside PHP Fibers. Starting a scope in a Fiber raises a
`LogicException`, and ordinary rendering in a Fiber does not use the
main execution's source scope.

## Diagnostics and compiled caches

Razor reports the authored view and source location for compiler failures and
for PHP errors with an unambiguous generated line. A reported `near` location
identifies an enclosing template boundary. Some generated code combines
several source locations. An exception created outside the render may also
lack a template frame. In those cases Razor reports the boundary or file
that it can establish. The original exception remains available through
`getPrevious()`. Keep diagnostic paths and traces in private logs.

Compiled cache format 4 derives the filename from the compiler generation,
canonical source path, component cache signature, and source bytes. Scoped
renders use a separate key format with the snapshot digest in place of
the source bytes. Both formats verify the compiled marker before reuse.
Upgrades and source edits create new paths, so OPcache can keep timestamp
validation disabled. Leave the old private cache intact while earlier workers
still use it, then retire it with the old release.

## Support and contributing

Read the [contribution guide](https://github.com/codemonster-ru/annabel/blob/main/CONTRIBUTING.md) before proposing a change. Report vulnerabilities through the [security policy](https://github.com/codemonster-ru/annabel/blob/main/SECURITY.md).

Licensed under the [MIT License](./LICENSE).
