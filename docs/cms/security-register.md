# Annabel CMS Security Register

The register follows S1–S6 from the [architecture audit](architecture-audit-2026-11-28.md#13-security-assessment).
All entries are open. **Confirmed** describes source behavior at the audited
revision. **Conditional** describes impact that requires specific permissions,
deployment exposure, or a future feature. Production configuration and
exploitability were outside the audit evidence. Acceptance directions below
are proposed. Use the project’s [security policy](../../SECURITY.md) for private
reporting and follow-up on unresolved findings.

## S1. Delegated user and role administration

- **Severity and conditions.** Critical. The route and mutation behavior is
  confirmed. Impact arises when a user receives `users.create`, `users.update`,
  `roles.create`, or `roles.update` without equivalent authority over the target
  account or grant.
- **Affected systems and evidence.** AdminUsers route middleware checks the
  operation code. `UserListController::save` accepts changes to credentials and
  assignments. `RoleListController` validates that permissions exist.
  `AuthorizationService::allows` gives the `admin` role system-wide access.
  [Routes](../../applications/annabel-cms/app/Modules/AdminUsers/routes/web.php#L38-L89) ·
  [User writes](../../applications/annabel-cms/app/Modules/AdminUsers/Controllers/UserListController.php#L189-L269) ·
  [Role validation](../../applications/annabel-cms/app/Modules/AdminUsers/Controllers/RoleListController.php#L262-L290) ·
  [Authorization service](../../applications/annabel-cms/app/Modules/Auth/Services/AuthorizationService.php#L21-L45)
- **Proposed direction.** Define actor-to-target authorization and explicit
  grant authority. Separate profile, credentials, assignments, and permission
  changes where their ownership differs. Define who can manage system roles,
  modify a privileged account, or remove the last administrator. Decide whether
  every Admin endpoint must enforce `admin.access` as well as its operation code.
- **Acceptance.** The server enforces the approved grant and target policies in
  every mutation path. A rejected request leaves state unchanged. Authorized
  self-service and administrator workflows retain their approved behavior.
- **Regression tests.** Cover delegated user and role creation and updates,
  self-assignment, privileged target password changes, system role edits, last
  administrator protection, and revoked panel or operation access. Include
  positive cases for allowable grants and assert persisted state after denial.

## S2. Authority and recovery during initial setup

- **Severity and conditions.** Critical when an uninitialized site is reachable
  by an unauthorized visitor. Source behavior is confirmed. Network reachability
  and external bootstrap controls are deployment facts to verify.
- **Affected systems and evidence.** Setup routes use the installation-state
  guard and throttle the final submission. `CmsInstaller` writes configuration,
  applies schema and seeds, creates the first administrator, then writes a
  marker. `DatabaseProbe` connects to the requested MySQL and runs a schema
  probe. A partial schema can cause a retry to reject the database as nonempty.
  [Setup routes](../../applications/annabel-cms/app/Modules/Setup/routes/web.php) ·
  [Installation guard](../../applications/annabel-cms/app/Modules/Setup/Middleware/RedirectIfInstalled.php#L16-L31) ·
  [Installer](../../applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L32-L52) ·
  [DB probe](../../applications/annabel-cms/app/Modules/Setup/Services/DatabaseProbe.php) ·
  [Installation state](../../applications/annabel-cms/app/Support/Installation/InstallationState.php#L56-L71)
- **Proposed direction.** Choose an authenticated or deployment-controlled
  bootstrap authority, restricted DB egress, and a single-owner operation that
  records enough progress to resume or restore after failure.
- **Acceptance.** Only the authorized operator can perform setup or cause a
  setup connection to MySQL. Concurrent requests yield one installation. A
  restart after partial work has an explicit, documented recovery path, and
  completed installations stay closed to setup across the supported topology.
- **Regression tests.** Cover authorized fresh MySQL install, denial without
  operator authority, disallowed DB destination, parallel setup, failure after
  config and during schema or marker writes, bounded repeat, and restart after
  completion. Verify the configured node topology where it affects the marker.

## S3. Module discovery and registry failure

- **Severity and conditions.** High for boot integrity. Critical if PHP from
  authors outside the deployment trust boundary becomes discoverable. Source
  behavior is confirmed. An external PHP upload path was outside the evidence.
- **Affected systems and evidence.** `ModuleManager::discover` executes PHP
  manifests before filtering. `ModuleInstallationRegistry::records` returns
  `null` on any exception, and `ModuleManager::bootAll` then skips filtering
  optional modules. Initial registration and normal module installation also
  differ. [Discovery](../../applications/annabel-cms/app/Modules/Core/ModuleManager.php#L136-L156) ·
  [Boot filter](../../applications/annabel-cms/app/Modules/Core/ModuleManager.php#L39-L63) ·
  [Registry read](../../applications/annabel-cms/app/Modules/Core/Services/ModuleInstallationRegistry.php#L32-L38) ·
  [Initial registry migration](../../applications/annabel-cms/app/Modules/Core/database/migrations/2026_08_03_000001_create_module_installations_table.php#L16-L23) ·
  [Normal installer](../../applications/annabel-cms/app/Modules/Core/Services/ModuleInstaller.php#L23-L35)
- **Proposed direction.** Distinguish first installation, available registry,
  and registry outage. Admit trusted package versions before executing extension
  code. Establish a representation that can be inspected without execution
  before extending discovery beyond the bundled trusted deployment. Coordinate
  version and schema activation with [D1](technical-debt-register.md#register).
- **Acceptance.** Presence on disk alone cannot admit an optional extension.
  Disabled, uninstalled, or unapproved versions execute no module code at
  runtime. An outage preserves the approved boot policy with an observable
  operational error. First installation admits only its intended module set.
- **Regression tests.** Cover local module discovery with inert test fixtures,
  disabled and unregistered artifacts, version mismatch, unavailable registry,
  first installation, and a valid enabled module with dependencies. Assert
  which providers, routes, and migration paths become visible.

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
- **Affected systems and evidence.** `AdminPasswordResetMailer` builds the link
  from request scheme and host. `Request::host` reads `HTTP_HOST`. Token
  validation precedes the password-update transaction; the reset path clears
  remember credentials and reset rows. The audit found no central invalidation
  of all existing sessions in that path. [Reset mailer](../../applications/annabel-cms/app/Modules/Admin/Services/AdminPasswordResetMailer.php#L17-L26) ·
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
