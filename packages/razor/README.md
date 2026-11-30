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

## Diagnostics and compiled caches

Razor reports the authored view and source location for compiler failures and
for PHP errors with an unambiguous generated line. A reported `near` location
identifies an enclosing template boundary. Some generated code combines
several source locations. An exception created outside the render may also
lack a template frame. In those cases Razor reports the boundary or file
that it can establish. The original exception remains available through
`getPrevious()`. Keep diagnostic paths and traces in private logs.

Compiled cache format 4 derives the filename from the compiler generation,
source bytes, canonical source path, and component cache signature. Upgrades
and source edits create new paths, so OPcache can keep timestamp validation
disabled. Leave the old private cache intact while earlier workers still use
it, then retire it with the old release.

## Support and contributing

Read the [contribution guide](https://github.com/codemonster-ru/annabel/blob/main/CONTRIBUTING.md) before proposing a change. Report vulnerabilities through the [security policy](https://github.com/codemonster-ru/annabel/blob/main/SECURITY.md).

Licensed under the [MIT License](./LICENSE).
