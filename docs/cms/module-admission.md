# CMS module admission and boot safety

S3 uses a data-only module manifest, operator approval of exact artifacts, and
one request-local load plan. The CMS runs trusted PHP in its own process. The
digest identifies the approved bytes. PHP, Razor templates and browser
JavaScript have the privileges of their execution context. Place only code
reviewed for those privileges in a deployed release or admitted artifact.

The supported operating model uses one CMS host, local lock storage and
MySQL/InnoDB, as in [S2](installation.md). Match the executable and Composer
platform requirements of the specific release artifact to the deployment.

## Internal metadata

The ten bundled modules are identified by the CMS release catalog. Their IDs,
versions, PHP namespaces, permission codes and migration history carry over
from the preceding release. Bundled declarations live in
app/Modules/ID/module.json. Their catalog membership supplies the system flag.

The optional metadata format has schema version 1. Its implementation is an
internal CMS contract. The Module Standard will establish the externally
supported SDK and compatibility policy.

| Field | Meaning |
| --- | --- |
| schema_version, type | The integer 1 and the string cms-module. |
| id, version | The stable ID and a stable SemVer version (MAJOR.MINOR.PATCH). The internal parser accepts a single legacy ID or two lower-case publisher/name segments. Use the latter for new optional modules. |
| compatibility, requires | CMS compatibility and a map of dependency IDs to version ranges. The supported range subset consists of an asterisk, a single exact version, or up to four space-separated comparisons using =, <, <=, > or >=. Comparisons are conjunctive. |
| namespace, source, provider | Optional code is placed in its own AnnabelExtension PHP namespace with a relative PSR-4 source root. A provider is optional. The existing provider interface is checked after admission and activation. |
| server_routes, views | The optional server route list names the HTTP method, relative literal route path, name, controller class, action and permission where required. Paths are placed under /extensions/ID. Views are registered under the lowercase ID with the slash encoded as two hyphens. |
| permissions, admin | The permission namespace follows the same ID encoding as views. Delegation defaults to restricted. Admin navigation links use an owned GET route and its permission. |
| migrations, seeds | Relative directories for the separately authorized schema operation. The runtime exposes the bundled migration and seed paths to generic CMS CLI commands. |
| author, assets | Author labels are inert metadata. Bundled Vite assets belong to the CMS release. The optional profile supports server contributions and the internal Public asset descriptor below. |

Unknown top-level fields, duplicate JSON keys, invalid paths, reserved IDs, and
unsupported entrypoints fail validation. An optional package has no authority
to select the system profile. Legacy PHP manifests are handled as unsupported
inventory rather than evaluated. Build the Admin and Setup bundles from the
trusted CMS source. Admin explicitly imports its bundled feature descriptors.

### Optional Public assets

The internal opt-in is `"assets": {"schema_version": 1, "manifest": "assets/manifest.json"}`.
The descriptor and every declared file belong to the exact admitted tree.
It contains `schema_version`, a path-keyed `files` object containing `mime`
and `sha256`, and an ordered `entries` list containing `name`, `file`,
`kind`, `requires` and optional `versions` or stylesheet `media`.
Paths are relative to the descriptor directory. Every delivered file must be
listed. Shared CodeMonster UI entries may be named explicitly. A dependency
may assert the exact version. Module routes and trusted views explicitly
require their IDs on each response. Publishing an owner does not enable it.
Disabling an owner removes it from new plans. Previously issued public URLs
remain subject to generation retention. Static files must contain no
protected data. This is an internal Stage 5 contract.

## Operator workflow

1. Stage reviewed optional files under extensions/candidates/DIRECTORY. Keep
   staging, admissions.json, and admitted artifacts outside public/, app/,
   vendor/, and PHP preload, configuration, and discovery paths. The operator
   owns the extension storage. Give the HTTP process read-only access to
   admissions.json and admitted contents, including their parent directories.
   Keep the CMS release and vendor tree read-only to the HTTP process.
2. Inspect the candidate and obtain the digest with
   php bin/modules digest DIRECTORY. To approve that exact tree, use
   php bin/modules admit DIRECTORY SHA256. Admission publishes an immutable
   tree under extensions/admitted/SHA256 and atomically updates the catalog.
   Each ID and version has a single approved digest. A changed version is a
   new operator decision. A failed publication before the catalog update is
   ineligible for runtime. Review any leftover directory before retrying.
3. Run php bin/modules status for read-only diagnostics on a confirmed
   installation. AdminModules displays discovered, admitted, blocked, legacy
   and recovery states. The existing management URLs identify the module by
   its ID, including the publisher segment where present.
4. For installation or update, use the S1 superadministrator account with
   recent password confirmation and open the operator maintenance window
   (CMS_MODULE_SCHEMA_MAINTENANCE=true). The Modules and account-confirmation
   endpoints remain available in their system-only profile. Enable only after
   schema completion, with explicit consent if saved grants will resume.
   Close maintenance before returning the normal site to service.

The checksum covers every regular file and directory under the candidate,
including the manifest. It is computed from a sorted relative-path map of
directory markers and SHA-256 file checksums. Symlinks, hardlinks, escaping
paths, case collisions, and special files are rejected. The runtime verifies
the selected approved trees against the catalog. It uses neither timestamps
nor the existence of files as evidence of approval.

### Admin distribution inventory

Admission can seed an optional ownership index with the first artifact and
extend it from a trusted matching snapshot. The Distribution list uses it to
select the exact trees to verify for the visible owners, their possible
collision peers and the active component registry. The selected trees still
undergo digest, compatibility and ownership checks. Preview and mutations
continue using the full inventory.

For an existing installation, the deployment operator can prepare the index
with `php bin/modules prepare-ownership` on the confirmed installation
while the writer fence is open. The command verifies every admitted digest
and uses the exclusive operation lock. The index is bound to the exact
release and admission catalogue. Both admission and Admin check protected
index ownership and directories before using its claims. If the index is
unavailable, Admin uses the full inventory and ordinary admission verifies
only the new tree. Use the explicit preparation command to rebuild the
index. Back up `admissions.json` as before. A matching ownership index travels
with the release and can be rebuilt from its protected admitted trees.

## Protected release and worker switching

Deploy the release and its parent directories under an operator identity.
Keep extensions, admitted artifacts, the catalog, and bootstrap/cache
outside the PHP identity's write access. Keep storage and storage/app under
operator ownership. Pre-create storage/app/module-operation.lock as an
operator-owned regular file writable by the operator and PHP through a
shared group. For example, use mode 0660 on a single-link lock file and 0755
on its operator-owned parents. Give the PHP identity private writable
sessions, cache, logs, Setup state and temp storage. Keep these directories
outside the public document root and any package discovery, classmaps and
preload. PHP's executable Razor caches are private to the trusted runtime.

1. Drain normal traffic into maintenance. Back up the release, catalog,
   deployment configuration, private Setup state and MySQL data as a set.
2. Admit the exact new artifact in its own immutable digest directory. Run
   the authorized update in maintenance and verify the recorded digest and
   schema. The module is disabled after update until explicitly enabled.
3. Restart the PHP worker pool before returning it to service. Restarting is
   required when switching the release tree or restoring a backed-up
   generation with OPcache timestamp validation disabled. The tested
   request-per-request FPM profile also resolved a new optional digest in
   the same worker before restart. The operator procedure uses a restart
   for a clean cache in either case. Verify the selected artifact in a new
   request before reopening traffic.
4. For recovery, restore the matching release, admission catalog, private
   state and database under maintenance. Restart PHP workers and verify
   that the restored artifact dispatches, retired routes are closed, and
   Setup remains closed.

A persistent application worker that retains loaded classes across requests
needs its own lifecycle qualification. The S3 profile uses request-scoped
PHP class loading with PHP-FPM, without PHP preload or a persistent OPcache
file cache.

## Profiles and failures

- **Runtime** checks the S2 installation, reads a typed installation snapshot,
  selects exact installed digests, verifies each tree, and resolves compatible
  dependencies. A disabled or invalid module and its dependent branch do not
  contribute to the plan. Permissions, views, providers, routes, navigation
  and policies use the successfully booted plan. Invalid optional metadata is
  reported without loading its PHP.
- **Setup** loads trusted Setup and Auth services and the bundled schema and
  seed plan. Optional discovery and the optional registry are outside this
  profile. Its Web and CLI authorization, locks, recoverable phases, and
  installation receipt follow S2.
- **Recovery** loads trusted Auth services for operator recovery. Account
  recovery separately checks the confirmed S2 installation. CLI status
  reports unavailable, corrupt, and interrupted registry states.
- **Management** loads system routes and Auth, reads the optional inventory
  without providers, and allows authorized mutations. Install and update
  open a temporary loader for the chosen schema plan only. The ordinary
  Framework CLI uses the bundled maintenance plan. The HTTP runtime and
  lifecycle mutations share the local module operation lock.

An unavailable registry, incomplete schema operation, invalid required
release, or interrupted registration prevents runtime dispatch. Installed
sites get a controlled 503 and retain the closed Setup state. Management can
inspect pending operations and runs with only the system code. Keep PHP
preload and the Framework provider/attribute scans out of extension paths.
The CMS disables automatic Framework package and directory discovery and
rejects the global packages.php, config.php and routes.php bootstrap caches.
Move stale caches out of bootstrap/cache during deployment, before starting
the new release. Build the production Composer loader from the production
manifest and audit the generated maps and eager files. Framework packages
and the CMS root install hook are part of the trusted release.

## Schema and recovery

Installation records pin the artifact digest and version. A transition records
the intended digest, operation and previous active state before calling module
migrations or seeders. Install and update leave the finished module disabled.
An install or update checks migration basenames against the system and
established ownership before executing DDL. The historical migrations table is
retained. The additional owner table binds optional basename and bytes to the
module. Uninstall removes registration and grants and preserves module data
and schema history.

MySQL DDL can commit before the migration journal update. Pending state is
never cleared by a normal retry. After an ambiguous operation, keep maintenance
closed, save the registry and schema evidence, and restore a verified backup
containing the matching database, release, extension catalog, and S2 files.
Run S2 state and readiness checks before reopening. A known pending operation
requires operator review even when optional code would currently be disabled.

## Upgrade and legacy import

Upgrade a confirmed S2 installation in a closed maintenance window with a
verified backup. Use the bundled migrate entry for the additive S3 schema
changes. The S2 installation ID, target, receipt and earlier migration names
carry over. Upgrade v1.1.0 through the accepted S1 migration/seed and S2
adoption procedure before the S3 cutover. Validate the existing administrator
sign-in, representative data and active role assignments before reopening.

Legacy optional records retain their ID, previously recorded version, saved
activation state and grants. A missing digest keeps execution ineligible. If
the operator can attest the same version, actual bytes and existing schema,
prepare its JSON descriptor, admit and verify the package, then use
php bin/modules adopt-legacy ID SHA256 under maintenance. This operation
checks migration ownership and journal entries and writes an audited disabled
installation. Existing role grants are restored only through the explicit S1
enable action. Review the schema separately when migration ownership or
deployed bytes cannot be established. Older PHP manifests never serve as a
runtime compatibility path.

The public Module Standard, publisher identity and signatures, distribution,
and the general Extension Lifecycle Standard are later roadmap work.
