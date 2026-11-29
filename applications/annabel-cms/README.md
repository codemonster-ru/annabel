# Annabel CMS

> [!IMPORTANT]
> This split repository is read-only.
>
> Development happens in the [Annabel monorepo](https://github.com/codemonster-ru/annabel)
> under `applications/annabel-cms`. Issues and pull requests should be opened there.

Annabel CMS is the official modular content management system built on the
[Annabel framework](https://github.com/codemonster-ru/annabel).

## Get started

See [GitHub Releases](https://github.com/codemonster-ru/annabel-cms/releases) for published source archives.
The [secure installation guide](https://github.com/codemonster-ru/annabel/blob/main/docs/cms/installation.md)
covers the production distribution, browser and CLI installation, and upgrades.
The CMS source requires PHP 8.2 or newer. A prebuilt distribution also needs
the PHP version required by its locked Composer packages. The locally accepted
S1–S6 production candidate requires PHP 8.4.1 or newer and locks published
Session `v2.2.0`. Check the lock for the distribution
you deploy with Composer check-platform-reqs.
For a local development setup, use the [Annabel CMS workspace](https://github.com/codemonster-ru/annabel/tree/main/applications/annabel-cms)
and the commands in Development.

## Features

- Modular structure with explicit manifests, dependencies, routes, views,
  providers, and assets.
- Automatic module discovery and deterministic lifecycle management.
- Module-owned PHP, database, templates, Vue source, and build configuration.
- Authentication, role-based admin access, CSRF protection, and configurable sessions.
- Shared HTTP and console configuration for migrations and seeders.

## Module Admission

Bundled module metadata is declared in module.json. Optional modules are
staged outside the application autoloader and approved by exact artifact
digest. See [module admission and boot safety](../../docs/cms/module-admission.md)
for the internal format, operator commands, recovery and upgrade. The
local acceptance archive includes MODULE-ADMISSION.md.

## Development

Inside the Annabel monorepo:

```bash
COMPOSER=composer.dev.json composer update
npm ci
npm run build
COMPOSER=composer.dev.json composer test
COMPOSER=composer.dev.json composer analyse
```

The development manifest symlinks Annabel packages from `../../packages/*` and installs CodeMonster
UI from Packagist. Run `COMPOSER=composer.dev.json composer assets:ui` to republish the
integrity-checked token and component styles without Node.js; install and update commands run the
same publication step automatically. The npm manifest installs exact stable CodeMonster UI versions
from the npm registry.
The public `composer.json` contains stable Packagist constraints and is used by
the split repository. Rebuild and commit `public/admin/assets` and
`public/setup/assets` whenever the CMS frontend changes.

Use the root monorepo Docker environment and quality commands when changing
Annabel packages together with the CMS.

## Database

Migrations and seeders belong to the module that owns the schema. Module
database files live under `app/Modules/<Module>/database/`.

CMS installation runs the required migrations automatically. Module migrations
belong to the module installation and update lifecycle, not to a separate
manual user step. Use the framework console only for development, CI, or
maintenance tasks.

## Deployment

S2 installation was qualified on a single host with local files and
MySQL 8.4/InnoDB. See the secure installation guide for the accepted profile
and the remaining deployment checks.

## Support and contributing

Read the [contribution guide](https://github.com/codemonster-ru/annabel/blob/main/CONTRIBUTING.md) before proposing a change. Report vulnerabilities through the [security policy](https://github.com/codemonster-ru/annabel/blob/main/SECURITY.md).

## License

[MIT](https://github.com/codemonster-ru/annabel-cms/blob/main/LICENSE)
