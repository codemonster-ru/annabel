# CMS security and core hardening

The supported web profile uses one Linux host, PHP-FPM, local private runtime
storage and MySQL/InnoDB. The deployment operator owns the release and admitted
artifacts. The PHP identity can read executable sources and can write the
private runtime directories. See [installation](installation.md) and
[module admission](module-admission.md) for the operator procedure.

## Trusted templates and assets

The CMS supplies an explicit global fallback under the release's
`resources/views`. The module plan adds verified view directories under module
namespaces. The shared PHP and Razor locator resolves canonical paths inside
those roots. The public Pages controller passes editor values as data to a
fixed template. Plain text, attribute values, URLs and boot JSON each use
their context's validation or encoding.

Framework Razor writes executable output under `storage/cache/views`.
CMS passes the published UI Razor provider a separate engine rooted in the
installed UI Razor package with its cache under `storage/cache/ui-razor`.
Provision both as private PHP-owned directories outside the document root.
Keep their parents protected against replacement. Keep the caches outside
view, autoload and preload roots. Start with clean generation-specific
cache directories on an update or rollback. Drain traffic, switch the
matching release, admission catalog and database, and restart PHP-FPM.
Preserve the [S3 switching procedure](module-admission.md#protected-release-and-worker-switching).

Set the web server root to the release's `public/` directory. Serve
`public/admin/assets` and `public/setup/assets` from the operator-owned
release. Vite verifies that emitted imports resolve to delivered files.
CMS checks the published manifest, static and dynamic chunk references,
styles and listed resources. Only the front controller should be executable
through the web server. Keep runtime state and executable caches outside
server aliases and static file roots.

Pages responses, including the public 404, set their own CSP for same-origin
resources. Script and style elements must load external resources. Inline
style attributes, object embeds and base URLs are disabled. Forms post to the
same origin. The policy applies to Pages only. Admin, Setup and optional
module routes retain their own response contracts. Enable a Vanilla controller
on a public route only after qualifying its DOM and asset behavior with that
route's CSP. [UI Razor CSP matrix](https://github.com/codemonster-ru/ui-razor/blob/f9ae6da64dc62b2311b52b4670575cb851320ec9/docs/csp.md)

### Asset generations

On PHP-FPM a release pins `CMS_ASSET_STORE` and `CMS_ASSET_GENERATION`.
The FPM identity must be able to read the generation and must be denied
writes to the store, its parents, and its private catalogue slices. The
static alias exposes only the generation's public files. Protect the
staging and withdrawn roots, deny dot paths, and route missing static
requests to a static 404. The operator checks every file before activation.
A failed operator integrity check removes serving readiness and the affected
shell returns a controlled 503.

Admin and Setup use an inert HTML-safe JSON boot node and external script
entries. Their script policy permits same-origin scripts without inline or
eval allowances. Vue's supported geometry uses style attributes. Pages
retains its strict style-attribute policy. Optional Public scripts and styles
require exact active admission and explicit needs.

Public themes extend the trusted template boundary. Follow
[ANN-004](theme-standard.md) for exact artifact selection, private theme
caches and the separate optional Preview origin.

## Ingress and sessions

Set `CMS_ORIGIN` to the installed site's exact HTTPS origin with the port
when the request Host includes one. Use `CMS_SETUP_ORIGIN` for Web Setup.
The HTTP entry checks Host and transport before it starts the session.

For direct HTTPS, set the server's trusted HTTPS variable through the web
server. For a reverse proxy, configure its exact peer address in
`CMS_TRUSTED_PROXY`. Preserve the canonical Host and overwrite
`X-Forwarded-Proto` with `https` and `X-Forwarded-For` with one validated
client IP. Close direct access to the proxied backend. Scheme and client IP
from other peers are ignored. Limit ingress logging to paths without query
strings for recovery requests. Disable request body and sensitive header
capture.

Provision `SESSION_PATH` under protected parents. The web process checks a
private, writable local file directory and requires a valid sodium key and
`SESSION_ALLOW_PLAINTEXT=false`. Use host-only cookies with `Path=/`,
`Secure`, `HttpOnly` and `SameSite=Lax`. The existing Web Setup profile
also allows Strict during its separate operator grant. A two-second bounded
request lock serializes use of the same incoming session ID. The lock
files are bounded by hash bucket and must remain in place while workers
are running. Each lock remains held through response processing.

Admin authentication expires after 30 minutes of inactivity or 24 hours
from password authentication. Recent password confirmation lasts 15 minutes.
Use `CMS_SESSION_IDLE_SECONDS`, `CMS_SESSION_ABSOLUTE_SECONDS` and
`CMS_ACCESS_CONFIRMATION_SECONDS` to shorten those intervals. The server
checks the deadlines on access. Session cookie expiry and file cleanup
serve separate purposes.

Remember-me issues one hashed credential per eligible ordinary panel
account. CMS checks protected rights, activity, temporary password state,
both server deadlines and the credential version bound to the stored hash. Restoring a
session atomically changes the hash and returns a replacement cookie.
Rotation keeps the original 30-day maximum credential lifetime and the
original password-authentication deadline. The earlier deadline wins.
After 24 hours by default the account requires a password. Logout and
credential changes revoke the stored credential. `CMS_REMEMBER_SECONDS`
can shorten the credential lifetime.

For session key rotation, set the new `SESSION_ENCRYPTION_KEY` and place
the old key in `SESSION_PREVIOUS_ENCRYPTION_KEY` during the approved grace
window. Reading a session with the old key rewrites it under the new key.
After the window retire the previous key and restart workers. Unreadable
payloads lose their session cookie and require a new session. An interrupted
write or invalidation is treated as a request failure.

## Shared authentication throttling

The table below gives the number of admitted attempts in each fixed window.

| Operation | Source IP | Account or submitted identifier | Window |
| --- | ---: | ---: | ---: |
| Login | 30 | 5 | 5 minutes |
| Email reset request | 20 | 3 | 1 hour |
| Reset link submission | 30 | — | 5 minutes |
| Reset link page | 60 | — | 5 minutes |
| Password confirmation and password change | 20 each | 5 each | 5 minutes |

The account key for unauthenticated requests is the normalized submitted
identifier. Login supports both email and username, so these distinct
identifiers have separate windows. The same rule applies to unknown
identifiers. This avoids lookup-dependent limiter responses and temporary
cross-alias disclosure. Authenticated confirmation and change use the
current account ID. The reset token stays out of throttle keys. IP
limits allow room for shared ingress addresses and still cap bulk attempts.
The small account windows are time-limited, including when another person
submits that identifier.

The CMS uses the existing atomic database rate limiter against
`cms_auth_throttle`. The transaction holds the write lock through the
read of the result. Rejections return 429 with Retry-After. If the
backend is unavailable, authentication mutations fail closed with 503.
Setup continues to count attempts in its private file before contacting
MySQL.

Run `php bin/security-maintenance` every minute using the qualified CLI
identity. Use a non-overlapping scheduler for that task and monitor job
progress and exit status. It deletes expired throttle rows and reset
tokens. On planned downtime, stale queues are pruned before processing.

## Optional email recovery

Email reset is disabled by default. Set `CMS_EMAIL_RESET_ENABLED=true`,
`CMS_RESET_MAILER=smtp`, a valid `MAIL_FROM_ADDRESS` and `MAILER_DSN`.
Use implicit TLS with `smtps://`, or STARTTLS with
`smtp://…?require_tls=1`. Certificate verification remains enabled.
Use `CMS_ORIGIN` or an explicit matching `CMS_PASSWORD_RESET_ORIGIN` for
links. The mailer, queue and worker run against the same deployment
configuration.

Configure the one-minute maintenance task before enabling delivery.
The HTTP response to a valid reset request does not wait for account
lookup, credential issuance or SMTP. The path submits equivalent
bounded jobs for accepted input. Workers use the existing database
queue with a JSON payload consisting of the submitted email and request
time. There are no bearer tokens or passwords in the queue. The worker
drops requests older than five minutes and logs a generic failure event
when delivery fails. The queue data contains email addresses. Restrict
access, backups and retention accordingly. Failed or stale delivery
rows are removed by the maintenance task.

Email recovery requires an active ordinary panel account, no temporary
password, and a trusted `email_verified_at` value. A CMS identity change
clears that value. Account invitations and email verification can establish
the value when their separately configured channel is enabled. Temporary passwords and
[operator recovery](authorization.md#provisioning-and-recovery) continue
to provide the supported recovery paths.

The worker issues a 32-byte random token and stores its hash and a
60-minute UTC deadline. New issuance invalidates the previous token.
The Auth transaction rechecks eligibility and credential version, updates
the password, revokes earlier credentials and records the audit event
on one connection. An audit error rolls the transaction back. A late
email or failed delivery cannot reactivate an earlier link. The reset
response sets `no-store` and `no-referrer`. Keep reset URLs, passwords
and message bodies out of logs and telemetry.

The local CMS Compose proxy logs the request path, status and request ID.
For account-link routes, upstream failure status remains in the access
log. The development server also redacts account-link queries from its
standard error output. Apply equivalent protections to deployment
ingress and log collectors.

## Upgrade and qualification

Account email uses `CMS_ACCOUNT_EMAIL_ENABLED=true`, the canonical
`CMS_ORIGIN`, the same qualified TLS SMTP transport, and the existing
maintenance worker. Invitations expire in 24 hours. Verification links
expire in 60 minutes. The queue stores only the subject identifier, purpose,
generation identifier, and request time. Superseded and stale jobs are
ignored. The worker creates a token from 32 random bytes and stores its hash
against the account, address, purpose, and credential version. GET displays
the form. CSRF-protected POST completes the operation under the Auth lock
and records its audit in the same transaction.

Messages use the recipient's stored Admin locale or the deployment default,
with English fallback. Keep account links out of HTTP access logs, telemetry,
backups of mail captures, and other operational output. The link routes
disable debug output and use no-store and no-referrer.

In a closed maintenance window, take a verified backup and apply the
shipped CMS migrations before reopening. These add the throttle table,
remember deadlines and optional reset-delivery tables. Existing remember
credentials without deadlines are invalidated. Existing sessions without
server deadlines require a new sign-in. User IDs, account data, roles and
permissions carry over. Set the new ingress configuration even when
email recovery is disabled. Upgrade from CMS v1.1.0 through the S1–S3
procedures. Restore the matching code, catalogs, configuration, private
state and database when rolling back.

The CMS requires `codemonster-ru/session ^2.2` for storage failure reporting,
unreadable payload handling and re-encryption under the primary key. Build the
production distribution from a lock that resolves a published package.

## Local acceptance record

On 2026-11-29, S1–S6 passed from a clean extraction of the CMS production
candidate on a single Linux host with PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB,
HTTPS, separate worker and operator UIDs, OPcache, private runtime and cache
directories, and controlled TLS SMTP. Both direct HTTPS and the configured
trusted reverse proxy were verified.

| Artifact | Exact identity |
| --- | --- |
| Session | `v2.2.0`, package commit `7cb84c0448c73e34f14d4747155e35d37db4e104` |
| Production `composer.lock` | SHA-256 `b910c5a9a55449777934b3dd4ca7ee8b8c2a3629d86149182c228234f3cbdc3c` |
| `annabel-cms-s1-s6-production-candidate.tar.gz` | SHA-256 `457ef9a3d2d501851b99dc9bb119ab986cd5511930c28469c3f889ce6346656f` |

Two independent builds produced identical archives. The lock differs from
the accepted S3 lock by the Session upgrade and lock metadata. It contains
46 production packages and no development packages. Composer audit reported
no advisories. The exact lock requires PHP 8.4.1 or newer. [Session release](https://github.com/codemonster-ru/session/releases/tag/v2.2.0) · [Packagist](https://packagist.org/packages/codemonster-ru/session)

CMS PHPUnit passed 93 tests and 705 assertions with real MySQL and no skips.
The local browser and CLI runs covered clean setup, interrupted setup recovery,
upgrades from S3 and CMS v1.1.0, module update and disable, and backup restore
with OPcache. Session and recovery evidence includes filesystem operation
failures, ID rotation and concurrent logout, previous key retirement, deadlines,
remember-me rotation and concurrent restore, shared throttling, concurrent
reset issuance and consumption, and protected account recovery.

Hosting qualification remains open. Qualify the actual ingress and TLS,
host UIDs, mounts and permissions, PHP-FPM and OPcache settings, backup and
restore, SMTP when enabled, and MySQL TLS for remote database connections.
Keep recovery email disabled for accounts whose address provenance is unknown.

### Private diagnostic logs

Setup reports unexpected failures with `503 operation_failed` and a reference. It
logs a fixed message with that reference through the configured PSR-3 logger,
or through the PHP error log when the configured logger is absent or throws.
The response preserves its reference when diagnostics are unavailable.

Automatic diagnostics for correlated asset, theme, component, module and
page-authoring failures use fixed event names and selected metadata. Theme
and component records can include an admitted artifact-relative source
position. Log consumers that relied on raw exception messages or host paths
should look up the reference, artifact identity and source position instead.

Qualify delivery from the deployed PHP-FPM and CLI profiles to the selected
private sinks. Verify access, secret redaction, reference lookup, retention,
and operator alerts for lost delivery. Library and CMS tests cover the fields
and response behavior of selected events. They do not qualify the deployment's
transport or storage.

## Extension security requirements

Asset Management must preserve ownership, checked paths and generation
integrity when publishing or switching assets. Theme preview and fallback
must use admitted server templates. Component data, IDs and unknown
types require validation and safe rendering. Module Standard and Extension
Lifecycle must bind contributed resources, routes and authority to the
admitted active artifact. See the [standards registry](standards-registry.md)
for the applicable contracts and accepted profiles.
