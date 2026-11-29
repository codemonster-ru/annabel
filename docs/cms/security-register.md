# Annabel CMS Security Register

The register follows S1–S6 from the [architecture audit](architecture-audit-2026-11-28.md#13-security-assessment).
Entries remain open until their acceptance criteria are met. **Confirmed** describes source behavior at the audited
revision. **Conditional** describes impact that requires specific permissions,
deployment exposure, or a future feature. Production configuration and
exploitability were outside the audit evidence. Acceptance directions below
are proposed. Use the project’s [security policy](../../SECURITY.md) for private
reporting and follow-up on unresolved findings.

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
  recovery. S2–S6 retain their production acceptance gates.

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
- **Local acceptance.** Closed for one PHP 8.5.9 host with a local filesystem
  and MySQL 8.4.11/InnoDB over a private Unix socket. Browser and CLI installation
  passed from the candidate with 46 published Composer packages. MySQL
  connection counters remained at zero before Web authorization. Separate PHP
  processes verified schema ownership, interruption at the Auth and database
  completion boundaries, and recovery. Both supported upgrade sources kept
  existing identities and data. Local backup restoration reopened Admin while
  Setup stayed closed. Remote MySQL TLS, Docker and commercial hosting still
  require deployment qualification.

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
  A separate runtime for untrusted code is an open owner decision.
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

- **Severity and conditions.** High. Request-derived origin, validation before
  the password update transaction, and remember-token revocation are confirmed.
  Host-related impact depends on proxy or ingress enforcement. Concurrent use
  and active-session persistence require runtime regression testing.
- **Affected systems and evidence.** The historical implementation derived the
  origin from the request and validated the token before the update transaction.
  S1 introduced the configured HTTPS origin, transactional token redemption,
  credential versioning, and protected-account exclusion. S5 still requires
  acceptance of the production mail and ingress profile. [Reset mailer](../../applications/annabel-cms/app/Modules/Admin/Services/AdminPasswordResetMailer.php#L17-L26) ·
  [HTTP host](../../packages/http/src/Request.php#L741-L755) ·
  [Reset controller](../../applications/annabel-cms/app/Modules/Admin/Controllers/AdminPasswordResetController.php#L100-L120) ·
  [Token service](../../applications/annabel-cms/app/Modules/Auth/Services/PasswordResetTokenService.php)
- **Proposed direction.** Use configured canonical origin or a qualified trusted
  proxy policy. Consume the token atomically with the credential change. Define
  and enforce revocation of remember credentials and sessions after a reset.
- **Acceptance.** Generated links use the approved HTTPS origin. Each eligible
  token permits one successful reset. Expired, invalidated and already consumed
  tokens leave credentials unchanged. Revocation matches the approved policy.
- **Regression tests.** Cover trusted proxy and untrusted host cases, token
  expiry, repeated and concurrent submission, invalid token, successful reset,
  and use of earlier remember credentials and sessions after the reset.

## S6. Production sessions, remember-me, and throttling

- **Severity and conditions.** High for production. Defaults and remember-me
  behavior are confirmed in source. The effective security profile depends on
  configuration and topology.
- **Affected systems and evidence.** CMS defaults Secure session cookies to
  false. Framework treats an absent session key as unconfigured encryption.
  Remember-me has a browser expiration, with no server-side TTL or rotation on
  consumption in the inspected service. The default throttle storage is scoped
  to a session. Storing sessions in Redis still leaves distinct sessions with
  distinct limits. [CMS session config](../../applications/annabel-cms/config/session.php) ·
  [Encryption options](../../packages/framework/src/Providers/SessionServiceProvider.php#L139-L154) ·
  [Remember service](../../applications/annabel-cms/app/Modules/Auth/Services/RememberMeService.php#L14-L47) ·
  [Remember cookie](../../applications/annabel-cms/app/Modules/Admin/Services/RememberCookieResponseFactory.php#L17-L23) ·
  [Throttle binding](../../packages/framework/src/Providers/SecurityServiceProvider.php#L42-L72)
- **Proposed direction.** Define production cookie and session-storage settings,
  key rotation and retirement, server-side remember expiry and rotation, and a
  shared rate limit with an explicit policy for unavailable storage.
- **Acceptance.** The release enforces its approved HTTPS cookie flags and
  storage policy. Expired or revoked remember credentials fail server-side.
  Login and recovery limits are shared across sessions and, where supported,
  replicas. Misconfiguration cannot silently weaken the qualified profile.
- **Regression tests.** Cover cookie attributes for the real proxy mode,
  session key rotation, remember expiry, rotation and logout/reset revocation,
  attempts across separate sessions and replicas, and loss or misconfiguration
  of the rate-limit backend. Preserve ordinary login, logout and CSRF handling.
