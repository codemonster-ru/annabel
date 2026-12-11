# codemonster-ru/logging

> [!IMPORTANT]
> This repository is read-only.
>
> Development happens in the [Annabel monorepo](https://github.com/codemonster-ru/annabel).
>
> Issues and pull requests should be opened there.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/codemonster-ru/logging.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/logging)
[![Total Downloads](https://img.shields.io/packagist/dt/codemonster-ru/logging.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/logging)
[![License](https://img.shields.io/packagist/l/codemonster-ru/logging.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/logging)

PSR-3 file logging primitives and logger manager for PHP applications.

## Get started

Use PHP 8.2 or later and Composer 2.

```bash
composer require codemonster-ru/logging
```

## Upgrade to 2.0

FileLogger substitutes scalar and null context values into message placeholders.
Object placeholders stay unchanged. JSON context describes objects by class and
resources by type, including objects nested in arrays. FileLogger leaves object
properties and conversion methods untouched. A throwable passed under the
`exception` key retains its class, message, file and line fields. The message
argument itself still accepts both strings and `Stringable` objects.

Arrays retain their keys. Recursive or oversized structures reach the
`[context limit]` marker within 32 nested array levels or 4096 values per
top-level field. Non-finite numbers become JSON null and invalid UTF-8 bytes
become replacement characters in the JSON suffix.

Before changing the Composer constraint to `^2.0`, convert any object context
that needs custom text or selected properties to a string, scalar or array
at the call site. Update log consumers that rely on the previous JSON object
or placeholder output. Existing log files require no conversion.

## Documentation

Standalone package documentation:
[docs.codemonster.net/logging](https://docs.codemonster.net/logging/getting-started)

Annabel framework documentation:
[Annabel getting started guide](https://docs.codemonster.net/annabel/getting-started)

## Support and contributing

Read the [contribution guide](https://github.com/codemonster-ru/annabel/blob/main/CONTRIBUTING.md) before proposing a change. Report vulnerabilities through the [security policy](https://github.com/codemonster-ru/annabel/blob/main/SECURITY.md).

Licensed under the [MIT License](./LICENSE).
