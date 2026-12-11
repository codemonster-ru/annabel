# Upgrade a stock Annabel SQLite database

Use `vendor/bin/database-sqlite-upgrade` before starting the application, workers, or migration commands against the upgraded file. Only a `READY` report for the intended file admits the next step. This command covers the published Framework and Skeleton `jobs`, `failed_jobs`, and `users` migrations, the default Security `throttle_requests` table, and the stock `migrations` ledger. It also recognizes the jobs variant recorded by `2026_12_11_000001_add_reservation_token_to_jobs_table`. Custom migrations, tables, database objects, and constraint definitions require their own migration plan. MySQL remains the supported Annabel CMS deployment profile.

## Prepare a snapshot

1. Stop application and queue writers. Wait for in-flight jobs and their external effects to finish. Discard old reservation handles before any version or file switch.
2. Create and verify a restorable SQLite backup or an offline snapshot containing all committed writes. Keep the original and a verified rollback copy. In WAL mode use the SQLite backup interface or finish the checkpoint and close every connection before copying. The command refuses paths with WAL, SHM, or rollback-journal sidecars.
3. Work on a private, quiescent copy in a private local directory. Keep other processes away from the copy for the entire check or repair, including while its SHA-256 is calculated. `preflight` and the rebuild reader open this copy using SQLite's immutable read-only mode. `add-index` requires an ordinary file with one filesystem link.

## Classify and prepare the copy

```sh
vendor/bin/database-sqlite-upgrade preflight /private/upgrade/offline.sqlite
```

The command writes one JSON report with its ID, result, and applicable diagnostics. A successful inspection of an existing snapshot records its SHA-256. Reports omit row values. Verify that `state` and the SHA-256 belong to the intended file. For a new installation `state` is `fresh`. An unused path can return `fresh` without creating a database. Confirm that this is the configured location for an initial installation.

| Result | Exit | Next step |
| --- | ---: | --- |
| `READY` | 0 | Run the normal release migration and smoke check on the verified candidate copy. A conforming existing file can follow the same path without a structural repair. |
| `ADD_INDEX` | 2 | Run the separate `add-index` step, then repeat preflight. |
| `REBUILD_REQUIRED` | 3 | Review the reported stock key defects and use the separate-file rebuild. |
| `BLOCKED` | 1 | Keep the installation closed to new writers. Investigate the reported structure, keys, ledger, integrity, or data issue. |

```sh
vendor/bin/database-sqlite-upgrade add-index /private/upgrade/offline.sqlite
vendor/bin/database-sqlite-upgrade rebuild /private/upgrade/offline.sqlite /private/upgrade/rebuilt.sqlite
vendor/bin/database-sqlite-upgrade preflight /private/upgrade/rebuilt.sqlite
```

Choose the one repair path indicated by the report. `add-index` revalidates the database under a write transaction and creates only approved missing ordinary indexes. A failed operation rolls back the transaction. A repeated successful operation reports `unchanged`. Use `PRAGMA index_list` to inspect physical index names.

`rebuild` handles the exact published legacy shapes where SQLite omitted the declared `id` primary key on `jobs`, `failed_jobs`, or `users`, and the default `throttle_requests` shape whose text primary key allowed NULL. It requires unique, non-NULL IDs with the expected SQLite storage classes. It builds a separate file with foreign keys enabled and verifies the schema, row counts, values, SQLite storage classes, recorded migrations, and existing sequence high-water marks. It keeps stock indexes, including verified existing physical names, and creates the missing stock indexes. Any source ID repair or mapping requires separate approval. An earlier hidden `rowid` cannot serve as a replacement for a missing business ID in this procedure. Missing table-declared uniqueness, broken links, unknown structures, and ambiguous records block the transition.

`verified_copy` records the new file and its SHA-256. The input file stays intact. The command refuses an existing output path and does not switch the application's database path. Keep outputs private. A terminated process can leave a private `.annabel-rebuild-*` staging file. Treat any file without its successful report and matching digest as ineligible for cutover.

## Admit and switch the file

1. Verify and record the source and artifact hashes with the report. Confirm the snapshot matches the application's migration set, queue configuration, and final committed state. If the original changed after the snapshot, make a new snapshot and repeat the check and applicable repair.
2. Reopen the result and obtain `READY` again. Rehearse the normal migrations and smoke checks on a copy of that artifact. Check active and failed jobs, payload loading, IDs, attempts and timestamps, relevant data counts, `PRAGMA integrity_check`, `PRAGMA foreign_key_check`, and `PRAGMA foreign_keys` through a new application connection.
3. Rehearse restoring the original version and exact rollback copy on a separate fixture. At cutover, keep the application and workers stopped, select the verified artifact in the application configuration, and complete the migration and smoke checks before accepting writes.
4. If the switch fails before new writes are accepted, restore the original version, configuration, and original file together. Verify the file's digest and the old runtime on the rollback copy. After accepting new writes, keep both files and reconcile those writes before attempting a return. A simple file replacement can lose them.
