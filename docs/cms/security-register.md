# Annabel CMS Security Register

The register follows S1–S6 from the [architecture audit](architecture-audit-2026-11-28.md#13-security-assessment).
Entries remain open until their acceptance criteria are met. **Confirmed** describes source behavior at the audited
revision. **Conditional** describes impact that requires specific permissions,
deployment exposure, or a future feature. Production configuration and
exploitability were outside the audit evidence. Local acceptance applies to the
profile recorded below. Qualify each production host separately. Use the
project’s [security policy](../../SECURITY.md) for private reporting and
follow-up on unresolved findings.

## S1. Delegated user and role administration

- **Status.** **CLOSED** on 2026-11-29 for the supported single-server
  MySQL/InnoDB profile. The built Admin, clean installation, and upgrade from
  CMS v1.1.0 passed local candidate acceptance. See the
  [acceptance record](authorization.md#s1-acceptance-record).
- **Historical finding.** The previous AdminUsers route checks grouped changes
  to credentials, assignments, and role permissions. The previous system-role
  shortcut bypassed object policy checks. See the
  [historical audit](architecture-audit-2026-11-28.md#13-security-assessment).
- **Implemented controls.** Auth evaluates actor, target, and grant in a
  serialized MySQL transaction. System membership, credential operations,
  session revocation, the last permanent administrator invariant, module
  delegation, and the atomic audit are covered by the
  [S1 authorization contract](authorization.md).
- **Acceptance.** Browser and MySQL checks covered delegation, direct API
  denial, mandatory password replacement, revoked credentials, last-admin
  concurrency, module permission transitions, audit rollback, and operator
  recovery. The host-specific production acceptance gates still apply.

## S2. Authority and recovery during initial setup

- **Severity and conditions.** Critical for an exposed, uninitialized setup.
  The approved S2 design applies to one CMS host with a local filesystem and
  MySQL 8.4/InnoDB.
- **Implementation.** Setup is closed by default and the Setup bootstrap
  skips the module registry. An operator redeems a file-provisioned
  one-time token through HTTPS, or starts installer operations from CLI.
  The same installer enforces a fixed MySQL destination, a read-only probe,
  local and MySQL locks, phase checkpoints, and an atomic Auth receipt.
  Ambiguous DDL requires operator recovery. A completed installation closes
  Setup even when runtime readiness fails.
  [Installation contract](installation.md) ·
  [Setup routes](../../applications/annabel-cms/app/Modules/Setup/routes/web.php) ·
  [Installer](../../applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php).
- **Acceptance.** Exercise the documented profile with a production package,
  independent PHP processes, MySQL and a browser. Verify no MySQL connection
  before operator authorization, restricted egress, one schema owner, recovery
  after partial work and restart, existing data preservation, and a closed
  Setup after installation. External hosting is part of production
  qualification.
- **Status.** **CLOSED** for the locally accepted single-host profile.
  The original S2 acceptance used PHP 8.5.9 with a local filesystem and
  MySQL 8.4.11/InnoDB over a private Unix socket. Browser and CLI installation
  passed from the candidate with 46 published Composer packages. MySQL
  connection counters remained at zero before Web authorization. Separate PHP
  processes verified schema ownership, interruption at the Auth and database
  completion boundaries, and recovery. Both supported upgrade sources kept
  existing identities and data. Local backup restoration reopened Admin while
  Setup stayed closed. The final S1–S6 run repeated clean installation and
  Setup recovery. Qualify remote MySQL TLS, the packaged Docker deployment
  and commercial hosting separately. [Local acceptance record](security-hardening.md#local-acceptance-record)

## S3. Module discovery and registry failure

- **Severity and conditions.** High for boot integrity. Critical if PHP from
  authors outside the deployment trust boundary becomes discoverable. Source
  behavior is confirmed. An external PHP upload path was outside the evidence.
- **Implementation.** CMS reads module.json metadata and derives system
  identity from the release catalog. Optional execution requires an
  operator-approved artifact and an enabled record with matching version and
  digest. Runtime selection, registration, Setup, management and recovery
  use explicit profiles. Pending schema operations and global registry
  failure block ordinary runtime.
- **CLOSED for the local single-host profile (29 November 2026).** Linux
  PHP-FPM 8.5.13 under UID 33 read the release, catalog and admitted artifacts
  owned by operator UID 10001. Actual writes, publication, link-based writes and
  directory replacement were denied. Web Setup, Admin, the public site and the
  reference optional module passed on MySQL 8.4.13/InnoDB. With OPcache timestamp
  validation disabled, the approved update selected the new digest. A worker
  restart cleared the old cache. Disabling and restoring the previous matching
  catalog and database produced the expected routes and cache contents.
- **Regressions.** CMS PHPUnit passed 86 tests and 650 assertions with MySQL.
  Updates from S2 and from v1.1.0 through S1 and S2 preserved existing login,
  permissions, data, migration history and deployment configuration.
- **Production acceptance remains open.** Qualify the actual hosting and runtime
  topology, remote MySQL with TLS, and PHP versions outside the exercised
  profiles. The candidate lock requires PHP 8.4.1 or later. See the
  [S3 deployment procedure](module-admission.md#protected-release-and-worker-switching)
  and [PHP evidence](installation.md#php-requirements).

## S4. Execution of templates and Admin JavaScript

- **Status.** **CLOSED** for the locally accepted Linux profile. The production
  candidate verified isolated caches, release assets, public rendering and both
  generations of a reference module. Update and backup restore passed with
  OPcache enabled. [Local acceptance record](security-hardening.md#local-acceptance-record)
- **Current implementation.** Explicit CMS roots, a private UI Razor cache
  and bounded Vite references are described in the
  [hardening contract](security-hardening.md#trusted-templates-and-assets).

- **Severity and conditions.** Critical if an untrusted author can submit
  executable Razor or same-origin Admin JavaScript. Razor’s PHP execution and
  the browser context are confirmed. The audited CMS has build-time Admin screen
  discovery and trusted templates. An untrusted authoring path was outside the
  evidence.
- **Affected systems and evidence.** Razor evaluates compiled PHP and accepts
  expressly trusted output. Admin puts boot data and the Vue shell in its
  application origin. The compiled asset directory and the Razor cache are
  therefore part of the trust boundary. UI Razor `v1.1.0` defaults to a named
  cache path under the system temp directory.
  [Razor evaluation](../../packages/razor/src/RazorEngine.php#L65-L102) ·
  [Escaping and raw output](../../packages/razor/src/Internal/RenderContext.php#L136-L156) ·
  [Admin shell](../../applications/annabel-cms/app/Modules/Admin/views/app.php#L20-L40) ·
  [Build-time screen discovery](../../applications/annabel-cms/app/Modules/Admin/resources/js/adminFeatures.js) ·
  [UI Razor cache default](https://github.com/codemonster-ru/ui-razor/blob/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b/src/UiComponentProvider.php#L49-L59)
- **Proposed direction.** Enforce the approved trusted deployment model for
  executable sources and browser bundles. Keep editor content in data-only
  contracts. Qualify permissions, scope, and ownership for executable caches
  and assets. Apply encoding or validation appropriate to each output context.
- **Acceptance.** Only deployment-admitted PHP, templates, and JS enter their
  execution contexts. Ordinary author content renders as data. Public uploads
  cannot write to or be resolved from executable roots. Admin and public assets
  are served under the agreed policy from the approved release.
- **Regression tests.** Cover accepted trusted component and screen fixtures,
  unknown component data, authored text and attribute handling, URL policy,
  cache path ownership, and denied asset or template resolution outside the
  admitted roots. Verify baseline behavior with JavaScript disabled where the
  public UI contract provides a native path.

## S5. Password reset origin, token use, and revocation

- **Status.** **CLOSED** for the locally accepted Linux profile. The production
  candidate delivered reset messages over controlled TLS SMTP and handled a
  rejected message.
  Concurrent issuance retained one current token. Concurrent redemption
  succeeded once and revoked the earlier credentials. The CMS still needs a
  trusted address verification workflow before enabling recovery for new
  accounts. [Local acceptance record](security-hardening.md#local-acceptance-record)
- **Current implementation.** Email recovery is opt-in, requires verified
  email and qualified SMTP, and performs delivery outside the HTTP request.
  See [email recovery](security-hardening.md#optional-email-recovery).

- **Historical finding.** Reset links previously derived their origin from the
  request. The original password update validated the token outside its write
  transaction. S1 added canonical links, transactional redemption, credential
  versioning, and exclusion of protected accounts.
- **Evidence.** [Reset mailer](../../applications/annabel-cms/app/Modules/Admin/Services/AdminPasswordResetMailer.php) ·
  [Reset controller](../../applications/annabel-cms/app/Modules/Admin/Controllers/AdminPasswordResetController.php) ·
  [Credential transaction](../../applications/annabel-cms/app/Modules/Auth/Services/AccountCredentials.php).
- **Acceptance.** Generated links use the approved HTTPS origin. Each eligible
  token permits one successful reset. Expired, invalidated and already consumed
  tokens leave credentials unchanged. Revocation matches the approved policy.
- **Regression tests.** Cover trusted proxy and untrusted host cases, token
  expiry, repeated and concurrent submission, invalid token, successful reset,
  and use of earlier remember credentials and sessions after the reset.

## S6. Production sessions, remember-me, and throttling

- **Status.** **CLOSED** for the locally accepted Linux profile on 2026-11-29.
  From a clean extraction with published Session `v2.2.0`, PHP-FPM verified
  secure cookies, session deadlines, key retirement, concurrent logout and
  remember restoration, and limits shared across workers. An independent
  filesystem test verified read, write and invalidation failures under the PHP
  UID. [Local acceptance record](security-hardening.md#local-acceptance-record)
- **Current implementation.** The installed web profile checks ingress and
  session requirements before bootstrap, enforces server deadlines, and uses
  shared MySQL throttling. See [sessions](security-hardening.md#ingress-and-sessions).
  The CMS requires Session `^2.2`. The candidate locks published `v2.2.0`.

- **Historical finding.** CMS allowed insecure cookie configuration and an
  absent encryption key. Remember credentials had a browser expiry. The
  default throttle counted attempts per session.
- **Evidence.** [Ingress](../../applications/annabel-cms/app/Support/Ingress.php) ·
  [Session policy](../../applications/annabel-cms/app/Support/WebSessionPolicy.php) ·
  [Remember service](../../applications/annabel-cms/app/Modules/Auth/Services/RememberMeService.php) ·
  [Admin throttle](../../applications/annabel-cms/app/Modules/Admin/Middleware/AdminThrottle.php).
- **Acceptance.** The release enforces its approved HTTPS cookie flags and
  storage policy. Expired or revoked remember credentials fail server-side.
  Login and recovery limits are shared across sessions and PHP-FPM workers. Misconfiguration cannot silently weaken the qualified profile.
- **Regression tests.** Cover cookie attributes for the real proxy mode,
  session key rotation, remember expiry, rotation and logout/reset revocation,
  attempts across separate sessions and PHP-FPM workers, and loss or misconfiguration
  of the rate-limit backend. Preserve ordinary login, logout and CSRF handling.
