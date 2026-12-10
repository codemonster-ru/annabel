# Annabel CMS Architecture Baseline

The project owner approved the direction recorded below on 29 November 2026.
The [architecture audit](architecture-audit-2026-11-28.md) preserves the source
and release evidence from 28 November 2026. The approved direction and open
decisions record the intentions and dispositions at the time. See the
[standards registry](standards-registry.md) and
[development roadmap](development-roadmap.md) for current acceptance, stage
scope, and outstanding external and commercial qualifications.

## Current architecture

- Annabel CMS is a modular monolith in `applications/annabel-cms`. Its HTTP
  entry loads the Framework and then boots the CMS module layer. CMS modules
  contribute routes, views, providers, permissions, and database paths.
  [CMS entry](../../applications/annabel-cms/public/index.php) ·
  [CMS bootstrap](../../applications/annabel-cms/bootstrap/app.php) ·
  [Module manager](../../applications/annabel-cms/app/Modules/Core/ModuleManager.php)
- Admin and Setup are separate Vite builds. PHP renders their shells and Vue
  mounts in the browser. Admin screen descriptors are discovered at build time.
  The audited `main` used CodeMonster UI 2.0.0. The audited public CMS release,
  `v1.1.0`, shipped VueForge. [CMS npm manifest](../../applications/annabel-cms/package.json) ·
  [Admin screen registry](../../applications/annabel-cms/app/Modules/Admin/resources/js/adminFeatures.js) ·
  [CMS v1.1.0 lockfile](https://github.com/codemonster-ru/annabel-cms/blob/08f51b0687cc7dc9f5d943d5cc77380aeb3557c2/package-lock.json)
- Pages uses Razor for public HTML and a PHP view for 404. CMS registers UI
  Razor components and publishes packaged CSS through Composer. UI Razor
  `v1.1.0` carried CSS and tokens from UI 1.x. The audited public page linked
  those styles and rendered without a client runtime. [Pages controller](../../applications/annabel-cms/app/Modules/Pages/Controllers/PageController.php) ·
  [Razor view](../../applications/annabel-cms/app/Modules/Pages/views/show.razor.php) ·
  [Published UI Razor asset manifest](https://github.com/codemonster-ru/ui-razor/blob/cc5cecd0c12bc1278deea477a5b3f1ec050ceb2b/resources/assets/manifest.json)
- The stage 4 CMS candidate locked published UI Razor `v2.0.0`. Pages used
  server-rendered components with system theme selection and external styles.
  The Composer package supplied a single versioned CSS, tokens, icons, fonts
  and ESM asset set. Admin and Setup retained their separate Vite bundles.
  [Stage 4 evidence](ui-razor-2-acceptance.md)
- Local module installation and updates operate on code already delivered to
  the deployment. The module registry tracks enablement and installed version.
  At the baseline, themes, CMS block schemas, a generalized asset registry,
  remote package distribution, and extension licensing were future work.
  [Module installer](../../applications/annabel-cms/app/Modules/Core/Services/ModuleInstaller.php) ·
  [Module updater](../../applications/annabel-cms/app/Modules/Core/Services/ModuleUpdater.php) ·
  [System update inventory](../../applications/annabel-cms/app/Modules/AdminModules/Controllers/SystemUpdateController.php)

See the [implementation guide](../cms-architecture.md) for the current
module, authorization, asset, and deployment conventions.

## Approved direction

1. Keep Annabel Framework and the modular monolith. Formalize CMS modules
   around explicit dependencies, ownership, and supported extension contracts.
2. Keep Razor as the server template engine for the public site. Develop the
   site server-first, with JavaScript enhancing the server-rendered result.
3. Use the current CodeMonster UI Vue packages for Admin and Setup. Keep
   VueForge out of CMS dependencies. Existing UI compatibility exports may be
   assessed separately from the VueForge package dependency.
4. Develop `codemonster-ru/ui-razor` as an independent CodeMonster UI platform
   implementation. Align it with the current canonical component contracts,
   CSS, tokens, icons, and Vanilla Runtime. Implement shared UI components in
   UI Razor rather than duplicating them in CMS templates or services.
5. Build a complete theme system and server and client CMS components on the
   existing Razor mechanisms. CMS owns the product contracts for themes,
   content data, and client initialization.
6. Develop extension installation, updates, distribution, and licensing in
   later stages. Start with trusted PHP and JavaScript extensions. Any sandbox
   or separate execution environment for untrusted code requires separate
   owner approval.

## Ownership boundaries

| Owner | Responsibilities |
| --- | --- |
| Annabel Framework and supporting packages | Application lifecycle, DI, HTTP, routing, middleware, events, persistence, migrations, configuration, sessions, security primitives, and reusable infrastructure. Keep the package dependency direction and public API rules in the [monorepo architecture guide](../../maintenance/ARCHITECTURE.md). |
| Annabel Razor | Template compilation and evaluation, escaping primitives, layouts, includes, the component registry, props, slots, and compiler diagnostics. The engine is reusable outside CMS and UI Razor. |
| Annabel CMS | Installation, accounts, permissions, content, site settings, Admin and Setup, module lifecycle, theme selection, CMS block data, product assets, and extension distribution and licensing as planned at the baseline. CMS assembles UI components and owns product-specific workflows. |
| CodeMonster UI | Canonical markup and behavior contracts, CSS and tokens, icon geometry, Vue adapter and layouts, and optional Vanilla controllers. |
| UI Razor | PHP implementation of the canonical UI components, prop and slot mapping, safe HTML, UI asset compatibility, and parity tests with the upstream contracts. The package owns its Composer release and compatibility declaration. |

## Extension trust and development constraints

- A trusted PHP extension and trusted JavaScript running in the CMS origin
  execute with the corresponding host privileges. Deployment review and
  admission are part of the trust decision, and the runtime must respect the
  admitted version and state. Signature verification concerns package identity
  and integrity. Isolation is a separate question.
- Executable Razor and `module.php` belong to the trusted deployment. Editor
  content remains data. The baseline left the delivery channel for installing
  extensions after deployment open.
- Preserve existing public APIs and stored data under the
  [release policy](../../maintenance/RELEASE.md). Review changes to extension
  contracts, data migration, and asset ownership with their consumers before
  treating them as supported interfaces.
- Apply the approved boundaries to the scope being changed. The [security
  register](security-register.md) and [technical debt register](technical-debt-register.md)
  record existing gaps. The [standards registry](standards-registry.md)
  tracks standards, their acceptance scope, and their prerequisites.

## Open decisions

The table preserves the open questions and decision gates recorded at the
baseline. Consult the current registry and roadmap before carrying them forward.

| Decision | Question to resolve | Needed before |
| --- | --- | --- |
| Authorization and bootstrap | [S1 passed local acceptance](authorization.md#s1-acceptance-record). Decide first-install authority under S2 and qualify authorization and recovery in the production deployment profile. | External access and the security acceptance gate. |
| Release and deployment | Choose supported distribution, PHP/MySQL/Node versions, production topology, recovery objectives, and supported upgrade sources. Qualify shared state separately if multi-node operation is offered. | A supported production release. |
| UI Razor compatibility | Choose the version/cohort declaration, parity scope, and release sequencing between npm packages and the Composer adapter. The independent adapter itself is approved. | UI Razor 2.0 and general public interactivity. |
| Assets and themes | Agree asset ownership and delivery, manifest consumers, approved override points, theme hierarchy, preview, fallback, and removal semantics. | Stable Asset Management and Theme standards. |
| Content and localization | Agree versioned block data, revision and publish policies, language selection, UI translations, localized content and URLs. | Publishing the relevant Component or Localization contracts. |
| Module and extension admission | Define IDs, namespaces, allowed CMS capabilities, package admission, dependency versioning, and which builds can be activated. Choose migration identity, upgrade/recovery, and data retention on uninstall. | An independent module release and Extension Lifecycle Standard. |
| Distribution and licensing | Define trusted publishers, channels, verification and revocation, licensing/entitlement and the commercial support model. | A public extension catalog or paid extension offering. |

## Guidance for contributors and agents

Use the [contribution guide](../../CONTRIBUTING.md) for change and verification
rules. Start CMS work here, then follow the relevant register, roadmap stage,
and standard once accepted. Treat an open decision as an owner decision and
keep scope within the request. Refer security reports to the existing
[security policy](../../SECURITY.md). This targeted guidance belongs with the
baseline. For repository-wide engineering instructions, follow the generated
[root AGENTS.md](../../AGENTS.md).
