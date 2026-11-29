# codemonster-ru/session

> [!IMPORTANT]
> This repository is read-only.
>
> Development happens in the [Annabel monorepo](https://github.com/codemonster-ru/annabel).
>
> Issues and pull requests should be opened there.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/codemonster-ru/session.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/session)
[![Total Downloads](https://img.shields.io/packagist/dt/codemonster-ru/session.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/session)
[![License](https://img.shields.io/packagist/l/codemonster-ru/session.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/session)

Session store and pluggable session handlers for PHP applications.

## Get started

Use PHP 8.2 or later and Composer 2.

```bash
composer require codemonster-ru/session
```

## Documentation

Standalone package documentation:
[docs.codemonster.net/session](https://docs.codemonster.net/session/getting-started)

Annabel framework documentation:
[Annabel getting started guide](https://docs.codemonster.net/annabel/getting-started)

## Session lifecycle

`Store::regenerateId()` keeps the session data and removes the old record by
default. Pass `false` to retain the old record. `Store::invalidate()` always
clears the data and requires the old record to be removed. A replacement cookie
is sent after its record is written. Applications that require logout to win
against concurrent requests must serialize the full session lifecycle per
incoming ID. File replacement and individual Redis commands are atomic.

Custom handlers should return an empty string for an absent session and `false`
for a failed read, write, or deletion. Failed operations fail the request when
their exception reaches the application boundary. Malformed or undecryptable
payloads raise `UnreadableSession`, which extends `RuntimeException`. A record
successfully decrypted with a previous key is rewritten using the primary key.

## Support and contributing

Read the [contribution guide](https://github.com/codemonster-ru/annabel/blob/main/CONTRIBUTING.md) before proposing a change. Report vulnerabilities through the [security policy](https://github.com/codemonster-ru/annabel/blob/main/SECURITY.md).

Licensed under the [MIT License](./LICENSE).
