# Prepare and recover Page components

Use the protected single-host profile in [Installation](installation.md)
and keep the previous release, admission catalog, ready ANN-003 generation
and database backup available. Only the release owner (or root) runs the
component preparation command. Installed-state commands require an operator
identity that can read the private Setup state, typically root in the
qualified local profile. Drain ingress and stop all
writers before changing a deployment pin.

Before opening ingress, verify effective write permissions using the FPM
identity. The worker must be denied writes to the release, executable
roots, parent directories, protected registries and the asset store. Verify
that it can write to the designated private runtime directories and that
HTTPS denies access to their contents. Record the pinned asset generation
with the protected deployment configuration and release archive.

## Release enrollment

1. Build Admin and Setup with the published locks. Install the exact
   Composer dist packages. Stage the new release outside the docroot of the
   active deployment. Keep executable sources and all parent paths protected
   from writes by the FPM identity.
2. For an optional contributor, use the existing [S3 admission](module-admission.md).
   Approve its exact module tree and select its exact version through the
   module operation. Package the optional S3 tree separately from the CMS.
3. Place a protected `component-enrollment.json` in the staged release
   root. It has `version:1` and a `components` list. Each row contains
   `id`, component `version` and `digest`, `owner`, `ownerVersion`,
   `ownerDigest` and a relative `root` under the admitted owner's
   `components/` directory. Use the same sorted SHA-256 inventory
   algorithm as S3 on the component subtree. Use known reviewed digests.
   Leave the enrollment file absent for a built-in-only release.
4. Publish, check and activate the ANN-003 generation. Pass the needed
   admitted module digests to the existing asset publisher when they supply
   assets. Run the component preparation against that ready generation:

   ```sh
   php bin/components prepare "$CMS_ASSET_STORE" "$CMS_ASSET_GENERATION"
   ```

   Record the returned hash in `CMS_COMPONENT_REGISTRY_SHA256`. Keep the
   resulting protected `component-registry.json` tied to this release.
   The production distribution includes built-in source artifacts and the
   preparation command. It excludes the machine-specific registry,
   enrollment, credentials and runtime caches.
5. Install or upgrade, reconcile the selected theme, restart FPM with
   fresh private caches, and run `php bin/components check` under the
   deployment lock. Check validates preserved documents against the
   exact active owner snapshot, including unpublished and scheduled
   Pages. Reopen ingress only after readiness and browser checks.
6. Leave `CMS_CONTENT_PREVIEW_QUALIFIED` false until the exact
   HTTPS/browser gate passes. The preview needs the PHP HTML5 DOM from
   the qualified runtime. Keep route-scoped Web server body limits at
   512 KiB on the structured and content-preview POST paths, including
   before multipart parsing. Supply a known Content-Length and preserve
   the canonical Origin/Host handling from [S6](security-hardening.md).

Use the published Razor 2.3.0 dist from the production lock. Rehearse
an exact-size success and a one-byte overflow for Public and Content
Preview. An overflow must return 500 with an opaque reference and no
partial HTML. Use the reference to find the first rejected write or the
nearest verified render boundary in private logs. Budget the PHP worker's
memory and execution time independently of the output limits.

For input qualification, send a valid 128-block document of exactly
256 KiB and a valid request of exactly 512 KiB. Repeat one byte above
each limit and verify the stored document and revision after refusal.
Preserve the accepted document even when a later request is rejected.

Normal disable/removal is fenced by the shared Page write and exclusive
module operation lock. When the owner still has Page references, first
prepare and rehearse a reviewed recovery. To quarantine an exact contributor
during an emergency, the operator can run
`php bin/components emergency-disable OWNER --confirm`. It retains the
Page documents, reports the controlled unavailability through the existing
public path and refuses a conflicting enabled dependent. Keep the incident
record with the verified release and module snapshots.

## Media library

Run the bundled migrations with `php vendor/bin/annabel migrate` during the
closed upgrade. Keep `storage/app/media` with the matching database and
private runtime backup. The PHP worker stores media there outside `public`.
Keep the 512 KiB limit for structured Page and preview endpoints. Allow
multipart overhead above the 2 MiB file limit on `/admin/media/upload`.

Editors can upload JPEG, PNG, WebP, PDF and TXT in Media Library and select
them in the Media block. The library stores alternative text for images.
A file becomes public while at least one published Page within its activity
window references it. A published Page can display its images and offer
documents for download. Remove all block references before deleting a file,
including references in unpublished Pages.

## Publications and feeds

Editors create articles and news in Pages with the existing block editor.
Choose a publication type, add a public byline and excerpt, select the
rubrics and an optional cover from Media Library, and use the Page's
publication window. The cover follows the same access rules as other
media referenced by the Page.

Place the built-in Publications Feed block on a published Page to list
articles and news. Rubrics use `/pages/<feed-slug>/rubrics/<rubric-slug>`.
The CMS serves `/sitemap.xml` from the current publication windows and
`CMS_ORIGIN`. Forward that route to the CMS through the normal front
controller.

## Compatible update and reviewed schema migration

For a compatible renderer version, stage the new exact module and
component versions, keep compatible instance schemas and run the
inventory check before opening traffic. Existing documents stay unchanged.

To exercise the FAQ schema upgrade, prepare exact source and target
deployments, including the admitted reference versions and their registries.
Stop both Web and CLI Page writers and set source
`CMS_MODULE_SCHEMA_MAINTENANCE=true`. Keep a tested DB and private-state
backup. Create an empty owner-only ledger directory outside the docroot.
Run the reviewed script from the source release:

```sh
php scripts/migrate-reference-faq.php dry-run SOURCE_GENERATION SOURCE_SHA TARGET_RELEASE TARGET_GENERATION TARGET_SHA LEDGER
php scripts/migrate-reference-faq.php apply SOURCE_GENERATION SOURCE_SHA TARGET_RELEASE TARGET_GENERATION TARGET_SHA LEDGER
```

The plan binds the two exact registry hashes and the database identity.
Each changed Page records its verified canonical preimage before CAS.
After interruption, repeat apply with the same ledger. An already committed
row is recognized by its exact bytes and revision. A conflict stops
processing. Keep ingress closed until all rows pass verification. Use the
existing S3 update in maintenance and enable the exact target owner.
Validate the target Page inventory before reopening writers.

Use `restore` with the same arguments to recover the verified preimages
while writers are fenced. Recovery advances the revision and refuses any
unexpected live write. Retain the ledger as private recovery material.
It contains Page data and needs the same controls as a database backup.

## Stage 6 emergency rollback

Before live writes, return to the prepared previous code and assets in the
same quiescent state. After live writes the default path is Stage 7
roll-forward with a compatible registry and the current database.

For emergency Stage 6 reads after live writes:

1. Drain PHP-FPM and stop every Page writer, including CLI, migration and
   maintenance processes. Take and test a current backup. Export and hash
   the exact documents, projections, revisions, metadata and visibility.
2. Retain the additive schema, migration journal and installed state.
   Select System before removing a selected theme that is absent from the
   older generation. Restore the exact Stage 6 release, asset pin, module
   admissions and theme artifacts, then run its theme reconcile workflow.
3. Deny Page writes at ingress and MySQL. Use a tested rollback runtime
   identity with `SELECT` on Pages and no effective INSERT, UPDATE, or
   DELETE on that table, including inherited grants. Keep all privileged
   writers closed. Test actual denied mutations against the same identity.
4. Restart FPM and prove HTTPS reads through the saved projection,
   including new, inactive and scheduled Pages. Preserve all source
   documents and verify their hashes against the current export.
5. Return to a compatible Stage 7 release if the read or write fence cannot
   be proven. To reopen writes, first verify all exact document hashes,
   compatible owners and current revisions with Stage 7. A backup restore
   following loss of the database needs verified replay of all committed
   post-backup writes.

Record measured downtime and recovery duration for the specific host and
artifact. Do not generalize that timing into an RTO.
