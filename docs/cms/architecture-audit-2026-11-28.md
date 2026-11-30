# Annabel CMS Ecosystem Architecture Audit

**Audit snapshot — 28 November 2026.** This English edition preserves the
original audit of Annabel Framework, Annabel CMS, CodeMonster UI, and VueForge.
It also covers the published `codemonster-ru/ui-razor` dependency. Registry
observations and CI results refer to that snapshot. See the
[architecture baseline](architecture-baseline.md) for decisions approved after
the audit and the [security register](security-register.md) for follow-up under
the [project security policy](../../SECURITY.md).

## 1. Executive Summary

Annabel CMS has a working modular monolith. The immediate commercial release
priorities are authorization boundaries, protected first installation, and a
reproducible release. The Framework provides DI, HTTP, migrations, events,
sessions, cache, and Razor. CMS builds on that foundation with web setup,
accounts, roles, pages, administrative screens, and local module management.
The existing application and UI architecture can support further development.
[Annabel Framework · Bootstrapper::run][source-001] · [Annabel CMS · bootstrap][source-002] · [Annabel CMS · ModuleManager::bootAll][source-003]

1. **Admin and Setup already migrated to CodeMonster UI 2.0 on `main`.** The
   latest CMS GitHub Release, `v1.1.0`, still carries VueForge. Updating the
   source branch requires a small package refresh and acceptance checks.
   Existing customers require a new release and a tested upgrade path.
   [CMS · package.json L12][source-004] · [CMS v1.1.0 · lockfile][source-005] · [annabel-cms · release v1.1.0][source-006]
2. **Public Razor SSR exists and has an integration test.** The current page
   uses server components and CodeMonster UI CSS. Theme selection, CMS blocks,
   and client-side Vanilla initialization remain future work. The published
   Composer adapter ships 1.x CSS, so 2.x markup and controller compatibility
   needs component-level validation. [CMS Pages · show.razor.php L11][source-007] · [CMS · testCodeMonsterUiRendersThePublicRazorPage][source-008] · [ui-razor · manifest.json L4-L31][source-009]
3. **The existing trust boundary limits third-party extensions.** Delegated
   user and role mutations lack a separate grant check. Setup relies on
   environmental isolation before creating the first administrator. Module
   discovery executes `module.php` before checking activation. Treat these as
   separate admission and release concerns. [CMS AdminUsers · web.php L38][source-010] · [CMS Setup · web.php L7][source-011] · [CMS · ModuleManager::discover][source-012]

The audit recommended a first release with trusted extensions built in the same
pipeline and an exercised upgrade from an existing installation. A public
extension catalog depends on a stable lifecycle, trust policy, and compatible
releases. These were audit recommendations at the time of the snapshot.

## 2. Repository Inventory

| Project | Audited branch and commit | Purpose and release evidence |
| --- | --- | --- |
| `codemonster-ru/annabel` | `main`, `41807ad66ceba165290a61b3234dae909f874f9d` | Canonical monorepo. 28 PHP packages, the skeleton, CMS, docs, and CI. Local HEAD matched GitHub. [annabel · source revision][source-013] |
| Annabel Framework | Split `main`, `51125e1d0d4058b92fe880c847fb356f67871ddc` | Split tree matched `packages/framework` in the audited monorepo. Composer package `codemonster-ru/annabel` requires PHP `>=8.2`. Packagist exposed `v1.17.1` and a separate Razor `v2.1.0`. [Framework split][source-014] · [Packagist · codemonster-ru/annabel][source-015] · [Packagist · codemonster-ru/razor][source-016] |
| Annabel CMS | Split `main`, `a739d2309953e85542aca1d216abaae93f7839c8` | Split tree matched `applications/annabel-cms`. Latest GitHub Release `v1.1.0` pointed to `08f51b0687cc7dc9f5d943d5cc77380aeb3557c2`. The Packagist endpoint `packagist.org/packages/codemonster-ru/annabel-cms.json` returned HTTP 404 for the declared CMS project. The audited README directs users to GitHub Releases. [CMS split][source-017] · [CMS README][source-018] |
| `codemonster-ru/ui` | `main`, `28e7f62efaf9b9e95b7b902203e4ce8f1411a283` | Local HEAD matched GitHub. Seven publishable npm workspaces. Source manifest versions and npm `latest` differed. `ui-vue@2.0.2` reported `gitHead` `492a5d7eee84ebe1b4547f9c9882fd619a44c69e`. [UI main][source-020] · [npm · @codemonster-ru/ui-vue/2.0.2][source-021] |
| `codemonster-ru/vueforge` | Archived `main`, `5adf523952078148871d7278fae3f809624e9da1` | Eight npm packages. Source was read from the public archive at this commit. All eight latest npm versions carried deprecation notices with migration guidance. [vueforge · source revision][source-022] · [npm · @codemonster-ru/vueforge-core/latest][source-023] |
| `codemonster-ru/ui-razor` | Split `main`, `04cba3a3efea9c9392fe3171031e0b3804dd2749` | CMS Composer dependency. Published `v1.1.0` at `cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b` supplied PHP components and packaged CSS. [ui-razor · source revision][source-024] · [Packagist][source-025] |

Framework and CMS split repositories are generated with `git subtree split`.
Tree SHA equality verifies their source contents against the monorepo even
though commit SHAs differ. Local tags contained an incomplete view of published
Framework releases, so publication was checked against Packagist and GitHub.
[annabel · split.yml L49][source-026]

## 3. Current Architecture (AS-IS)

The CMS is a modular monolith with two browser entry points and a server-rendered
public site. `public/index.php` loads the application, the Framework initializes
first, and the CMS runs `Core\ModuleServiceProvider`. Framework owns HTTP/CLI
execution and infrastructure. CMS owns install, product schema, accounts,
authorization, modules, and pages. Admin and Setup each mount a Vue app in a
PHP shell. Server routing selects an Admin screen ID. Public Pages returns
Razor HTML and uses a separate PHP 404 template. [CMS · HTTP entrypoint][source-027] · [CMS · Admin shell][source-028] · [CMS · Setup entrypoint][source-029] · [CMS · PageController::render][source-030]

Framework discovery handles Composer service providers and application
attributes. CMS module discovery handles routes, views, providers, permissions,
navigation, and database paths from `app/Modules`. The split follows their
responsibilities. Setup uses low-level migration and container classes, so a
change to those contracts requires testing Framework and CMS together. [Framework · Bootstrapper::resolveProviders][source-031] · [Framework · PackageManifest::discover][source-032] · [CMS · CmsInstaller::withRuntimeDatabase][source-033]

## 4. Dependency Map

```mermaid
flowchart LR
    CMS["Annabel CMS"] --> FW["Annabel Framework"]
    FW --> CORE["HTTP · Router · DB · Auth · Session · Cache · Events"]
    FW --> VIEW["View · PHP · Razor"]
    CMS --> ADMIN["Admin / Setup · Vue"]
    ADMIN --> UI["CodeMonster UI npm 2.x"]
    CMS --> PUBLIC["Pages · Razor SSR"]
    PUBLIC --> RAZORUI["UI Razor Composer 1.1"]
    RAZORUI --> VIEW
    RAZORUI --> CSS["Packaged UI CSS / tokens 1.x"]
    RELEASE["CMS GitHub Release v1.1.0"] --> VF["VueForge 1.x"]
```

- **Production PHP.** CMS declares `annabel ^1.17.1`, `database ^2.1.1`,
  `view ^2.3`, `ui-razor ^1.1.0`, and infrastructure dependencies. Framework
  `v1.17.1` requires Database `^2.2`, Security `^1.2`, and Session `^2.1`.
  Matching stable versions were available. CMS CI uses a separate Composer
  manifest with local path packages. A clean production-manifest installation
  is a separate release criterion. [CMS · production Composer][source-034] · [CMS · development Composer][source-035] · [annabel-framework · composer.json L13-L53][source-036]
- **Dependency graphs.** Static analysis of `require` in 29 local manifests
  found no PHP package cycles. The ten built-in CMS module manifests were also
  acyclic. Test order is `Core`, `Auth`, `Settings`, `Admin`, `AdminModules`,
  `Pages`, `AdminPages`, `AdminSettings`, `AdminUsers`, `Setup`. Class and table
  dependencies that the manifests miss are listed in section 6. [Annabel · architecture-check.php][source-037] · [CMS · testModulesBootInDependencyOrderAndContractsResolve][source-038]
- **VueForge consumers.** Published `vue-ssg-core@2.1.0` depends on VueForge.
  Version `2.2.1` has removed it. The Docs checkout retains VueForge entries in
  its catalog. Earlier consumers are relevant to any npm retention decision.
  [npm · Vue SSG Core 2.1.0][source-039] · [npm · Vue SSG Core 2.2.1][source-040] · [Docs · packages.config.json L12][source-041]

## 5. Framework Assessment

| Area | Status | Implementation and CMS implications |
| --- | --- | --- |
| Core, container, bootstrap | Implemented | `Application` coordinates startup and kernel. The container binds services and instances, supports singletons and reflection DI, and providers have registration and boot phases. **High** for persistent workers or in-process multisite operation. Application, global config, and ORM retain process state. A request scope or qualified process isolation would be required. [Framework · Application][source-042] · [Framework · Container::make][source-043] · [Framework · ORM resolver][source-044] |
| HTTP, routes, middleware | Implemented | `Kernel` runs middleware, dispatch, response normalization, and exception handling. Attribute routes, groups, and aliases exist. **High** for an external route SDK. Malformed middleware entries can be skipped and warnings depend on `display_errors`. Exact route duplicates fail. Overlapping patterns match in registration order. Validate extension middleware and assign route ownership. [Framework · Kernel::handle][source-045] · [Framework · normalizeMiddlewareList][source-046] · [Router · RouteCollection][source-047] |
| Events | Implemented | Synchronous PSR-14 dispatch and listener registration. **Medium** for external extensions. CMS still needs an explicit lifecycle event contract, handler ordering and error behavior, and any delivery guarantees it chooses to offer. [Framework · EventServiceProvider][source-048] · [Events · EventDispatcher::dispatch][source-049] |
| Config and cache | Implemented | `.env`, PHP config and config cache, PSR Clock, PSR cache bindings, and array/file/Redis stores. **Medium** for CMS. Shared cache scope, publication and theme invalidation, and cache keys by site and language belong to CMS. [Framework · CoreServiceProvider::register][source-050] · [Framework · CacheServiceProvider][source-051] · [Cache · CacheManager::createStore][source-052] |
| Database, ORM, migrations, seeders | Implemented | DatabaseManager, connections, ORM, and console are integrated. **High** for extensions. Migration discovery indexes names by basename in a common journal, and rollback is batch-scoped. Collision can skip a migration. MySQL DDL may commit independently. Extension-scoped identity and partial-failure recovery are needed. [Database · Migrator::migrate][source-053] · [database · Migrator.php L121][source-054] · [Database · Connection, MySQL DDL][source-055] |
| Packages and extension hooks | Implemented | Composer provider metadata and cache, attributes, interfaces, `ResourcePublisher`, and Vite helpers. **Medium** for external packages. Framework gives applications trusted code loading and resource publishing. CMS owns package admission, product compatibility, and release integrity. [Framework · PackageManifest::providers][source-056] · [Framework · ResourcePublisher::publish][source-057] · [Framework · Assets\Vite][source-058] |
| Views and localization | Views and Razor implemented. Translation service not implemented in the inspected stack. | Framework registers PHP and Razor. `view-ssr` and `ssr-bridge` exist separately. CMS uses PHP/Razor. Date formatting and a site locale provide metadata and formatting. Message catalogs and CMS locale negotiation were absent. [Framework · ViewServiceProvider::register][source-059] · [Annabel · SsrEngine][source-060] · [CMS · SiteSettings][source-061] |
| Errors, security, public APIs | Framework primitives implemented. CMS production profile partially implemented. | Kernel handles errors and validation responses, `SmartExceptionHandler` uses `APP_DEBUG`, and Framework provides CSRF, guards, sessions, and throttling. API contract and snapshot checks distinguish package internals. **Medium** for the future CMS extension API. Equivalent CMS contract checks are absent. [Framework · Kernel::handleException][source-062] · [Framework · exception handler binding][source-063] · [Annabel · API contracts][source-064] |

Framework changes with the highest product value are strict extension
middleware validation, durable migration identity, accurate Razor diagnostics,
and a documented template resolution policy. CMS owns themes, block data,
extension distribution, and the commercial model.

## 6. CMS Assessment

| Area | Status | Implementation and implications |
| --- | --- | --- |
| Bootstrap and configuration | Implemented | CMS composes Framework config and env with product DB, session, security, and version settings. `SiteSettings` persists site settings in the DB. Setup writes the DB configuration and installation marker. [CMS · bootstrap/app.php][source-002] · [CMS · CmsInstaller::install][source-065] · [CMS · SiteSettings][source-061] |
| Installation | Partially implemented | The web wizard checks requirements, MySQL, and administrator data and runs migration, seeding, and account creation. **High.** Config, DB, and marker are written in sequence. A partial failure can leave a nonempty DB that the next setup attempt refuses. [CMS · SetupController::install][source-066] · [CMS Setup · DatabaseProbe.php L55][source-067] · [CMS · InstallationState::markInstalled][source-068] |
| Authentication and authorization | Authentication implemented. Delegation requires redesign. | Login, logout, password checks, expiry, session/CSRF regeneration, remember-me, and reset exist. Admin consumes Auth interfaces. `RequirePermission` checks codes and `PagePolicy` adds object checks. See S1 for gaps around users and roles. [CMS · AuthenticationService][source-069] · [CMS · SessionUserService][source-070] · [CMS · RequirePermission::handle][source-071] · [CMS · PagePolicy][source-072] |
| Content and public URLs | Partially implemented | `/` resolves `home` and `/pages/{slug}` resolves an active page. There is text, SEO data, slug, order, active window, and ownership. Revisions, moderation, media, localized variants, and blocks are absent. `pages.publish` governs activity/time changes. `pages.update` changes to active page content, title, or slug are immediately public. **High** if moderation is promised. Otherwise this is current editorial behavior to document. [CMS Pages · web.php L6][source-073] · [CMS · PageResolver][source-074] · [CMS AdminPages · PageManagementController.php L263][source-075] |
| Admin API | Implemented for bundled screens. Stable external API not implemented. | `/admin/*` provides JSON for content, users, roles, settings, modules, and update inventory. Frontend routes and payloads are screen-specific. An external API version, schema, and compatibility policy are absent. [CMS AdminPages · web.php][source-076] · [CMS AdminUsers · web.php L25][source-077] · [CMS AdminModules · web.php][source-078] |
| Localization | Partially implemented | Settings stores the site language and public templates set HTML `lang`. Admin boot contains `locale`, while Admin and Setup shells set `lang="en"` and components hold inline strings. **Medium** for a localized product. [CMS · AdminShellRenderer, boot data][source-079] · [CMS · Admin HTML shell][source-028] · [CMS · Setup HTML shell][source-080] |

Module boundary findings are **Medium** today and **High** before a public
Module Standard.

- **Schema ownership.** `Pages\Page` consumes ownership fields migrated by
  AdminPages. AdminUsers uses the `admin_table_preferences` table from AdminPages
  without a manifest dependency. A different module set can miss the required
  schema. [CMS Pages · Page.php L9][source-081] · [CMS AdminPages · 2026_08_05_000004_add_page_ownership_audit.php L7][source-082] · [CMS · UserListController, preferences][source-083] · [CMS AdminUsers · module.php L11][source-084]
- **Hidden dependencies and substitution.** Setup declares Core but injects
  Auth's `AdminAccountCreator`. AdminPages resolves `AuthorizationInterface`
  and requires the concrete `AuthorizationService` for policy registration.
  AdminModules uses Core through a transitive dependency. The complete module
  set currently masks parts of this coupling. [CMS Setup · module.php L13][source-085] · [CMS · CmsInstaller, constructor][source-086] · [CMS · AdminPages provider][source-087] · [CMS AdminModules · SystemUpdateController.php L18][source-088]

## 7. Administration Assessment

**Source stack — Implemented.** `main` has Vue `3.5.35`, Vite `8.0.16`,
`@vitejs/plugin-vue` `6.0.7`, UI Vue/CSS/Tokens/Icons `2.0.0`, and transitive UI
Runtime `2.0.0` and `floater.js` `1.0.11`. Both entries mount Vue and import
shared CSS and tokens. The `v1.1.0` release lock contains VueForge Core `1.30.0`,
Layouts `1.17.0`, Icons `1.4.0`, and Theme `1.2.4`. Those packages supply actual
UI, layout, icon and theme behavior in that release. [CMS main · lockfile][source-089] · [CMS · Admin main.js][source-090] · [CMS · Setup main.js][source-029] · [CMS v1.1.0 · lockfile][source-005]

On `main`, server navigation still uses string `leadingIcon` values. The
`VueIconify` export from `@codemonster-ru/ui-vue/historical` now maps them to
`CmIcon` geometry. Keep that contract pending a stable icon ID list. Replacing
CMS layout, form, or theme wrappers with `ui-layouts` is an independent change.
CodeBlock and Playground are absent from the CMS. **Medium** for extension icon
compatibility and **Low** for the inactive tracked UI release-candidate archives.
[CMS · AdminNavigationRegistry, leadingIcon][source-091] · [CMS · AppNavMenuItem][source-092] · [UI · VueIconify][source-093]

The archived VueForge project contains Core `2.4.0` and `Vf*` APIs, Layouts
`2.1.2` with responsive layouts, Icons `3.2.0`, Theme `2.0.1`, Shiki-based
CodeBlock `4.0.1`, and Playground packages `3.0.1`, `2.1.0`, and `1.0.0`.
CodeBlock and Vue SFC execution have separate successors in CodeMonster UI
Devtools. The CMS source branch has no remaining VueForge dependency. Existing
installations with prior lockfiles depend on the old packages staying available.
[VueForge · createVueForgeCore][source-094] · [VueForge · Theme runtime][source-095] · [VueForge · Playground iframe runtime][source-096] · [ui · migrate-from-vueforge.md L9][source-097]

**Compatibility with newer UI packages — Partially implemented.** Both the
pinned and then-current npm archives exposed all 15 UI Vue root names used by
CMS, `VueIconify`, 13 named icons, and both CSS entries. Vue `^3.5.0` is
compatible. UI requires Node `^22.22.3 || ^24.15.0 || >=26.0.0`. The package
update appears small at the API level. Acceptance must build both entries and
cover login, reset, Setup, CRUD, navigation, overlays, responsive layout and
theme. Read-only checks resolved 22 Admin assets and 3 Setup assets in the
tracked manifests. Browser behavior remained unverified in this audit. [npm · UI Vue 2.0.2][source-021] · [npm · UI Icons 2.0.3][source-098] · [CMS · ViteAssetManifest::entrypoints][source-099]

**Admin extensibility — Partially implemented.** A Vite glob eagerly discovers
descriptors at build time and lazily loads screens. Navigation and permissions
stay on the server. Duplicate IDs or malformed loaders can prevent Admin from
mounting. A supported extension API needs namespaced IDs, a host API version,
server authorization, and screen-local error handling. A trusted extension
compiled into the deployment fits the current architecture. Loading external
JavaScript at runtime would require a distinct trust decision. [CMS · adminFeatures.js][source-100] · [CMS · AdminApp.vue][source-101]

## 8. Template Engine Assessment

| Capability | Status | Implementation and constraints |
| --- | --- | --- |
| Parsing and compilation | Implemented | `Compiler` scans Razor syntax and passes component fragments to `ComponentTemplateCompiler`. `RazorEngine::evaluate` resolves, compiles, and includes the generated PHP under output buffering. [Annabel Razor · Compiler][source-102] · [Annabel Razor · RazorEngine::evaluate][source-103] |
| Expressions and control flow | Implemented | Escaped/raw output, `if/elseif/else`, `foreach`, `for`, `while`, `switch`, `break/continue`. Expressions are PHP. [razor · Compiler.php L146][source-104] · [razor · RazorEngineTest.php L38][source-105] |
| Escaping | HTML implemented. Context-specific safety partially implemented. | `htmlspecialchars` supports ordinary HTML contexts. Raw output and `RenderedHtml` carry expressly trusted HTML. URL, JavaScript, CSS, allowed HTML, and mixed attribute values require their own rules. **High** when arbitrary rich text or attributes become available. [razor · RenderContext.php L141][source-106] · [Annabel Razor · RenderedHtml][source-107] |
| Layouts, sections, inheritance, includes | Implemented | `@extends`, `@section`, `@yield`, `@include`, nested layouts, and layout cycle detection. Includes capture scope and accept explicit data. Include recursion lacks a distinct guard in the inspected path. Locator enforces the physical root, then permits global fallback for `namespace::view`. **Medium** for theme override predictability. [razor · RenderContext.php L40][source-108] · [Annabel View · DefaultLocator::resolve][source-109] · [view · DefaultLocator.php L82][source-110] |
| Components and slots | Implemented | `ComponentRegistry`, provider and component contracts, props, and lazy named/default slots. Registered prefixes are validated. This is a rendering contract on which CMS can build a separate block schema. [Annabel Razor · ComponentRegistry][source-111] · [razor · ComponentContractsTest.php L15][source-112] |
| Filters and syntax extensions | Public filter registry and custom directive API not implemented. Component providers implemented. | Compiler directives are fixed. Expressions can call ordinary PHP functions. Component providers and documented helpers offer an extension path without changing the language. [razor · Compiler.php L233][source-113] · [annabel · api-support.php L72][source-114] |
| Compiled cache and diagnostics | Cache implemented. Diagnostics partially implemented. | The cache key includes source and resolver information. The compiler atomically replaces a cache file. A read-only in-memory check reported a directive on original line 4 as line 3 after a component split. **Medium** for third-party theme diagnostics. [Annabel Razor · Compiler::compile][source-115] · [razor · ComponentTemplateCompiler.php L82][source-116] · [Annabel Razor · Compiler::syntaxError][source-117] |
| Vanilla SSR integration | Partially implemented in CMS | Razor and UI CSS already supply server HTML. Interactive components need an agreed DOM contract and selected `CmRuntime` controllers. [CMS · CodeMonsterUiServiceProvider::register][source-118] · [UI · CmRuntime][source-119] |

Razor suits themes delivered as trusted application code. Allowing authors
outside that trust boundary to edit executable templates would create a
**Critical** risk. Data-only editor inputs and validated component fields are
the corresponding product boundary. Framework uses `storage/cache/views`.
Published UI Razor defaults to a predictable system temporary directory path.
If installations share a host, qualify ownership and permissions of both
cache paths. [framework · ViewServiceProvider.php L46][source-120] · [UI Razor · UiComponentProvider::__construct][source-121]

## 9. CodeMonster UI Integration Assessment

The multi-platform library is **Implemented**. CSS variables, canonical HTML,
`data-cm-*` hooks, ARIA and state are shared. Vue owns props, slots, emits, and
component state. Vanilla enhances existing HTML through controller factories.
[ui · README.md][source-122] · [UI · Vue exports][source-123] · [UI · Runtime exports][source-124]

| Audited npm `latest` | Responsibility |
| --- | --- |
| `@codemonster-ru/ui-vue` `2.0.2` and `ui-layouts` `2.0.3` | Vue components, application shells and layout regions. `ui-vue` offers main and historical APIs. [Vue npm][source-125] · [Layouts npm][source-126] |
| `ui-css`, `ui-tokens`, `ui-utilities` `2.0.2` | Combined and per-component CSS, tokens, breakpoints, and optional utilities. CSS implements `light`, `dark`, and `system` before any JS loads. [UI · CSS composition][source-127] · [UI · token CSS generator][source-128] · [Utilities npm][source-129] |
| `ui-runtime` `2.0.2` and `ui-icons` `2.0.3` | Vanilla controllers/events and icon catalog/geometry. Vanilla uses CSS, tokens, and optional Runtime. No standalone `ui-vanilla` package was found. [runtime · runtime.ts L16][source-130] · [Runtime npm][source-131] · [Icons npm][source-132] |

**Asset Management — Partially implemented, Medium.** Admin and Setup have
hashed Vite manifests with fixed PHP manager paths. Module asset descriptors
remain metadata. Composer publishes public CSS through another path. All 47
SHA-256 hashes in the published UI Razor archive matched. All artifacts were
CSS from `ui-css 1.1.0` and `ui-tokens 1.0.1`. `AssetPublisher` replaces files
atomically one by one. A cross-file release switch is absent. The current
static page remains independently usable. Selected UI 2.x interactive
components need compatible PHP markup, CSS, events, and controllers. [CMS · AdminAssetManager][source-133] · [CMS · SetupAssetManager][source-134] · [CMS · publish-code-monster-ui-assets L6][source-135] · [UI Razor · AssetPublisher::publish][source-136]

The audit considered two paths. One was to retain UI Razor and align the server
adapter and UI resources as one release cohort. The other was to author a
limited set of canonical Razor templates in CMS if a coordinated release was
unavailable. Both use server HTML and selective `register/start/observe/stop`
for client enhancement. Acceptance should cover intended native no-JS behavior,
focus and keyboard interaction, unique IDs, cleanup, and distinct DOM ownership
between Vue and Vanilla. The subsequent baseline records the owner's choice.
[UI · CmRuntime, lifecycle][source-119] · [ui · runtime.mjs L31][source-137]

## 10. Theme System Readiness

**Theme Standard — Not implemented.** Existing primitives are namespaced View
lookup, Razor layouts/sections, a public template, and shared UI tokens. Pages
hardcodes `pages::show` and `pages::not-found`. Admin theme switching only
changes the panel color scheme. A theme registry, active theme, override and
fallback policy, compatible assets, preview, and rollback are absent. **High**
before opening a Theme SDK, because matching view names need a deterministic
lookup policy. [CMS · PageController::render][source-030] · [CMS · AppThemeProvider][source-138] · [Annabel View · DefaultLocator::pathsLookup][source-110]

The proposed sequence was a system theme with explicit entry points and asset
ownership, followed by a second trusted theme that tests fallback, preview,
removal, and cache invalidation. Existing URLs, 404 behavior, and plain-text
stored content should survive that change.

## 11. Component System Readiness

| Layer | Status | Contract needed |
| --- | --- | --- |
| Server Razor UI components | Implemented | The `cm` provider exists. External authors need documented props, slots, and namespace ownership. [CMS · CodeMonsterUiServiceProvider][source-118] · [UI Razor · UiComponentProvider::components][source-139] |
| Persisted CMS blocks and editor | Not implemented | Pages store text. A block needs a stable type ID, schema version, props validation, preview, a server renderer, data migration, and missing-type behavior. **High** for external blocks because saved content needs a recovery path after extension removal. [CMS Pages · Page.php L25][source-140] · [CMS Pages · show.razor.php L32][source-141] |
| Public client components | Not implemented in CMS | UI Runtime exists upstream. CMS needs safe configuration, per-type assets and attach/detach. A first interactive block must prove parity and its agreed no-JS behavior. [UI · CmRuntime][source-119] · [CMS Pages · show.razor.php L31][source-142] |

## 12. Module System Readiness

| Standard | Status | Existing behavior and gap |
| --- | --- | --- |
| Module Standard | Partially implemented | `ModuleDefinition` and `ModuleManager` have name, version, named dependencies, system flag, provider, routes, views, migrations/seeders, permissions/navigation, and asset metadata. Sorting detects missing and cyclic dependencies. A supported contract needs version ranges, stable IDs, namespaces, capability boundaries, and routes conflict checks. [CMS · ModuleDefinition][source-143] · [CMS Core · ModuleManager.php L173][source-144] |
| Extension Lifecycle Standard | Requires redesign for external extensions | The registry tracks installed version and enabled state. Install migrates and seeds previously deployed code. Activation checks dependencies. Update migrates and records the version. Uninstall removes the registry entry and retains code/data. Boot uses enabled state and may load changed code before its schema update. **High** for availability and consistency. Stage the update, admit the candidate, switch versions, serialize operations, and define recovery. [CMS Core · ModuleInstaller.php L23][source-145] · [CMS · ModuleActivationManager::disable][source-146] · [CMS · ModuleUpdater::update][source-147] |
| Asset Management Standard | Partially implemented | Vite and Composer cover bundled consumers. Extension ownership, dependency versions, coherent switch, CSP and cache behavior remain open. [CMS · ViteAssetManifest][source-099] · [CMS · ModuleManager, metadata][source-144] |
| Extension Distribution Standard | Not implemented | The updates screen lists local data. Remote version, check and update fields return `null`. No source, provenance verification, admission, or revocation path was found. [CMS · SystemUpdateController::data][source-148] |

All ten bundled manifests are system modules. Test a trusted optional module
with its own migration, assets, policy, Admin screen and version update before
publishing an extension standard. This exercises the optional lifecycle apart
from bundled application startup. [CMS Core · ModuleManager.php L39][source-149] · [CMS · ModuleInstallerTest.php][source-150]

## 13. Security Assessment

Severity describes the consequences under the stated conditions. Source and
configuration evidence was reviewed. Live production exploitation was outside
the audit. The [security register](security-register.md) provides proposed
acceptance criteria and regression coverage for these findings.

| ID | Severity and evidence state | Source finding and consequences |
| --- | --- | --- |
| **S1** | **Critical, source-confirmed.** Delegated access and privileges | `users.create` and `users.update` permit password and role changes without a separate actor/target/grant policy. Role mutation checks known permissions without limiting who may grant them. The `admin` role bypasses authorization. Delegated operators can obtain or grant administrative powers. Define grant authority, target and credential checks, and last administrator protection. [CMS · AdminUsers routes][source-010] · [CMS · UserListController::save][source-151] · [CMS AdminUsers · RoleListController.php L262][source-152] · [CMS · AuthorizationService::allows][source-153] |
| **S2** | **Critical if pre-install setup is publicly reachable.** Bootstrap authority | The installation guard relies on the marker, and first-admin creation has no application-level operator check. The database check uses the submitted MySQL destination and runs DDL. External deployment controls were unknown. Qualify first-install authority, reachable DBs, and recovery. [CMS · Setup routes][source-011] · [CMS · RedirectIfInstalled::handle][source-154] · [CMS · DatabaseProbe][source-155] |
| **S3** | **Critical for untrusted PHP admission. High for boot integrity.** Module discovery | Discovery executes `module.php` before activation checks. Any registry exception returns `null`, after which optional module filtering is skipped. Modules present on first install and modules enrolled later can get different activation treatment. An external upload path was not established. Require non-executing admission metadata and explicit registry failure behavior. [CMS · ModuleManager::bootAll][source-149] · [CMS · ModuleManager::discover][source-012] · [CMS · ModuleInstallationRegistry::records][source-156] |
| **S4** | **Critical if untrusted Razor or Admin JS is accepted.** Execution context | Razor runs in the application's PHP process. Admin JS running in its origin has access to boot data, DOM, and actions in the active session. Package origin checks establish provenance. A lower-trust execution model would need its own data or runtime boundary and constrained interface. [Annabel Razor · RazorEngine::evaluate][source-103] · [CMS · Admin bootstrap][source-028] |
| **S5** | **High.** Password reset and session revocation | The mailer builds reset URLs from request scheme/host, including `HTTP_HOST`. Risk depends on proxy and trusted-origin controls. The single-use token is validated before the write transaction. Remember credentials are cleared, while centralized revocation of existing sessions was not found. [CMS · AdminPasswordResetMailer][source-157] · [Annabel HTTP · Request::host][source-158] · [CMS · AdminPasswordResetController, reset][source-159] |
| **S6** | **High for production.** Session, remember-me, and throttle settings | Secure cookies default to false. A missing session key leaves encryption unconfigured. Remember-me has browser expiry but lacks verified server TTL and rotation on consumption. The default throttle uses session storage, which remains per session even when backed by Redis. Qualify the production settings explicitly. [CMS · session config][source-160] · [Framework · session encryption options][source-161] · [CMS · RememberMeService][source-162] · [Framework · throttle storage][source-163] |

Existing controls include per-request identity refresh on protected routes,
`RequirePermission`, `PagePolicy`, CSRF, session regeneration, password and
token hashing, escaped page text, and escaped JSON bootstrap. Open semantics
include whether removing `admin.access` should invalidate access to all Admin
routes, and which stable icon IDs can be exposed to extension authors. `CmIcon`
uses `v-html` for trusted SVG geometry. [CMS · RequirePermission::handle][source-071] · [CMS · AdminAuthController, admin.access][source-164] · [UI · CmIcon, v-html][source-165]

## 14. Testing and Documentation Assessment

Framework and UI automated checks are **Implemented**. Full CMS release
qualification is **Partially implemented**.

| Evidence | Result and scope |
| --- | --- |
| Local static checks | **PASS.** Architecture check covered 28 packages and 300 classes. API contract check covered 28 packages and 300 symbols. API snapshot contained 274 symbols. Release packaging validated 30 public manifests. Hygiene included 28 packages, skeleton, and CMS. PHP lint passed for 241 Framework/CMS/Razor source files, excluding `.razor.php` templates. [Annabel · quality scripts][source-166] |
| Hosted Annabel CI | **Success at exact SHA** `41807ad6`. GitHub returned 93 successful jobs for `Tests`, including PHP 8.2/8.3/8.4 CMS checks, MySQL, and Redis. `Split Packages` also succeeded. MySQL covers Framework throttle. Redis covers throttle and sessions. A full CMS MySQL installation is outside those jobs. [annabel · Actions 46033583726][source-167] · [annabel · Actions 46033583813][source-168] · [annabel · tests.yml L152][source-169] |
| Hosted CodeMonster UI CI | **Success at exact SHA** `28e7f62e`, eight jobs including Chromium parity. Build, lint, types, contracts, accessibility, release preparation, consumer packaging, and budgets are in CI. CMS browser acceptance remains an independent test. [ui · Actions 46005901827][source-170] · [UI · workflow][source-171] |
| CMS tests and artifacts | 15 test files. `AdminHttpTest` covers CSRF, permissions, ownership and module actions. Fixtures replace parts of runtime state and services. CI publishes CSS and builds Admin. The test command does not rebuild Setup from clean input. Locally verified saved asset paths, npm tarball exports, and Composer CSS hashes. PHPUnit, fresh builds, and browser E2E were not run locally during this audit. [CMS · AdminHttpTest][source-172] · [CMS · fixtures][source-173] · [CMS · composer.dev.json, test script][source-174] |

Documentation is **Partially implemented**. Framework provides package guides
and an API snapshot. The CMS architecture page explains module lifecycle, but
its public-contract rule differs from the source dependencies in section 6.
The `v1.1.0` README advertises a Composer install path with an absent Packagist
entry. `main` refers to GitHub Releases, whose latest archive still contains
the legacy frontend. Razor component documentation is ambiguous about unknown
tags under registered prefixes versus passthrough for unregistered tags.
External developer guidance needs to accompany a tested release and reference
extension. [annabel · cms-architecture.md L5][source-175] · [annabel · components.md L18][source-176] · [CMS v1.1.0 · README][source-177]

## 15. Architecture Risks

| Risk | Severity | Trigger and consequence |
| --- | --- | --- |
| Insufficient authority isolation | Critical | Delegation of `users.*`/`roles.*`, public pre-install, or acceptance of code from untrusted authors can lead to administrative control. Use independent acceptance checks for S1–S4. |
| Code, schema, and registry mismatch | High | An update of an enabled module or failed DDL can boot a partially compatible system. Define staging, recovery, and migration identity first. See sections 5 and 12. |
| Released artifact differs from the tested tree | High | CMS tag, `main`, and production package resolution diverge. CI uses local path packages. Qualify the published artifact by digest and test upgrade from `v1.1.0`. See sections 2 and 14. |
| Premature public SDK | High | Publishing existing PHP classes, JSON routes, CSS, and migration names as public API would freeze hidden coupling. Define a small supported contract and test it with a reference consumer. See sections 6–12. |
| Unqualified production topology | Requires investigation. High if multi-node. | Redis shares session state. Setup's marker remains local. The Dockerfile installs dependencies and builds assets on startup, and development Compose enables `APP_DEBUG`. A production profile needs shared installation-state handling where applicable, an immutable artifact, health checks, and restore testing. [CMS · Dockerfile startup][source-178] · [Annabel · CMS dev Compose][source-179] · [CMS · Setup state binding][source-180] |

## 16. Technical Debt Register

| ID | Severity | Debt, effect, and proposed closure |
| --- | --- | --- |
| **D1** | High | Setup, module install/update and Framework wire migration and seeding flows independently. Agree migration identities and recovery before unifying behavior. Close with initial installs and upgrades that cover basename collision and partial DDL. [CMS · CmsInstaller::runMigrations][source-181] · [CMS · ModuleUpdater::migrate][source-182] |
| **D2** | Medium | Hidden schema ownership and repeated pagination, preferences and date conversions. Decide who owns page fields and preferences. Validate existing schema upgrades and supported module combinations. Preserve migration history. [CMS · PageManagementController, preferences][source-183] · [CMS · RoleListController, preferences][source-184] |
| **D3** | Medium | Some domain activity windows and timestamps use system time directly while others use PSR Clock. One controllable time source should support publication, role activity and module update boundary tests. [CMS · Page::findActiveBySlug][source-185] · [CMS · ModuleInstallationRegistry, timestamps][source-186] |
| **D4** | Medium | `ViteAssetManifest` reads the manifest and full JS entry on shell requests. Tracked Admin and Setup entries were about 409/391 kB of raw JS before lazy chunks. No latency was measured. Measure cold and warm requests, validate the deployment graph on publish, and cache metadata by release. Measure early guest session cost separately before shared HTTP caching. [CMS · ViteAssetManifest::isValidBundle][source-187] · [CMS · vite.shared.js L17][source-188] · [Framework · eager session boot][source-189] |
| **D5** | Medium | Razor diagnostics and namespaced lookup are hard to support across third-party themes. Retain the correct source line after component splits, show the failing component name, and exercise fallback behavior. [Annabel Razor · Compiler::syntaxError][source-117] · [Annabel Razor · RenderContext::renderComponent][source-190] |
| **D6** | Low | Three stale UI 1.0 release-candidate tarballs remain in the CMS tree despite active registry dependencies. Verify release consumers and document one source of dependencies. [CMS · package.json L12][source-004] · [CMS · codemonster-ui][source-191] |

## 17. Target Architecture Options (TO-BE)

These were proposals at the time of the audit. The
[architecture baseline](architecture-baseline.md#approved-direction) records
the owner's subsequent decision.

| Option | Appropriate use | Cost and prerequisites |
| --- | --- | --- |
| **A. Modular monolith with trusted extensions in the release pipeline** | First commercial release, first-party modules, or a limited partner set. | Retain Framework, Razor, Vue, and the existing build model. Review and build PHP/JS with the product. Activate only admitted artifacts. Version the interfaces and verify the migration lifecycle and reproducible release. The audit recommended this first. |
| **B. Declarative theme and block catalog** | Broader author base whose themes and blocks can be expressed as data. | Known capabilities select layouts, renderers, and client behaviors. Cost includes schema, validation, preview, data migrations, and compatibility. The audit recommended considering this after a system theme and reference block. |
| **C. Isolated execution for code from third parties** | A marketplace where publishers need executable functionality with a different trust level. | A constrained server runtime and an isolated browser UI require identities, authorization grants, budgets, observability, update, revocation, and isolation qualification. Requires investigation and owner approval if pursued. |

`ModuleManager` and `adminFeatures.js` support option A. `ComponentRegistry`
and canonical UI contracts give option B a foundation. The documented Razor
and Admin execution boundaries account for option C's cost. [CMS · ModuleManager::bootAll][source-003] · [CMS · adminFeatures.js][source-100] · [Annabel Razor · ComponentRegistry][source-111]

## 18. Architecture Decisions Required

The following decisions were open at the audit date. The baseline records the
subsequent owner direction.

| Decision | Question | Needed before |
| --- | --- | --- |
| CMS release and support | Choose GitHub archives, Composer project publication, or a stable image. Assign ownership and supported PHP/MySQL/Node and upgrade paths. | Commercial artifact. |
| Delegation and installation | Set authority for roles, privileged credentials, last-admin protection, setup and session or Admin revocation. | External users. |
| Extension trust | Decide first-party, curated partner or open authorship, where PHP/JS may run, and who admits each version. | Module and Lifecycle standards. |
| Data and upgrades | Set migration identity, downgrade/restore, schema compatibility and uninstall retention. | First independent module update. |
| Theme and component scope | Define overrides, editor capabilities, stored block format and fallback on removal. | External Theme and Component SDK. |
| UI contract | Coordinate the UI Razor Composer release with npm or use a short list of CMS renderers for UI 2.x. Establish a shared SSR/Vanilla acceptance set. | First interactive public block. |
| Editorial workflow and localization | Decide direct live editing, revision or approval semantics, language catalogs, translated content and URL behavior. | Product commitments for these features. |
| Commercial model | Choose support, hosting, paid extensions, or a catalog, and ownership for entitlement, publisher trust, updates, and support duration. CMS source and Setup text use MIT. | Catalog and licensing design. [CMS · LICENSE][source-192] · [CMS · Setup license text][source-193] |

## 19. Recommended Development Roadmap

This is the historical roadmap proposed by the audit. The
[development roadmap](development-roadmap.md) follows the subsequently approved
direction and stage order.

| Step | Priority and dependencies | Evidence to close |
| --- | --- | --- |
| 0. Fix the supported release baseline | Required. Choose a delivery channel and upgrade tag. Agree authorization and setup authority in parallel. | Candidate SHA, digest, dependency versions, and installation instructions match the delivery channel. |
| 1. Harden core and setup | Required before external use. S1, S2, S5, S6 and, for external code, S3/S4. | Negative authorization, session revocation, origin, and operator bootstrap tests. Fresh MySQL setup and retry after partial failure have defined outcomes. |
| 2. Qualify release and Admin | Required. Can begin alongside hardening. Build both entries cleanly on supported Node. | Production dependency install, `v1.1.0` upgrade, backup restore, Admin/Setup/public browser acceptance, and matching documentation. |
| 3. Qualify a trusted extension | Required for SDK. Depends on trust, registry and schema decisions. | Optional reference module completes admission, install, enable, update, disable and uninstall with data preserved. Registry outage and interrupted/concurrent updates have safe outcomes. |
| 4. Introduce system theme and assets | Required for Theme SDK. Depends on UI Razor and versioned asset decisions. Can overlap module work after deployment boundaries are agreed. | Two trusted themes exercise layout, fallback, preview, asset switching, invalidation, accessibility and rollback while existing URLs and content are preserved. |
| 5. Deliver a reference block and docs | Required before external components, after themes and assets. | Reference block covers schema validation, old data, preview, SSR, Vanilla attach/detach, keyboard, and missing-type behavior. A consumer can follow the docs and contract tests. |
| 6. Add managed distribution | Conditional on a catalog, after module, theme, and block lifecycle work and a commercial decision. | Provenance, compatibility, permissions, update, revocation, support, and recovery tested. Entitlement uses the established lifecycle. |

Optional improvements include converting the remaining wrappers to `ui-layouts`,
granular CSS, reducing repeated manifest reads, improving Razor source mapping,
and consolidating pagination. Public HTTP caching should follow measurement and
the product's site model. In-process multisite operation and arbitrary runtime
PHP/JS have separate acceptance needs.

## 20. Open Questions and Blockers

- **Production requires investigation.** Effective TLS, trusted proxy, session
  encryption, setup visibility, outbound network, and installation-state
  sharing were unavailable. They determine which conditional findings apply.
- **Commercial release.** S1/S2, a reproducible production artifact and a proven
  upgrade from `v1.1.0` remain open. The Packagist CMS endpoint returned 404 at
  the audit date.
- **External PHP/JS and marketplace.** The runtime assumes trusted deployment.
  Choose where trusted or declarative extensions meet product needs and whether
  any lower-trust execution model is required.
- **Existing data requires investigation.** Production schemas, customized
  migrations, themes and existing datasets were unavailable. Supported schema
  snapshots and restore scenarios are prerequisites for compatibility claims.
- **Performance requires investigation.** Source shows repeated asset IO, early
  session startup, and separate publication paths. Public SSR budgets, load
  measurements, and production site counts were unavailable.
- **Audit completion.** All four requested projects were examined. Framework
  and CMS split trees matched the monorepo. VueForge source was read at its
  archived SHA. No source changes, commits or dependency updates were made
  during the audit. The final HEAD, worktrees, and indexes of Annabel and UI
  matched the initial state and were clean.

[source-001]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Bootstrap/Bootstrapper.php#L25
[source-002]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/bootstrap/app.php#L8
[source-003]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/ModuleManager.php#L30
[source-004]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/package.json#L12
[source-005]: https://github.com/codemonster-ru/annabel-cms/blob/08f51b0687cc7dc9f5d943d5cc77380aeb3557c2/package-lock.json
[source-006]: https://github.com/codemonster-ru/annabel-cms/releases/tag/v1.1.0
[source-007]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/views/show.razor.php#L11
[source-008]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/tests/Integration/ApplicationBootTest.php#L127
[source-009]: https://github.com/codemonster-ru/ui-razor/blob/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b/resources/assets/manifest.json#L4-L31
[source-010]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/routes/web.php#L38
[source-011]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/routes/web.php#L7
[source-012]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/ModuleManager.php#L136
[source-013]: https://github.com/codemonster-ru/annabel/tree/41807ad66ceba165290a61b3234dae909f874f9d
[source-014]: https://github.com/codemonster-ru/annabel-framework/tree/51125e1d0d4058b92fe880c847fb356f67871ddc
[source-015]: https://packagist.org/packages/codemonster-ru/annabel
[source-016]: https://packagist.org/packages/codemonster-ru/razor
[source-017]: https://github.com/codemonster-ru/annabel-cms/tree/a739d2309953e85542aca1d216abaae93f7839c8
[source-018]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/README.md#L12
[source-020]: https://github.com/codemonster-ru/ui/tree/28e7f62efaf9b9e95b7b902203e4ce8f1411a283
[source-021]: https://registry.npmjs.org/@codemonster-ru%2fui-vue/2.0.2
[source-022]: https://github.com/codemonster-ru/vueforge/tree/5adf523952078148871d7278fae3f809624e9da1
[source-023]: https://registry.npmjs.org/@codemonster-ru%2fvueforge-core/latest
[source-024]: https://github.com/codemonster-ru/ui-razor/tree/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b
[source-025]: https://packagist.org/packages/codemonster-ru/ui-razor
[source-026]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/.github/workflows/split.yml#L49
[source-027]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/public/index.php#L3
[source-028]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/views/app.php#L20
[source-029]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/resources/js/main.js#L1
[source-030]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/Controllers/PageController.php#L30
[source-031]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Bootstrap/Bootstrapper.php#L78
[source-032]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Bootstrap/PackageManifest.php#L95
[source-033]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L58
[source-034]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/composer.json#L13
[source-035]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/composer.dev.json#L6
[source-036]: https://github.com/codemonster-ru/annabel-framework/blob/51125e1d0d4058b92fe880c847fb356f67871ddc/composer.json#L13-L53
[source-037]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/tools/architecture-check.php#L14
[source-038]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/tests/Integration/ApplicationBootTest.php#L22
[source-039]: https://registry.npmjs.org/@codemonster-ru%2fvue-ssg-core/2.1.0
[source-040]: https://registry.npmjs.org/@codemonster-ru%2fvue-ssg-core/2.2.1
[source-041]: https://github.com/codemonster-ru/docs/blob/0d45c8d7a725f64e411c81010201cf6286be256d/packages.config.json#L12
[source-042]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Application.php#L18
[source-043]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Container.php#L62
[source-044]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/DatabaseServiceProvider.php#L55
[source-045]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Http/Kernel.php#L43
[source-046]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Http/Kernel.php#L620
[source-047]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/router/src/RouteCollection.php#L10
[source-048]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/EventServiceProvider.php#L13
[source-049]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/events/src/EventDispatcher.php#L14
[source-050]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/CoreServiceProvider.php#L28
[source-051]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/CacheServiceProvider.php#L13
[source-052]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/cache/src/CacheManager.php#L68
[source-053]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/database/src/Migrations/Migrator.php#L30
[source-054]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/database/src/Migrations/Migrator.php#L121
[source-055]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/database/src/Connection.php#L244
[source-056]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Bootstrap/PackageManifest.php#L25
[source-057]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Publishing/ResourcePublisher.php#L16
[source-058]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Assets/Vite.php#L17
[source-059]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/ViewServiceProvider.php#L23
[source-060]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/view-ssr/src/SsrEngine.php#L13
[source-061]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Settings/Services/SiteSettings.php#L9
[source-062]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Http/Kernel.php#L116
[source-063]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/CoreServiceProvider.php#L72
[source-064]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/tools/api-support.php#L30
[source-065]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L32
[source-066]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Controllers/SetupController.php#L60
[source-067]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/DatabaseProbe.php#L55
[source-068]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Support/Installation/InstallationState.php#L56
[source-069]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Auth/Services/AuthenticationService.php#L16
[source-070]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Auth/Services/SessionUserService.php#L62
[source-071]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Middleware/RequirePermission.php#L18
[source-072]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminPages/Policies/PagePolicy.php
[source-073]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/routes/web.php#L6
[source-074]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/Services/PageResolver.php#L9
[source-075]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminPages/Controllers/PageManagementController.php#L263
[source-076]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminPages/routes/web.php
[source-077]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/routes/web.php#L25
[source-078]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminModules/routes/web.php
[source-079]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Services/AdminShellRenderer.php#L67
[source-080]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/views/app.php#L10
[source-081]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/Models/Page.php#L9
[source-082]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminPages/database/migrations/2026_08_05_000004_add_page_ownership_audit.php#L7
[source-083]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/Controllers/UserListController.php#L108
[source-084]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/module.php#L11
[source-085]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/module.php#L13
[source-086]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L19
[source-087]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminPages/ModuleServiceProvider.php#L13
[source-088]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminModules/Controllers/SystemUpdateController.php#L18
[source-089]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/package-lock.json
[source-090]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/resources/js/main.js#L1
[source-091]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Services/AdminNavigationRegistry.php#L204
[source-092]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/resources/js/components/AppNavMenuItem.vue#L3
[source-093]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/vue/src/components/icon/VueIconify.vue#L31
[source-094]: https://github.com/codemonster-ru/vueforge/blob/5adf523952078148871d7278fae3f809624e9da1/packages/core/src/plugin.ts#L6-L29
[source-095]: https://github.com/codemonster-ru/vueforge/blob/5adf523952078148871d7278fae3f809624e9da1/packages/theme/src/runtime.ts#L58-L104
[source-096]: https://github.com/codemonster-ru/vueforge/blob/5adf523952078148871d7278fae3f809624e9da1/packages/playground-core/src/runtimes/browserRuntime.ts#L504-L506
[source-097]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/docs/migrate-from-vueforge.md#L9
[source-098]: https://registry.npmjs.org/@codemonster-ru%2fui-icons/2.0.3
[source-099]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Support/Assets/ViteAssetManifest.php#L38
[source-100]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/resources/js/adminFeatures.js#L1
[source-101]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/resources/js/AdminApp.vue#L17
[source-102]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Compiler.php#L118
[source-103]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/RazorEngine.php#L65
[source-104]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Compiler.php#L146
[source-105]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/tests/RazorEngineTest.php#L38
[source-106]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Internal/RenderContext.php#L141
[source-107]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Components/RenderedHtml.php#L21
[source-108]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Internal/RenderContext.php#L40
[source-109]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/view/src/Locator/DefaultLocator.php#L41
[source-110]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/view/src/Locator/DefaultLocator.php#L82
[source-111]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Components/ComponentRegistry.php#L17
[source-112]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/tests/Components/ComponentContractsTest.php#L15
[source-113]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Compiler.php#L233
[source-114]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/tools/api-support.php#L72
[source-115]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Compiler.php#L52
[source-116]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Components/Compilation/ComponentTemplateCompiler.php#L82
[source-117]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Compiler.php#L500
[source-118]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Providers/CodeMonsterUiServiceProvider.php#L9
[source-119]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/runtime/src/runtime.ts#L45
[source-120]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/ViewServiceProvider.php#L46
[source-121]: https://github.com/codemonster-ru/ui-razor/blob/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b/src/UiComponentProvider.php#L49-L59
[source-122]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/contracts/README.md
[source-123]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/vue/src/index.ts#L1
[source-124]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/runtime/src/index.ts#L1
[source-125]: https://registry.npmjs.org/@codemonster-ru%2fui-vue/latest
[source-126]: https://registry.npmjs.org/@codemonster-ru%2fui-layouts/latest
[source-127]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/css/src/styles.css#L1
[source-128]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/tokens/scripts/generate-css.mjs#L20
[source-129]: https://registry.npmjs.org/@codemonster-ru%2fui-utilities/latest
[source-130]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/runtime/src/runtime.ts#L16
[source-131]: https://registry.npmjs.org/@codemonster-ru%2fui-runtime/latest
[source-132]: https://registry.npmjs.org/@codemonster-ru%2fui-icons/latest
[source-133]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Services/AdminAssetManager.php#L20
[source-134]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/SetupAssetManager.php#L21
[source-135]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/bin/publish-code-monster-ui-assets#L6
[source-136]: https://github.com/codemonster-ru/ui-razor/blob/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b/src/Assets/AssetPublisher.php#L16-L50
[source-137]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/examples/vanilla/runtime.mjs#L31
[source-138]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/resources/js/components/AppThemeProvider.vue#L42
[source-139]: https://github.com/codemonster-ru/ui-razor/blob/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b/src/UiComponentProvider.php#L61-L105
[source-140]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/Models/Page.php#L25
[source-141]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/views/show.razor.php#L32
[source-142]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/views/show.razor.php#L31
[source-143]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/ModuleDefinition.php
[source-144]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/ModuleManager.php#L173
[source-145]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/Services/ModuleInstaller.php#L23
[source-146]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/Services/ModuleActivationManager.php#L54
[source-147]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/Services/ModuleUpdater.php#L21
[source-148]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminModules/Controllers/SystemUpdateController.php#L30
[source-149]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/ModuleManager.php#L39
[source-150]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/tests/Unit/Core/ModuleInstallerTest.php
[source-151]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/Controllers/UserListController.php#L189
[source-152]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/Controllers/RoleListController.php#L262
[source-153]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Auth/Services/AuthorizationService.php#L21
[source-154]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Middleware/RedirectIfInstalled.php#L16
[source-155]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/DatabaseProbe.php#L13
[source-156]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/Services/ModuleInstallationRegistry.php#L32
[source-157]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Services/AdminPasswordResetMailer.php#L17
[source-158]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/http/src/Request.php#L741
[source-159]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Controllers/AdminPasswordResetController.php#L100
[source-160]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/config/session.php#L4
[source-161]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/SessionServiceProvider.php#L139
[source-162]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Auth/Services/RememberMeService.php#L14
[source-163]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/SecurityServiceProvider.php#L42
[source-164]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Admin/Controllers/AdminAuthController.php#L41
[source-165]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/packages/vue/src/components/icon/CmIcon.vue#L59
[source-166]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/composer.json#L21
[source-167]: https://github.com/codemonster-ru/annabel/actions/runs/46033583726
[source-168]: https://github.com/codemonster-ru/annabel/actions/runs/46033583813
[source-169]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/.github/workflows/tests.yml#L152
[source-170]: https://github.com/codemonster-ru/ui/actions/runs/46005901827
[source-171]: https://github.com/codemonster-ru/ui/blob/28e7f62efaf9b9e95b7b902203e4ce8f1411a283/.github/workflows/ci.yml#L70
[source-172]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/tests/Integration/AdminHttpTest.php#L143
[source-173]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/tests/Integration/AdminHttpTest.php#L506
[source-174]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/composer.dev.json#L43
[source-175]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/docs/cms-architecture.md#L5
[source-176]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/docs/razor/components.md#L18
[source-177]: https://github.com/codemonster-ru/annabel-cms/blob/08f51b0687cc7dc9f5d943d5cc77380aeb3557c2/README.md#L15-L22
[source-178]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/Dockerfile#L37
[source-179]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/compose.yaml#L102
[source-180]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/ModuleServiceProvider.php#L16
[source-181]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L83
[source-182]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/Services/ModuleUpdater.php#L49
[source-183]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminPages/Controllers/PageManagementController.php#L96
[source-184]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/AdminUsers/Controllers/RoleListController.php#L87
[source-185]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Pages/Models/Page.php#L61
[source-186]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Core/Services/ModuleInstallationRegistry.php#L100
[source-187]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Support/Assets/ViteAssetManifest.php#L156
[source-188]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/vite.shared.js#L17
[source-189]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/framework/src/Providers/SessionServiceProvider.php#L13
[source-190]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/packages/razor/src/Internal/RenderContext.php#L193
[source-191]: https://github.com/codemonster-ru/annabel/tree/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/packages/codemonster-ui
[source-192]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/LICENSE
[source-193]: https://github.com/codemonster-ru/annabel/blob/41807ad66ceba165290a61b3234dae909f874f9d/applications/annabel-cms/app/Modules/Setup/resources/content/license-agreement.txt
