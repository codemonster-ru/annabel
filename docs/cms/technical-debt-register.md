# Annabel CMS Technical Debt Register

This register tracks D1–D6 from the [architecture audit](architecture-audit-2026-11-28.md#16-technical-debt-register).
Entries remain open unless the register records closure. The proposed
sequencing applies when the corresponding feature enters scope. Security work is tracked in the [security register](security-register.md).

## Register

| ID | Severity | Debt and impact | Dependencies and closure evidence |
| --- | --- | --- | --- |
| **D1** | High | S3 adds pre-DDL optional migration ownership and a pending transition fence. Local MySQL acceptance covered partial DDL, concurrent lifecycle operations and retention of migration history through upgrades. | Setup and Framework still have separate migration runners. Agree a general migration identity, ownership and lifecycle policy in stage 9. [S3 schema and recovery](module-admission.md#schema-and-recovery) |
| **D2** | Medium | Pages owns the base `pages` schema and its revision. AdminPages owns the page ownership audit columns and the migration for `admin_table_preferences`, used by Pages, Users, and Roles. Settings owns `site_settings` and its revision, consumed by AdminSettings and the public Pages controller. Setup consumes the Admin asset manager and Auth administrator creator. Preferences, pagination, and date handling still repeat across server controllers. [Page audit columns](../../applications/annabel-cms/app/Modules/AdminPages/database/migrations/2026_08_05_000004_add_page_ownership_audit.php) · [Preferences migration](../../applications/annabel-cms/app/Modules/AdminPages/database/migrations/2026_07_26_000001_create_admin_table_preferences_table.php) · [Setup installer](../../applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php) | Agree schema and ownership before moving migrations or extracting shared services. Coordinate legacy history with D1 and shared date handling with D3. Close when declared modules boot in the supported combinations and old rows and preferences survive upgrade. |
| **D3** | Medium | Process time and injected PSR Clock coexist in page visibility, scheduled role activity, and module timestamps. Stage 3 account email uses PSR Clock for issuance and expiry and stores verification in UTC. Admin date inputs have UTC round-trip and DST tests. [Page visibility](../../applications/annabel-cms/app/Modules/Pages/Models/Page.php#L61-L75) · [User activity](../../applications/annabel-cms/app/Modules/Auth/Models/User.php#L213-L250) · [Account email](../../applications/annabel-cms/app/Modules/Auth/Services/AccountEmail.php) | Agree the time source and existing UTC storage semantics before consolidating date handling in D2. Close with deterministic tests at activation, expiry, and persistence boundaries. |
| **D4** | Medium | Vite metadata and the full JS entry are read on PHP shell requests. Admin and Setup currently carry separate asset managers and Composer publishes public CSS through a third path. Early session work can also limit public-page caching. [Bundle validation](../../applications/annabel-cms/app/Support/Assets/ViteAssetManifest.php#L156-L166) · [Build graph check](../../applications/annabel-cms/vite.shared.js#L17-L36) · [Session boot](../../packages/framework/src/Providers/SessionServiceProvider.php#L13-L24) | Use the measured resolver baseline, decide asset ownership in stage 5, and verify the deployment graph before moving validation out of the request path. Close against a measured cold/warm budget with invalidation keyed to the deployed manifest. Measure the guest session cost separately. |
| **D5** | Medium | Razor can report a line offset after a component, and component render errors lack consistent context. Include recursion and namespace fallback need a policy for external themes. [Compiler](../../packages/razor/src/Compiler.php#L500-L504) · [Component fragments](../../packages/razor/src/Components/Compilation/ComponentTemplateCompiler.php#L82-L98) · [Render context](../../packages/razor/src/Internal/RenderContext.php#L193-L202) · [View lookup](../../packages/view/src/Locator/DefaultLocator.php#L82-L94) | Coordinate with [S4](security-register.md#s4-execution-of-templates-and-admin-javascript), UI Razor parity, and the theme lookup decision. Close with nested-source diagnostics, an explicit include behavior, and compatibility evidence for any change to global fallback. |
| **D6** | Low | Stage 3 removes three unreferenced UI 1.0 release-candidate tarballs. The pinned manifest and lock use the npm registry. The supported CMS v1.1.0 tag uses its own dependencies. [Active manifest](../../applications/annabel-cms/package.json) | Closed for the stage 3 candidate. The clean Linux npm build, release packaging check, and cms/v1.1.0 upgrade path passed. |

The [roadmap](development-roadmap.md) places the recovery decisions for D1 and
D2 before an independent extension release, D4 in Asset Management, and D5
before opening Theme and Component contracts to third-party authors. The
[hardening contract](security-hardening.md) defines the executable roots
and cache policy that future lookup and asset work must preserve.

## Stage 3 Vite asset baseline

Linux AArch64, PHP 8.5.13 CLI, one process, one initial resolution and 100
repetitions per application. Each call creates a resolver and checks the
deployed manifest, asset paths, and JavaScript entry. Times are milliseconds.

| Entry | First call | Median | p95 |
| --- | ---: | ---: | ---: |
| Admin | 0.890 | 0.292 | 0.590 |
| Setup | 0.444 | 0.059 | 0.082 |

The sample measures local resolver work with the container filesystem cache
in its ordinary state. Stage 5 still needs a cold-cache and PHP-FPM request
budget. Manifest and bundle integrity checks remain active.

The stage 4 asset publisher delivers one verified UI Razor cohort in each
release. Stage 5 still needs a common policy for publisher ownership,
dependency and URL resolution, cache lifetime across release switches,
missing or corrupt assets, and rollback. D4 remains open. Measure cold and
warm PHP-FPM requests and the delivered CSS, fonts and ESM before setting
budgets. [Stage 4 evidence](ui-razor-2-acceptance.md)

## Development verification follow-ups

- **Resolved locally — refresh CMS development dependencies.** The earlier
  local development install reported the advisories below. A targeted
  refresh of the ignored development install and a subsequent
  `composer audit:cms` passed on 29 November 2026. The production lock
  already selects `v7.4.24` for both packages and passed its own audit.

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
