---
title: "Getting started"
description: "First standalone usage of codemonster-ru/queue"
order: 1
---

# Getting started

`codemonster-ru/queue` provides sync, database, and Redis queues, job contracts,
failed job storage, and workers.

## Basic usage

Create a queue connection, dispatch a job, and run a worker to process it.

```php
use Codemonster\Queue\Contracts\JobInterface;
use Codemonster\Queue\SyncQueue;

final class SendWelcomeEmail implements JobInterface
{
    public function handle(): void
    {
        // Send mail.
    }
}

$queue = new SyncQueue();
$queue->push(new SendWelcomeEmail());
```

## Testable timestamps

Database and Redis queues, failed-job retries, and `QueueManager` accept a
PSR-20 clock. Annabel injects its registered application clock automatically.

```php
use Codemonster\DateTime\FrozenClock;
use Codemonster\Queue\DatabaseQueue;

$clock = new FrozenClock(new \DateTimeImmutable('2026-06-09 10:15:00 UTC'));
$queue = new DatabaseQueue($connection, clock: $clock);
```

## SQL reservations

Every database claim stores a new reservation token with the attempt. Only the
object bound to the current token can delete, release, or fail that reservation.
Use the original object returned by `pop()` for settlement because copies and
clones do not carry the reservation. Releasing a job clears its token. Lease
expiry allows another worker to claim the job and get a new token. Job
handlers should tolerate repeat execution when a worker exceeds the lease or
exits before acknowledging the job.

Calling `pop()` in a transaction is supported. Work that requires a committed
claim should start after commit. If the transaction or savepoint rolls back,
its reservation object has no effect on a later claim, even when the job ID,
attempt number, and reservation time are the same.

Failing the current reservation moves the job to failed storage in one
transaction on SQLite or MySQL with InnoDB tables. When the caller already has
a transaction open on that connection, the move becomes durable on caller
commit. DatabaseQueue subclasses that override `restore()` must return a fresh
handle for the claimed job. Delegating settlement to the queue's protected
methods uses the same reservation check.

## Upgrade SQL queues

1. Inventory all live job tables and the processes that claim, settle, retry,
   enqueue, or delete jobs. Stop those processes, including scheduled commands
   and supervisor restarts, and let current work finish. Take a verified backup
   of the live and failed tables and their migration history.
2. For an existing SQLite database using stock Framework or Skeleton migrations,
   keep writers stopped and make a private offline copy of the complete database
   from the verified backup. Before any migration writes, run
   `vendor/bin/database-sqlite-upgrade preflight <offline.sqlite>` on the exact
   candidate file and require `READY`. If it reports a problem, apply only the
   supported repair or rebuild procedure and repeat preflight on the resulting
   candidate. Stop if it cannot reach `READY`. If the tool is missing, wait for
   the compatible Database package or coordinated release. Custom SQLite
   schemas require their own migration plan. See the Database package's
   `SQLITE-UPGRADE.md` for preflight, repair, and cutover checks.
   [SQLite upgrade tooling in PR #60](https://github.com/codemonster-ru/annabel/pull/60)
3. Run the additive migration for each live table while the writers are
   stopped. For existing stock SQLite, migrate only the offline candidate that
   returned `READY`. Framework applications publish the new migration using
   `php vendor/bin/annabel vendor:publish --tag=queue-migrations` and apply it
   with `php vendor/bin/annabel migrate`. The Skeleton includes the same
   migration. CMS applies its separate `cms_password_reset_jobs` migration
   through the bundled migration path under application maintenance.
   For a custom table, include the equivalent of
   `ALTER TABLE <live_jobs> ADD COLUMN reservation_token VARCHAR(32) NULL`
   in the application's migration plan. SQLite may use its equivalent TEXT
   column. Keep the existing primary key and transactional storage.
4. Verify the migration history, the nullable column, and live and failed row
   counts before restarting. For existing stock SQLite, reopen the migrated
   file and complete the integrity, foreign-key, and queue smoke checks in
   `SQLITE-UPGRADE.md` before cutover. The migration leaves existing data and
   lease times in place. A legacy reservation with a NULL token can be reclaimed
   when its lease expires. A new SQL queue refuses claims, inserts, or failed
   retries against a live table missing the column.
5. Start only workers and writers running the compatible release and verify
   claim and settlement. Old binaries can still write the additive schema and
   their workers can settle jobs without checking the token. Running both
   worker versions against the same table is unsupported.

For a binary rollback, stop new workers and writers, retire their handles, and
keep the additive column, data, and migration history. Resume old workers only
with explicit acceptance of their previous settlement behavior. The migration
refuses schema rollback. If a MySQL migration is interrupted, reconcile the
physical schema and migration history through the application's recovery
procedure before reopening writers. Before restoring a database snapshot, stop
all workers and discard every handle obtained before the restore since the
snapshot can restore tokens those handles already hold.
