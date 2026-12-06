# Annabel CMS Technical Debt Register

This register tracks D1–D6 from the [architecture audit](architecture-audit-2026-11-28.md#16-technical-debt-register).
Entries remain open unless the register records closure. The proposed
sequencing applies when the corresponding feature enters scope. Security work is tracked in the [security register](security-register.md).

## Register

| ID | Severity | Debt and impact | Dependencies and closure evidence |
| --- | --- | --- | --- |
| **D1** | High | The supported CMS schema writers share an installation fence, an advisory lock, and checks on the actual MySQL session. Optional claims and transition state are committed before DDL. | The published Database guard covers runner boundaries for trusted files. Recovery B handles ambiguous outcomes outside those boundaries. [S3 schema and recovery](module-admission.md#schema-and-recovery) |
| **D2** | Medium | Pages owns the base `pages` schema and its revision. AdminPages owns the page ownership audit columns and the migration for `admin_table_preferences`, used by Pages, Users, and Roles. Settings owns `site_settings` and its revision, consumed by AdminSettings and the public Pages controller. Setup consumes the Admin asset manager and Auth administrator creator. Preferences, pagination, and date handling still repeat across server controllers. [Page audit columns](../../applications/annabel-cms/app/Modules/AdminPages/database/migrations/2026_08_05_000004_add_page_ownership_audit.php) · [Preferences migration](../../applications/annabel-cms/app/Modules/AdminPages/database/migrations/2026_07_26_000001_create_admin_table_preferences_table.php) · [Setup installer](../../applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php) | Agree schema and ownership before moving migrations or extracting shared services. Coordinate legacy history with D1 and shared date handling with D3. Close when declared modules boot in the supported combinations and old rows and preferences survive upgrade. |
| **D3** | Medium | Process time and injected PSR Clock coexist in page visibility, scheduled role activity, and module timestamps. Stage 3 account email uses PSR Clock for issuance and expiry and stores verification in UTC. Admin date inputs have UTC round-trip and DST tests. [Page visibility](../../applications/annabel-cms/app/Modules/Pages/Models/Page.php#L61-L75) · [User activity](../../applications/annabel-cms/app/Modules/Auth/Models/User.php#L213-L250) · [Account email](../../applications/annabel-cms/app/Modules/Auth/Services/AccountEmail.php) | Agree the time source and existing UTC storage semantics before consolidating date handling in D2. Close with deterministic tests at activation, expiry, and persistence boundaries. |
| **D4** | Medium | The Stage 5 catalogue replaces request-time bundle validation with one protected metadata read and generation-keyed validation, while preserving the Setup isolation boundary. | **Closed for the qualified local profile on 2026-11-30.** Stage 5 passed its approved phase budgets. Stage 6 passed its final local phase budgets and retained the metadata, static resource and Setup boundaries. [Stage 5 decision](asset-management-acceptance.md#budget-decision) · [Stage 6 decision](theme-acceptance.md#final-owner-decision-and-evaluation) |
| **D5** | Medium | With Razor 2.1.0, a failing directive on source line 5 reports line 3 after a component and line 4 inside a component. | **Closed for the qualified local profile on 2026-11-30.** Published Razor 2.1.1 retains original spans in component and slot compilation. System, Minimal and Fieldnotes each reported line 5 privately with a matching public reference. The Razor and UI Razor compatibility suites passed. [Stage 6 evidence](theme-acceptance.md#d5-razor-source-lines) |
| **D6** | Low | Stage 3 removes three unreferenced UI 1.0 release-candidate tarballs. The pinned manifest and lock use the npm registry. The supported CMS v1.1.0 tag uses its own dependencies. [Active manifest](../../applications/annabel-cms/package.json) | Closed for the stage 3 candidate. The clean Linux npm build, release packaging check, and cms/v1.1.0 upgrade path passed. |

The [roadmap](development-roadmap.md) places the recovery decisions for D1 and
D2 before an independent extension release. The
[hardening contract](security-hardening.md) defines the executable roots
and cache policy that future lookup and asset work must preserve.

## Stage 8 module ownership

ANN-006 records new table ownership with the S3 pending
transition. It rejects an unowned physical table before module DDL and
preserves the claim, data and migration history on uninstall. Optional
module ownership is checked at the declaration and lifecycle boundary.
Operator review still covers the actual SQL issued by trusted PHP.

D1 remains open for general migration identity, runner coordination and
recovery under Stage 9. D2 remains open for the listed built-in schema
and service relationships. Historical migrations and those built-in owners
retain their existing scope.

Stage 8 repeated the local D4 and D5 resource checks. The measured HTML
requests opened one scoped catalogue, opened no static JS, CSS or font
bodies, and reached 13 source-template opens for Typical, Complex and
Stress. The five matched legacy and structured routes added zero SELECTs.
D4 and D5 remain closed for the qualified local profile. The
[Stage 8 acceptance record](module-acceptance.md#a16-owner-exception)
preserves the measured HTTP budget failures and the owner's one-time
exception for the exact local runtime.

## Stage 9 lifecycle qualification

D1 remains open outside the supported CMS writer paths. Native
`migrate`, `migrate:rollback`, and `seed` use the published Database
2.3.0 guard. Setup and optional transitions enforce the same step
boundaries alongside their durable pending state. The guard checks the
actual MySQL session and protected file at each applicable checkpoint.
`migrate:status` uses the native status command and the same migration
repository. It takes the writer fence and schema lock before the
repository can initialize history. The generic `db:wipe` and
`db:truncate` commands are outside the supported CMS writer paths.

Arbitrary PHP and MySQL implicit DDL commits remain operator recovery
concerns. Execution between checkpoints can leave partial effects. The
operator must preserve the evidence and use Recovery B for a partial
mutation. The writer gate, lifecycle journal and operator checkpoints
are tracked in the [Stage 9 acceptance record](extension-lifecycle-acceptance.md).

D2 remains open. The supported bundled schema baseline and historical
ownership of Pages, Admin preferences, Settings and Setup/Auth stay in
place. The lifecycle work leaves their historical migrations and data
where they are. [Existing D2 evidence](#register) records the cases
that require a separate ownership and audit decision.

D1 and D2 remain **OPEN** after acceptance of ANN-007 and Stage 9 local closure. The accepted
paths and their remaining scope are recorded in [L07 and L08](extension-lifecycle-regression-matrix.md).

The paired Stage 10 installed SSR traces attribute three MySQL statements
to [ModuleInstallationRegistry::schemaIssues()](../../applications/annabel-cms/app/Modules/Core/Services/ModuleInstallationRegistry.php).
The published Database 2.3.0 MigrationRepository constructor issues
`CREATE TABLE IF NOT EXISTS migrations` while checking an active owner's
migration history. The table already existed in the matched installed
profiles. This is an existing read-path cost tracked under D1.

D4 and D5 remain **CLOSED for the qualified local profile**. D4 retains the
scoped catalogue, static resource, SQL, memory, and transfer checks. D5
retains source-line diagnostics for the three exact theme fixtures.
The [Stage 9 owner decision](extension-lifecycle-performance-decision.md)
accepts the exact A8 runtime with 11 recorded absolute performance FAILs
under L23. The exception applies to those measurements in their stated
profile. The D4 resource and D5 diagnostic requirements remain mandatory.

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

The stage 4 asset publisher delivered one verified UI Razor cohort per
release. Stage 5 added the shared policy for publisher ownership,
dependency and URL resolution, cache lifetime across release switches,
missing or corrupt assets, and rollback. [Stage 4 evidence](ui-razor-2-acceptance.md)

On the paired Stage 4 and Stage 5 artifacts, the cold HTTP gap came
primarily from PHP compilation and optimization in a new FPM master.
Matched archive member times brought the median cold results within
0.5 ms across all three surfaces. The record preserves the original cold
failures and the passing results under the approved phase-specific budgets.
[Original and paired measurements](asset-management-acceptance.md#d4-performance)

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

## Component qualification

D4 and D5 are closed for the qualified Stage 7 local profile. Published
Razor 2.3.0 bounds retained output, reuses each source within one render
scope and preserves source diagnostics. Resolver and Theme context p95
met the existing limits. The historical Typical failure and final Admin
warm failure remain in the record. The owner exception is specific to
the tested runtime. Deployment memory and time limits remain separate
from Razor's output bounds.
See the [component acceptance record](component-acceptance.md).
