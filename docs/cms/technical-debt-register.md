# Annabel CMS Technical Debt Register

This register tracks D1–D6 from the [architecture audit](architecture-audit-2026-11-28.md#16-technical-debt-register).
All entries are open. The proposed sequencing applies when the corresponding
feature enters scope. Security work is tracked in the [security register](security-register.md).

## Register

| ID | Severity | Debt and impact | Dependencies and closure evidence |
| --- | --- | --- | --- |
| **D1** | High | S3 adds pre-DDL optional migration ownership and a pending transition fence. Local MySQL acceptance covered partial DDL, concurrent lifecycle operations and retention of migration history through upgrades. | Setup and Framework still have separate migration runners. Agree a general migration identity, ownership and lifecycle policy in stage 9. [S3 schema and recovery](module-admission.md#schema-and-recovery) |
| **D2** | Medium | Page ownership fields come from AdminPages migrations. AdminUsers uses the preferences table created under AdminPages. Setup and AdminPages also have concrete dependencies that their manifest or interface boundary does not express. Preferences, pagination and date handling repeat across controllers. [Pages ownership migration](../../applications/annabel-cms/app/Modules/AdminPages/database/migrations/2026_08_05_000004_add_page_ownership_audit.php) · [User preferences](../../applications/annabel-cms/app/Modules/AdminUsers/Controllers/UserListController.php#L108-L129) · [AdminPages policy binding](../../applications/annabel-cms/app/Modules/AdminPages/ModuleServiceProvider.php#L13-L20) | Agree schema and ownership before moving migrations or extracting shared services. Coordinate legacy history with D1 and shared date handling with D3. Close when declared modules boot in the supported combinations and old rows and preferences survive upgrade. Consolidate only proven duplication. |
| **D3** | Medium | Process time and injected PSR Clock coexist in page visibility, scheduled role activity, and module timestamps. This complicates time-zone reasoning and deterministic tests. [Page visibility](../../applications/annabel-cms/app/Modules/Pages/Models/Page.php#L61-L75) · [User activity](../../applications/annabel-cms/app/Modules/Auth/Models/User.php#L213-L250) · [Registry timestamps](../../applications/annabel-cms/app/Modules/Core/Services/ModuleInstallationRegistry.php#L100-L120) | Agree the time source and existing UTC storage semantics before consolidating date handling in D2. Close with deterministic tests at activation, expiry, and persistence boundaries. |
| **D4** | Medium | Vite metadata and the full JS entry are read on PHP shell requests. Admin and Setup currently carry separate asset managers and Composer publishes public CSS through a third path. Early session work can also limit public-page caching. [Bundle validation](../../applications/annabel-cms/app/Support/Assets/ViteAssetManifest.php#L156-L166) · [Build graph check](../../applications/annabel-cms/vite.shared.js#L17-L36) · [Session boot](../../packages/framework/src/Providers/SessionServiceProvider.php#L13-L24) | Record a baseline, decide asset ownership in stage 5, and verify the deployment graph before moving validation out of the request path. Close against a measured cold/warm budget with invalidation keyed to the deployed manifest. Measure the guest session cost separately. |
| **D5** | Medium | Razor can report a line offset after a component, and component render errors lack consistent context. Include recursion and namespace fallback need a policy for external themes. [Compiler](../../packages/razor/src/Compiler.php#L500-L504) · [Component fragments](../../packages/razor/src/Components/Compilation/ComponentTemplateCompiler.php#L82-L98) · [Render context](../../packages/razor/src/Internal/RenderContext.php#L193-L202) · [View lookup](../../packages/view/src/Locator/DefaultLocator.php#L82-L94) | Coordinate with [S4](security-register.md#s4-execution-of-templates-and-admin-javascript), UI Razor parity, and the theme lookup decision. Close with nested-source diagnostics, an explicit include behavior, and compatibility evidence for any change to global fallback. |
| **D6** | Low | Three UI 1.0 release-candidate tarballs remain tracked while the active CMS npm manifest installs exact registry versions. Their presence obscures the source of deployed dependencies. [Active manifest](../../applications/annabel-cms/package.json) · [Legacy archive directory](../../applications/annabel-cms/packages/codemonster-ui/) | After Admin and Setup builds and release consumers are qualified in stage 3, confirm the archives are unreferenced in the supported path. Close when the intended release and documentation agree on one dependency source. |

The [roadmap](development-roadmap.md) places the recovery decisions for D1 and
D2 before an independent extension release, D4 in Asset Management, and D5
before opening Theme and Component contracts to third-party authors. D6 is
cleanup once the supported frontend release path is proven. The
[hardening contract](security-hardening.md) defines the executable roots
and cache policy that future lookup and asset work must preserve.

## Development verification follow-ups

- **Open — refresh previously installed CMS development dependencies.** The
  29 November 2026 audit of the earlier local development install reported
  the advisories below. The fresh resolution of the existing development
  manifest and the accepted S3 and S1–S6 production locks resolved these
  packages at `v7.4.24` and passed Composer audit. Close when the affected
  development environment is refreshed and passes `composer audit:cms`.

  | Package | Previously installed | Composer advisory | CVE |
  | --- | --- | --- | --- |
  | `symfony/mailer` | `v7.4.15` | `PKSA-vqxj-j8fm-1q3k` | `CVE-2026-133751` |
  | `symfony/mailer` | `v7.4.15` | `PKSA-9r8k-3vgs-8f3v` | `CVE-2026-133755` |
  | `symfony/mime` | `v7.4.16` | `PKSA-wtxr-p26d-nn42` | `CVE-2026-45070` |

- **Open — Database package PHPStan.** `composer analyse:packages` reported
  `offsetAccess.invalidOffset` because `array_key_last()` can return `null` in
  [FakeQueryBuilder.php](../../packages/database/tests/Fakes/FakeQueryBuilder.php#L158).
  The same finding reproduced on the S3 base commit `c2f9606`. Close when the
  package test double handles the empty case and its PHPStan check passes.
  The Session release checks reproduced the finding with cached PHPStan 2.2.2.
  A fresh PHPStan 2.3.7 resolution passed on Linux and in CI.
