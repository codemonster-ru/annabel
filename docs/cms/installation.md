# Secure installation and bootstrap

S2 supports a single CMS host with a local filesystem and a dedicated MySQL 8.4
schema using InnoDB. Web Setup requires HTTPS and a private operator channel
such as a hosting panel. SMTP is optional. The application serves only
`public/`. Keep the application code, `.env`, setup files, logs, sessions,
Composer packages and developer tools outside the document root.

## Prepare the deployment

1. Extract a production distribution containing published Composer packages
   and both compiled Admin and Setup bundles. Give PHP read access to the
   operator-owned release and deployment configuration. Protect the release,
   its parent directories and extension storage from writes by the PHP
   identity. If present, give PHP read access to the deployment `.env`.
2. Provision private storage/sessions, storage/cache, storage/logs and
   storage/app/setup directories with mode 0700 under the PHP identity. Run
   Setup CLI with that identity. Store `environment.json` and other Setup files
   in storage/app/setup with mode 0600. Keep that state on the same local
   filesystem for all workers and across release switches. See the
   [S3 deployment procedure](module-admission.md#protected-release-and-worker-switching) for the shared
   module operation lock and protected parent directories.
3. Prepare a dedicated empty schema. The installation account must be able
   to inspect all objects in that schema and perform the shipped migrations
   and seeders. Use schema-scoped privileges. A separate runtime account
   with fewer privileges is recommended where the host supports it.
4. For Web Setup set `CMS_SETUP_ORIGIN` to the exact HTTPS origin and use
   `SESSION_DRIVER=file`, `SESSION_COOKIE_SECURE=true` and
   `SESSION_ALLOW_PLAINTEXT=false`. Set a strong `SESSION_ENCRYPTION_KEY`
   and keep `APP_DEBUG=false`. Keep an existing encryption key during
   upgrades. Configure the web server to set HTTPS reliably when it
   terminates TLS, and configure trusted proxies only when the ingress
   strips untrusted forwarding headers.
5. Set the installed HTTPS origin and provision the two private Razor
   cache directories and session storage described in the
   [hardening contract](security-hardening.md).
6. Leave the Framework configuration cache absent during installation.
   Check the distribution's PHP requirement before opening the wizard.
   A clean installation needs PDO MySQL and sodium.

The protected configuration for Web Setup can leave database settings absent.
If a database is already configured, the new permission must select the same
target. The target in the permission is authoritative for the Web wizard.
The installer accepts database credentials in the request body only. It stores
them in the private configuration and checks the effective target again in a
subsequent installation step.

## PHP requirements

The CMS source and its Composer manifest require PHP 8.2 or newer. A prebuilt
archive requires the PHP version allowed by all packages in its production
lock. Composer checks this when it loads the application, before Setup can
display its CMS source and server requirements.

The locally accepted S3 archive locks `symfony/event-dispatcher` at `v8.2.0`,
which requires PHP 8.4.1 or newer. Its parent `symfony/mailer` allows multiple
major versions. On PHP 8.2 and 8.3, a dry-run with the CMS production manifest
resolved `symfony/event-dispatcher` `v7.4.17`. The S3 lock passed the Composer
platform check and CLI bootstrap on PHP 8.4.28 and 8.5.13. Full S3 Web acceptance
used PHP-FPM 8.5.13 with MySQL 8.4.13/InnoDB. Any lock intended for distribution
on older PHP needs its own runtime qualification.

The S1–S6 production lock retains PHP 8.4.1 as its effective minimum and
uses published Session `v2.2.0`. The extracted candidate passed Composer
platform checks on PHP 8.4.28 and 8.5.13. Its full Web profile used PHP-FPM
8.5.13 with MySQL 8.4.13/InnoDB. [Exact lock and acceptance record](security-hardening.md#local-acceptance-record)

The tracked CMS production lock pins UI Razor `v2.0.0` and keeps the same
effective minimum of PHP 8.4.1. Install from that lock. Qualify any alternate
lock independently against the intended PHP version.

## Generate a permission

Open the shipped [offline permission tool](../../applications/annabel-cms/tools/setup-permission.html)
on a trusted workstation as a local file. Enter the database host, port
and schema, generate a permission, and download `authorization.json`. The
tool uses Web Crypto locally. It can also generate a session encryption
key for a new deployment. Keep the token separately from the downloadable
file. Upload the file through the hosting panel to
`storage/app/setup/authorization.json` with mode `0600`. Keep the file and
tool outside `public/`. To replace a permission, upload it under a temporary
name and atomically rename it over the current file.

The CLI can issue the same file from a private working directory. The CLI
prints the token once to stdout. Run it on a trusted workstation or through
an operator session with protected output.

```sh
php /path/to/annabel/bin/setup issue fresh localhost 3306 annabel_cms
php /path/to/annabel/bin/setup issue resume localhost 3306 annabel_cms INSTALLATION_ID
```

The token is 32 random bytes represented as 64 hexadecimal characters.
The permission stores its SHA-256 digest and a generation and expiry.
The default validity is 60 minutes. Set a shorter validity by passing
minutes to `issue`. To permit longer validity, configure
`CMS_SETUP_TOKEN_LIFETIME` in seconds with an upper bound of 86400. The
Setup session defaults are 900 seconds idle and 3600 seconds absolute.
`CMS_SETUP_IDLE_TIMEOUT` allows 60–3600 seconds and
`CMS_SETUP_SESSION_LIFETIME` allows 60–86400 seconds. Out-of-range values
use the documented defaults. Issuer clocks should agree with the server clock.

An exchange is single-use. The server records redemption before granting a
session, so a lost exchange response may require a replacement permission.
Removing or replacing the permission revokes the session for the next
request. An already running database statement can finish. Once an attempt
exists, issue a `resume` permission using the confirmed installation ID and
the same database target. An installed deployment remains closed to Setup.

## Install through the browser

1. Open `/setup` at the configured HTTPS origin. Paste the token into the
   form. Keep tokens out of URLs and logs.
2. Review the requirements and accept the license. Enter credentials for
   the approved schema. The connectivity and emptiness check is read-only.
3. Follow the server-confirmed progress. The administrator form appears
   once migration and seed initialization are confirmed. Provide the
   administrator password only at this step.
4. Wait for the completion screen and sign in at `/admin/login`. Remove the
   permission file after installation.

This path only requires a hosting panel and a browser on the workstation.
The server uses the PHP code and prebuilt assets in the distribution.

## Install through CLI

Preconfigure the database and session settings in a private `.env` and run
under the deployment identity. Send the administrator password on protected
stdin. Deployments may supply database settings through the process
environment for the initial installation. Setup stores the confirmed database
settings and installation identifier as private data in
`storage/app/setup/environment.json`. That file supplies the configured database
target and credentials after Setup. Existing installations without this file
continue to read their settings from `.env` or the process environment.

```sh
php bin/setup status
php bin/setup install --accept-license admin admin@example.com < /private/admin-password
php bin/setup resume admin admin@example.com < /private/admin-password
php bin/setup repair-state
```

`resume` without user and email is sufficient unless the administrator
step still needs credentials. JSON output contains the phase and revision.
Exit codes are 0 on successful operation, 2 for input errors or usage,
3 for a conflict or required operator action, and 4 for an unavailable
operation.

In Docker, build dependencies and assets into an image and invoke the CLI
as an explicit one-time container operation with the PHP runtime identity,
the same network policy, and the same private state and configuration volumes.
The repository's development Dockerfile and Compose services are development
entrypoints. The production image should start the regular runtime with
the installation state already available or with Setup closed.

## Database destinations

Use `localhost` with port 3306 for the MySQL driver's configured local
Unix socket, or `127.0.0.1` with an operator-approved port for loopback TCP.
Other IPv4 addresses require a trusted CA at `DB_SSL_CA`. Operator-approved
DNS names also require `CMS_SETUP_DB_NETWORK_PINNED=true` and enforcement
of the matching network destinations by the deployment. The PDO connection
verifies the server certificate and Setup checks that TLS was negotiated.
The database is identified by the selected schema and MySQL server UUID.
Create the schema before Setup and reserve it for the CMS. MySQL metadata
visibility depends on database privileges.

## Installation state and recovery

Setup is closed until an operator provisions it. With a valid authority it
can report ready, installing, recovery or installed. The protected
`installed.json` records the attempt, phase, target, plan digest, and revision.
The InnoDB table `annabel_installation` records ownership, confirmed progress,
a pending migration, the first administrator's ID and database completion.
Preserve the operator configuration, private Setup directory and matching
database together. The private directory includes `installed.json` and, for
new installations, `environment.json`.
The PHP host and schema locks are cooperative. Stop other migration,
maintenance and schema-writing jobs during Setup.

The first administrator, system-role membership, Auth audit and installation
receipt commit together. If the database confirms creation, subsequent steps
verify and finalize it. Recovery uses the retained setup permission or a new
`resume` permission for the same attempt. After a lost response, use the
status action before resubmitting. Confirmed checkpoints and core seeders can
be resumed. An unjournaled in-flight DDL operation is ambiguous even when an
individual DDL statement was atomic. Preserve the database, journal and local
state. Under maintenance, verify and reconcile the database and migration
journal with the deployed plan, or restore a consistent verified backup.
Setup does not automatically remove data or schema objects.

For missing or corrupted local state after database completion, verify the
configured MySQL target and backup, then run `php bin/setup repair-state`.
This command validates the existing schema and Auth and restores local state.
It cannot create or reset a protected account. For that, use the existing
[S1 recovery procedure](authorization.md#provisioning-and-recovery) after
the installation is confirmed. If the installer loses all evidence of the
original target, recover the configuration and database from a verified
backup. Keep the installation closed during operator review.

## Legacy state and upgrades

A valid pre-S2 marker keeps Setup closed. For a legacy instance, take and
test a backup of the database, existing configuration and code. Stop the
public application and any administrative writers. For `cms/v1.1.0`,
follow the [S1 migration and seed procedure](authorization.md#upgrade-from-cms-v110)
before S2 state adoption. Preserve the migration journal, users, role
memberships and site data. Prepare the private state and session directory
permissions, then run:

```sh
php bin/setup repair-state --adopt-legacy
```

The command checks the current schema, defaults, and a permanent Auth
superadministrator before recording the existing installation. Verify a real
sign-in and compare representative retained data before reopening access.
Run adoption offline as an operator who can atomically replace `.env` and
update the private Setup state. Restore the PHP worker's ownership of private
runtime directories and the protected owner and mode of `.env` before service
resumes.
To roll back an upgrade, restore code, configuration and database from the
same verified backup under maintenance.

## Build and qualify a distribution

Assemble the candidate in a clean build directory. Build Admin and Setup
using Node 24.19.0 and npm 11.17.0, `npm ci`, `npm run build`, and
`npm run check:frontend` from the CMS directory. Build both frontend
entries and verify they match the release source. Record the exact
Composer lock used by the production artifact and install it with
`composer install --no-dev --prefer-dist --no-interaction
--optimize-autoloader` against published packages. The install hook publishes
the production public CSS assets. Include the lock, installed vendor tree,
Admin and Setup manifests, built assets, offline tool, CLI and operator
instructions in the archive. Exclude local `.env`, sessions, logs,
private setup state, development dependencies and `node_modules`. Exclude
dependency test directories after checking that the production autoloader
has no references to them. Normalize ordering, modes, ownership and timestamps with the build-time
`scripts/normalize-distribution.py ASSEMBLED_DIR ARCHIVE.tar.gz` command.
Use deterministic, nonzero PHP member mtimes that remain eligible for
caching under the intended PHP-FPM OPcache configuration. The normalizer
uses UTC 2000-01-01. Record the archive digest and verify it against a
second independent build. Test from a fresh extraction with only PHP,
the HTTP server and MySQL on the deployment machine. Run representative
requests with the normal optimizer and record cached-script counts and
actual cache eligibility for the release front controller, Composer
autoload and application PHP. Collect the OPcache observation from FPM
through private operator access.
Run `composer check-platform-reqs --no-dev` against the installed packages
on the intended PHP runtime in the build or acceptance environment.

Publish the full UI Razor asset set with `php bin/publish-code-monster-ui-assets`
as the operator while staging each fresh release. Serve `public/css/` and
`public/vendor/codemonster-ui/` from that release. Use `text/css` for CSS,
`font/woff2` for WOFF2 and `application/javascript` for `.mjs`. Retain the
previous directory intact. Under maintenance, switch the web root and
PHP-FPM together, use fresh private Razor caches and restart workers. To roll
back, select the previous release with its matching database backup,
configuration and private installation state, then restart PHP-FPM again.

Stage 3 migrations add revision columns to Pages and Settings and create
account email state. Apply these migrations during the existing closed
maintenance procedure. Deploy the matching PHP code and frontend bundles
together because edit and delete forms now send expected revisions.
Keep migration history and table preferences when upgrading. Restore the
matching database, configuration, releases, and private installation state
when rolling back.

Use `CMS_SETUP_LOCALE` for the pre-database Setup default and
`CMS_ADMIN_LOCALE` for the default Admin language. Both accept `en` and
`ru` with English fallback. Setup can use a browser selection, and Admin
accounts can save their own language. These settings are separate from the
public site locale.

## Limits of the profile

S2 trusts the deployment operator and local PHP identity, the private
configuration, directory ownership and the authenticated MySQL server.
It covers one CMS host and one local lock domain. A valid installed marker
keeps Setup closed during database outages and mismatches. Recovery depends
on coordinated backups of files and database. Atomic replacement protects
against torn writes by PHP workers; return of state after whole-host
power loss depends on filesystem and database durability. Release ingress
and session policy are also subject to the S5 and S6 gates.

## Publish, activate and retain asset generations

Prepare a separate operator-owned store such as `/srv/annabel/assets`.
Keep the store and all traversed parents protected from the PHP and web
worker identities. The publication directories must be on the same
filesystem. The web server may read only the public assets and must route
missing static paths to its own 404. A PHP-FPM release must set the absolute
`CMS_ASSET_STORE` and exact `CMS_ASSET_GENERATION` before enabling traffic.

```sh
generation=$(php bin/assets publish /srv/annabel/assets)
php bin/assets check /srv/annabel/assets "$generation"
php bin/assets activate /srv/annabel/assets "$generation" https://cms.example.test
```

Pass approved artifact digests after the store in `publish` to include
optional Public assets. An already-published generation is reused only
after checking its bytes. `activate` tests all static URLs, media types,
cache headers and SHA-256 over TLS. A local trust anchor may be supplied
as the last argument. Set `CMS_ASSET_STATIC_MAX_AGE` when the server uses
an immutable cache lifetime other than the default one year. Stage files
and catalogues are outside the alias.

Example Nginx rules for the website server context. Add `application/javascript
mjs` to the MIME types in the enclosing HTTP context while keeping its
normal MIME table.

```nginx
location ~ "^/_assets/(?<generation>[a-f0-9]{64})/(?<asset>(?:[A-Za-z0-9][A-Za-z0-9_.-]*/)+[A-Za-z0-9][A-Za-z0-9_.-]*\.(?:css|js|mjs|svg|png|gif|jpe?g|webp|ico|woff2|json|txt))$" {
    alias /srv/annabel/assets/generations/$generation/public/$asset;
    add_header X-Content-Type-Options nosniff always;
    add_header Cache-Control "public, max-age=31536000, immutable";
}
location /_assets/ { return 404; }
```

Keep the legacy Admin and Setup bundles and Public CSS from the last
pre-ANN-003 rollout under their existing URLs throughout its transition
window. Pin the legacy aliases to that archived public tree. A legacy
URL can serve one historical byte sequence at a time. Use immutable
generation URLs for newly issued HTML. Shared Public HTML caching is off
by default. Admin and Setup are private and use `no-store`.

Drain traffic before switching the release environment, installed state,
catalogue and database state. Use fresh private Razor caches and restart
PHP-FPM. Complete the readiness smoke before accepting traffic.
Roll back under maintenance using the
matching older release and backups, verify the corresponding asset
generation and restart PHP-FPM. Keep the new generation available for
documents issued during its activation window.

Previous generations have a 30-day retirement and rollback window, at
least two are kept, and a live tab is supported for seven days. Measure the
period from the last switch away. Increase the configured window when the
maximum HTML TTL plus stale time, rollback or live-tab period requires it.
Operator commands read `CMS_ASSET_RETENTION_SECONDS`,
`CMS_ASSET_ROLLBACK_SECONDS`, `CMS_ASSET_LIVE_TAB_SECONDS`,
`CMS_ASSET_HTML_TTL_SECONDS`, `CMS_ASSET_HTML_STALE_SECONDS` and
`CMS_ASSET_MIN_GENERATIONS` from their process environment.

```sh
php bin/assets retire /srv/annabel/assets "$old" /srv/archive/"$old"
php bin/assets retire /srv/annabel/assets "$old" /srv/archive/"$old" --apply
php bin/assets restore /srv/annabel/assets "$old" /srv/archive/"$old"
```

Retirement needs an independently verified archive and refuses an active
generation, a protected retention window or a minimum-generation breach.
Use dry-run reasons before applying. A restored generation needs coordinated
activation. For a confirmed compromise, drain affected traffic and run
`php bin/assets withdraw STORE GENERATION --confirm` as the operator.
Purge any managed shared delivery cache and record the incident. Previously
issued URLs become unavailable from the origin. Publish and activate a
verified replacement under maintenance.

## Prepare structured Page components

Use the [Component operations guide](component-operations.md) to prepare
the release registry against the ready Public asset generation. Run the
readiness check after installing or upgrading and before reopening traffic.
Keep the paired Stage 6 release and the Stage 7 live-write recovery evidence.

## Bind the public theme generation

Follow the [theme operator guide](theme-operations.md) for exact admission,
generation reconciliation, optional Preview and rollback with new writes.

## Verify readiness before reopening ingress

Keep ingress in maintenance after activating the matching generation and
restarting PHP-FPM. Reuse the deployment smoke with credential-free GETs
to a known Public page and Admin sign-in. Check that the response uses the
expected generation and that its static assets return the expected
integrity and cache headers. On an installed release, verify that Setup
returns 404. In a fresh-installation profile, only check the
pre-authorization shell through the configured Setup origin, with no
operator token, database connection or mutation. Keep ingress in
maintenance if any check fails.

Time the smoke after PHP-FPM listens. Record asset publication, HTTPS
activation and the FPM restart separately. Full-cold FPM qualification
uses a separate series with a cold OPcache. See the
[local performance budgets](asset-management-standard.md#performance-qualification).
For a Stage 6 deployment, use the Stage 6 local limits and record
replacement-worker, fully cold and post-readiness samples separately.
Qualify the intended commercial topology on its own evidence.

## Qualify the asset origin on the deployment host

Use the intended service identities, filesystem, TLS origin and ingress.
Run `php bin/assets activate` against that origin and record the generation,
response headers and static 404 behavior. Verify that PHP-FPM cannot
modify the store, and that the web server exposes only the public tree.
Repeat cutover and rollback with an old tab through the actual ingress.
Verify its cache settings against the declared HTML, stale and live-tab
windows, and repeat the approved warm and cold performance measurements.
Record this evidence separately from the [local qualification](asset-management-acceptance.md)
and apply the existing [security gates](security-hardening.md) on the host.
