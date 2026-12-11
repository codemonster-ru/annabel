# Annabel

[![Tests status on main](https://github.com/codemonster-ru/annabel/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/codemonster-ru/annabel/actions/workflows/tests.yml?query=branch%3Amain)

Annabel is a lightweight PHP framework for building web applications. It provides
routing, middleware, service providers, and views, with packages for database access,
queues, and scheduled tasks.

[Get started](#get-started) · [Documentation](https://docs.codemonster.net/annabel/getting-started) · [Packages](#packages)

## Get started

Use PHP 8.2 or later and Composer 2. Create an application from the official starter.

```bash
composer create-project codemonster-ru/annabel-skeleton my-app
```

Follow the [first application guide](https://docs.codemonster.net/annabel/getting-started)
to configure `.env` and start the local server. For a custom application structure,
see [direct framework installation](https://docs.codemonster.net/annabel/installation#direct-framework-install).

## Packages

| Package | Packagist | Use |
| --- | --- | --- |
| [`codemonster-ru/annabel`](packages/framework/README.md) | [![Annabel version](https://img.shields.io/packagist/v/codemonster-ru/annabel)](https://packagist.org/packages/codemonster-ru/annabel) | Framework for PHP applications |
| [`codemonster-ru/annabel-skeleton`](skeleton/annabel-skeleton/README.md) | [![Annabel Skeleton version](https://img.shields.io/packagist/v/codemonster-ru/annabel-skeleton)](https://packagist.org/packages/codemonster-ru/annabel-skeleton) | Starter for a new Annabel application |

## Structure

```text
packages/
  api-resource/ codemonster-ru/api-resource
  framework/   codemonster-ru/annabel
  support/     codemonster-ru/support
  http/        codemonster-ru/http
  http-client/ codemonster-ru/http-client
  router/      codemonster-ru/router
  view/        codemonster-ru/view
  view-php/    codemonster-ru/view-php
  view-ssr/    codemonster-ru/view-ssr
  razor/       codemonster-ru/razor
  cache/       codemonster-ru/cache
  config/      codemonster-ru/config
  env/         codemonster-ru/env
  events/      codemonster-ru/events
  database/    codemonster-ru/database
  datetime/    codemonster-ru/datetime
  session/     codemonster-ru/session
  auth/        codemonster-ru/auth
  filesystem/  codemonster-ru/filesystem
  validation/  codemonster-ru/validation
  logging/     codemonster-ru/logging
  mail/        codemonster-ru/mail
  queue/       codemonster-ru/queue
  scheduler/   codemonster-ru/scheduler
  errors/      codemonster-ru/errors
  security/    codemonster-ru/security
  dumper/      codemonster-ru/dumper
  ssr-bridge/  codemonster-ru/ssr-bridge

skeleton/
  annabel-skeleton/ codemonster-ru/annabel-skeleton

applications/
  annabel-cms/ codemonster-ru/annabel-cms
```

`packages/` contains reusable libraries published as package splits.
`skeleton/` contains starter project templates, not maintained applications.
`applications/` contains maintained applications and products.

The framework package `codemonster-ru/annabel` lives in `packages/framework`.
The application skeleton lives in `skeleton/annabel-skeleton`.
The official CMS lives in `applications/annabel-cms`.

## Development

The root `composer.json` declares path repositories for `packages/*`. Package
manifests are kept inside their package directories so they can still be
published as independent Composer packages.

Architecture and release rules:

- [Architecture](maintenance/ARCHITECTURE.md)
- [Release policy](maintenance/RELEASE.md)

Run the full release gate before tagging or splitting packages:

```bash
composer quality
```

## Package Splits

`Split Packages` validates the package subtrees and mirror refs without writing
to package repositories. Merging to Annabel's `main` runs this validation.
Package mirrors are publishing targets. Make code changes in this monorepo.

The manual `Package Publisher` workflow has separate branch and stable operations.
Packagist `dev-main` follows the last explicitly published mirror branch.
A stable release uses a package-scoped monorepo tag such as `framework/v1.15.0`
and a matching mirror tag such as `v1.15.0`. The branch stays at its last
approved revision unless a separate branch publication advances it.

Composer sources stay on their existing mirrors. For example,
`codemonster-ru/annabel` uses `codemonster-ru/annabel-framework`. See the
[release policy](maintenance/RELEASE.md) for owner approval, publishing,
and the migration from the old Split workflow.

## Annabel CMS

Install and test the CMS against symlinked monorepo packages:

```bash
composer install:cms
composer test:cms
composer analyse:cms
```

The public CMS manifest uses stable Packagist constraints. Its
`composer.dev.json` is reserved for monorepo development.

See the [CMS architecture documentation](docs/cms-architecture.md) for the
architecture baseline, audit, registers, and development roadmap.

The [Stage 10 checkpoint](docs/cms/stage-10-checkpoint.ru.md) records the
freeze and current qualification status. [Distribution Server](applications/codemonster-distribution/OPERATIONS.md)
ships from this monorepo and starts on demand using its own reference profile.

## Docker

Start the CMS and Skeleton from the monorepo root.

```bash
docker compose up -d --build cms-https skeleton
```

Compose starts both applications with one MySQL server. The CMS uses HTTPS on
loopback and encrypted file sessions. The first start builds the images and
installs the Composer dependencies.

| Service | URL |
| --- | --- |
| Skeleton | http://localhost:8000 |
| Annabel CMS | https://localhost:8001 |
| Annabel CMS admin | https://localhost:8001/admin/login |

MySQL is published on `3307`. Skeleton and CMS use separate databases on that
server so their `users`, `migrations`, and other application tables cannot
collide.

The `skeleton` service installs the skeleton with `skeleton/annabel-skeleton/composer.dev.json`,
which points Composer at the local packages in this monorepo. Development
dependencies are symlinked from `packages/*`, so changes in packages are visible
in the browser without publishing them first.

The `cms` service uses `applications/annabel-cms/composer.dev.json`, so its
Annabel dependencies are also symlinked from `packages/*`.

The CMS stores its installation state in the `cms-runtime` volume. For a fresh
database, run the standard Setup CLI once with a private password file.

```bash
docker compose exec -T cms php bin/setup install --accept-license local-admin local-admin@example.test < /path/to/private-password
```

Copy the public certificate to verify the local HTTPS endpoint.

```bash
mkdir -p var
docker compose cp cms:/run/annabel-cms-tls/cert.pem var/cms-dev-cert.pem
curl --cacert var/cms-dev-cert.pem https://localhost:8001/
```

The root Compose file also defines optional asset watchers. If phpMyAdmin is
still running from an earlier checkout, stop that container first.

```bash
docker compose --profile db-admin stop phpmyadmin
```

Start phpMyAdmin on demand from the host with the `db-admin` profile.

```bash
docker compose --profile db-admin up -d phpmyadmin
```

Open <http://127.0.0.1:8080> and sign in with your development database
credentials. Set `PHPMYADMIN_PORT` to use another loopback port.

Default development database credentials:

```text
server: db
username: annabel
password: annabel
skeleton database: annabel
CMS database: annabel_cms
```

Install and test a package from inside the container:

```bash
docker compose run --rm php composer --working-dir=packages/framework config repositories.monorepo '{"type":"path","url":"../*","canonical":true,"options":{"symlink":true}}'
docker compose run --rm php composer --working-dir=packages/framework update --prefer-dist
docker compose run --rm php composer --working-dir=packages/framework test
```

Stop both applications and keep their volumes.

```bash
docker compose stop
```

## Support and contributing

Follow the [contribution guide](./CONTRIBUTING.md) to propose changes. Report vulnerabilities through the [security policy](./SECURITY.md).

Report bugs or propose changes in [GitHub Issues](https://github.com/codemonster-ru/annabel/issues).
See [Development](#development) for monorepo checks.

Part of [CodeMonster](https://github.com/codemonster-ru). Licensed under the [MIT License](./LICENSE).
