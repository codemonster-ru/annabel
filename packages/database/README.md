# codemonster-ru/database

> [!IMPORTANT]
> This repository is read-only.
>
> Development happens in the [Annabel monorepo](https://github.com/codemonster-ru/annabel).
>
> Issues and pull requests should be opened there.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/codemonster-ru/database.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/database)
[![Total Downloads](https://img.shields.io/packagist/dt/codemonster-ru/database.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/database)
[![License](https://img.shields.io/packagist/l/codemonster-ru/database.svg?style=flat-square)](https://packagist.org/packages/codemonster-ru/database)

Framework-agnostic database layer with PDO connections, a fluent query builder, schema builder, migrations, seeders, and models.

## Get started

Use PHP 8.2 or later and Composer 2.

```bash
composer require codemonster-ru/database
```

## SQLite foreign keys

SQLite connections opened by the package enforce foreign keys. For an existing
database, check `PRAGMA foreign_key_check` on a copy before upgrading. An
error such as `foreign key mismatch` can indicate a missing parent key. Resolve
reported schema or data problems as part of the upgrade plan.

For the stock Framework and Skeleton profile, follow the
[SQLite upgrade procedure](SQLITE-UPGRADE.md) before starting migrations or
writers on an existing file.

## Guarding individual migrations and seeders

Pass an optional callable as the last constructor argument to
`Migrator` or `SeederRunner`. A guard approves a checkpoint by returning
normally and rejects it by throwing an exception.

```php
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\ExecutableStepAction;
use Codemonster\Database\ExecutableStepPhase;
use Codemonster\Database\Migrations\Migrator;
use Codemonster\Database\Seeders\SeederRunner;

$guard = function (
    ExecutableStepAction $action,
    ExecutableStepPhase $phase,
    ConnectionInterface $connection,
    string $identity,
    string $file,
) use ($policy): void {
    $policy->assertStepAllowed($action, $phase, $connection, $identity, $file);
};

$migrator = new Migrator($repository, $connection, $migrationPaths, $guard);
$seeder = new SeederRunner($connection, $seedPaths, $guard);
```

| Phase | When it runs |
| --- | --- |
| `BeforeLoad` | Before the loader receives the selected file. Repeated before every next file. |
| `BeforeExecute` | After the loader returns a valid instance, immediately before `up()`, `down()`, or `run()`. |
| `AfterExecute` | After the method returns successfully, before the runner does further work. |
| `BeforeHistoryWrite` | Immediately before inserting migration history or deleting it on rollback. Seeders have no history write. |

`$identity` is the basename without `.php`. `$file` is the exact path passed
to the existing loader, including the path selected when discovery finds the
same basename in multiple directories. A custom loader should load that
path. Enforce file integrity and allowed roots in the application policy.

The guard receives the runner connection at load and during rollback, the
connection supplied by the transaction at the `up()` and `run()` method
checkpoints, and the repository connection at the history checkpoint.
A custom connection that delegates the transaction to another connection
must pass that connection to the transaction callback.
Compare the underlying PDO identity or check a connection-scoped invariant
at each checkpoint as needed. Keep the guard independent of connection
configuration and avoid changing the connection from inside it.

The runner propagates the exception and stops before later steps. Checks run
at the documented boundaries. The existing transaction behavior still applies,
and effects such as MySQL DDL may already be committed. After an ambiguous
outcome, inspect the actual schema and history before starting a new run.
Migration repository initialization and status queries remain outside the
per-file checkpoints.

### Wiring native Annabel Framework commands

In Annabel Framework 1.17.1, wire the guard during application bootstrap.
Use the connection and migration repository from the container and the path
resolvers from the database console kernel. Register the native command
classes with the configured runners so the kernel dispatches to them.

```php
use Codemonster\Database\Console\Commands\MigrateCommand;
use Codemonster\Database\Console\Commands\RollbackCommand;
use Codemonster\Database\Console\Commands\SeedCommand;
use Codemonster\Database\Console\DatabaseConsoleKernel;
use Codemonster\Database\Contracts\ConnectionInterface;
use Codemonster\Database\Migrations\MigrationRepository;
use Codemonster\Database\Migrations\Migrator;
use Codemonster\Database\Seeders\SeederRunner;

$kernel = $app->make(DatabaseConsoleKernel::class);
$connection = $app->make(ConnectionInterface::class);
$repository = $app->make(MigrationRepository::class);
$migrator = new Migrator($repository, $connection, $kernel->getPathResolver(), $guard);
$seeder = new SeederRunner($connection, $kernel->getSeedPathResolver(), $guard);

$registry = $kernel->getRegistry();
$registry->register(new MigrateCommand($migrator));
$registry->register(new RollbackCommand($migrator));
$registry->register(new SeedCommand($seeder));
```

`$app` is the bootstrapped application and `$guard` is the callback defined
above. When the application uses a custom history table, wire `StatusCommand`
with the same migrator so `migrate:status` reads that history as well.

## Documentation

Standalone package documentation:
[docs.codemonster.net/database](https://docs.codemonster.net/database/getting-started)

Annabel framework documentation:
[Annabel getting started guide](https://docs.codemonster.net/annabel/getting-started)

## Support and contributing

Read the [contribution guide](https://github.com/codemonster-ru/annabel/blob/main/CONTRIBUTING.md) before proposing a change. Report vulnerabilities through the [security policy](https://github.com/codemonster-ru/annabel/blob/main/SECURITY.md).

Licensed under the [MIT License](./LICENSE).
