# Operate an ANN-006 module

Use the [S3 deployment profile](module-admission.md), the existing
[installation procedure](installation.md) and release-controlled locks.
Keep the operator, FPM and ingress write boundaries when provisioning
extensions, assets and module render caches. Apply the additive
`module_table_owners` migration through the bundled deployment migration path.

1. Copy the reviewed tree into `extensions/candidates/HANDLE`.
   Check its requirements and paths. Compare `php bin/modules digest HANDLE`
   with the reviewed digest and admit the exact tree with
   `php bin/modules admit HANDLE SHA256`. Record ID, version, digest and
   the proposed exact activation target.
2. Stage the matching release and trusted configuration. Use
   `php bin/assets publish STORE ADMITTED_DIGEST…`, `check` and `activate`
   for the pinned generation, and
   [component enrollment](component-operations.md) for a selected owner.
   Preserve an earlier ready generation for existing URLs and rollback.
3. Record the last committed deployment checkpoint. Drain ingress and stop
   all writers before taking a matched backup of DB, release, config, catalog,
   Setup receipt and private state, asset generation, theme and component pins.
4. Use Admin Modules with recent superadministrator confirmation. For the
   managed ANN-007 flow, prepare the exact plan while the CMS is open, close
   the operation's writer fence, and bind the matched backup. Apply schema
   for that operation before explicit enable. Reserve
   `CMS_MODULE_SCHEMA_MAINTENANCE=true` for the older S3 maintenance flow.
   This flag also stops Public runtime while enabled. Grant retirement and
   resumption stay under S1. [Operations and recovery](extension-lifecycle-recovery.md)
5. Check the installed version, digest, schema and applicable reference
   inventory, close maintenance, restart FPM with fresh private render
   caches and run readiness before opening ingress.
6. Disable only after dependents and ANN‑005 references are resolved.
   Uninstall removes the record and grants. Preserve owned tables, rows,
   schema claims and migration history. Reinstalling the same module
   identity preserves the existing seeded row.

An ambiguous MySQL DDL outcome leaves a pending fence and controlled
runtime failure. Preserve evidence and keep writers stopped. For rollback,
take a final evidence backup if safe and restore the verified matching set
from the declared recovery point. Account for every committed write after
that point before approval to reopen. If a rollback needs data transformation
or replay that cannot be proven from the known snapshot, stop for review.
Do not rerun pending DDL or use automatic migration down as recovery.

Use [Stage 8 acceptance](module-acceptance.md) for coverage. Mirror
publication, commercial deployment and distribution are separate decisions.
When comparing releases, preserve an exact copy of each admitted fixture and
match installed state, route load, published asset policy and readiness
sequence. Record schema-specific contributions in a separate diagnostic run.
