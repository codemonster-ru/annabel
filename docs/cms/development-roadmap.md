# Annabel CMS Development Roadmap

The [architecture baseline](architecture-baseline.md) fixes the direction.
This roadmap sequences implementation and records evidence required to close
each stage. Its proposed gates and open choices are for owner review. A stage
closes when its applicable decisions are recorded and its criteria are met.
The complete list of future standards is in the [standards registry](standards-registry.md).

## Engineering Compliance Remediation

**CLOSED in the qualified scope.** On 2026-12-12 the owner accepted ten
official package releases, including Annabel CMS 2.0.0. The accepted CMS
scope covers clean installation and upgrade from 1.1.0 on isolated MySQL
8.4.13. SEC-04 and SEC-06 remain **PARTIAL**. Feature Freeze and the Stage 10
and Stage 11 decisions remain in force.
[Release record and remaining limits](../../maintenance/RELEASE.md#engineering-compliance-remediation-release-record)

## 1. Architecture Baseline

**CLOSED.** The owner approved the [architecture baseline](architecture-baseline.md)
on 2026-11-29. The [historical architecture audit](architecture-audit-2026-11-28.md)
retains the evidence for that decision.

- **Dependencies.** The ecosystem audit and the owner-approved direction.
- **Decisions.** Record approved boundaries and extension trust. Leave the
  product, operational, and commercial questions open in the baseline.
- **Done when.** The audit, baseline, security and debt registers, standards
  registry, and roadmap are linked from the canonical repository. Their
  evidence has a dated revision, and approved decisions are identifiable.

## 2. Security & Core Hardening

**CLOSED for the locally accepted profile.**

- **Dependencies.** Stage 1, the [security register](security-register.md), and
  current CMS install and authorization behavior.
- **S1. CLOSED.** The [authorization model](authorization.md) passed
  [local acceptance](authorization.md#s1-acceptance-record) on a single CMS
  server with MySQL/InnoDB, including a clean install and upgrade from v1.1.0.
- **S2. CLOSED for the locally accepted profile.** The [secure installation
  contract](installation.md) covers first-install authority, the shared Web
  and CLI installer, and restart recovery. The [acceptance
  record](security-register.md#s2-authority-and-recovery-during-initial-setup)
  records the qualified topology. Production deployment evidence remains part
  of the release gate.
- **S3. CLOSED for the locally accepted profile.** The single-host
  PHP-FPM/MySQL profile passed the filesystem trust boundary, digest switching
  with OPcache, and recovery gates. The [security register](security-register.md#s3-module-discovery-and-registry-failure)
  records the evidence and the remaining production deployment gate.
- **S4–S6. CLOSED for the locally accepted profile.** The reproducible
  candidate with published Session `v2.2.0` passed S1–S6, including clean Web
  and CLI installation, Setup recovery, upgrades from S3 and v1.1.0, and backup
  restore. [Local acceptance record](security-hardening.md#local-acceptance-record)
- **Production qualification remains open.** Apply the S2–S6 gates to the
  actual deployment environment. Stages 8 and 9 record local acceptance
  for the applicable external module lifecycle and migration coordination. [Security register](security-register.md)

## 3. Administration Modernization

**Closed for local acceptance.** The [ANN-002 conformance record](administration-standard.md#local-conformance-record)
records the frontend, browser, Linux lifecycle, upgrade, and restore evidence.
Production qualification remains specific to the deployment host.

- **Dependencies.** Stage 1. Build and UI verification can proceed alongside
  stage 2. Production acceptance depends on the applicable stage 2 controls.
- **Implementation.** Admin and Setup use the fixed Node/npm toolchain.
  Admin supports revision-checked Pages and Settings, optional account mail,
  and English and Russian interfaces. Temporary-password provisioning remains
  available without SMTP. See [account provisioning](authorization.md#provisioning-and-recovery).
- **Decisions.** Select the npm and Node versions for both Vite builds, the
  supported upgrade source, and the Admin screen and icon compatibility scope.
- **Done when.** Admin and Setup build from a clean checkout with the approved
  CodeMonster UI Vue versions. The manifests and bundles agree, VueForge is
  absent from the new dependency graph, and browser acceptance covers Setup,
  authentication, password reset, CRUD, navigation, and keyboard interactions.
  The release upgrade test starts with the supported legacy CMS release and
  preserves data. D6 cleanup passed alongside the supported upgrade path.

## 4. CodeMonster UI Razor 2.0

**CLOSED for the locally qualified profile.** Published UI Razor `v2.0.0`
passed clean Composer consumption and CMS deployment and rollback acceptance.
The [acceptance record](ui-razor-2-acceptance.md) records both distribution
digests, regression evidence, and the remaining commercial hosting gates.

- **Dependencies.** Stage 1, CodeMonster UI canonical contracts and published
  npm outputs, and the standalone `codemonster-ru/ui-razor` source/release path.
  Adapter work can proceed independently of Admin behavior in stage 3.
- **Decisions.** Agree the initial coverage matrix, compatibility policy for
  existing Razor props/slots and generated markup, aligned CSS/tokens/icons/
  Runtime versions, and which repository owns each change and release gate.
- **Done when.** The standalone package implements the agreed contracts with
  parity evidence for markup, forms, ARIA, assets, and selected behaviors.
  Published Composer assets and metadata match the declared UI versions.
  A clean CMS consumption test verifies server output and selected Vanilla
  controllers without introducing duplicate CMS-owned UI implementations.

## 5. Asset Management

**CLOSED for the qualified local profile on 2026-11-30.**
[ANN-003](asset-management-standard.md) is Accepted. The accepted
candidate met the functional, security and owner-approved phase-specific
D4 performance criteria. The [qualification record](asset-management-acceptance.md)
preserves the original cold results and the approved decision.
Commercial conformance remains separate.

- **Dependencies.** Stages 3 and 4 provide concrete Vite, Composer, and Vanilla
  consumers. Stage 2 supplies the deployment trust requirements.
- **Decisions.** Agree manifest ownership, namespace and version rules,
  integrity policy, CSP, asset groups, deployment switching, and invalidation.
- **Done when.** Admin, Setup, and public consumers resolve the assets owned by
  their release. Tests cover missing/corrupt resources, consistent switching,
  dependency deduplication, and rollback. The selected public Runtime is loaded
  only where needed. D4 meets the approved performance budgets for each
  applicable phase.

## 6. Theme System

**CLOSED for the qualified local profile on 2026-11-30.**
[ANN-004](theme-standard.md) is Accepted. D4 and D5 are closed. The accepted
production payload meets the final owner-approved performance budgets and
passed the functional, operational and rollback checks. Commercial host
qualification remains separate. See the [Stage 6 evidence record](theme-acceptance.md).

- **Dependencies.** Stages 4 and 5, Razor view resolution, the existing public
  routes and templates, and the S4 trusted template boundary.
- **Decisions.** Choose supported layout and override points, lookup and
  fallback order, preview and activation semantics, and behavior after removal.
- **Done when.** A system theme and a second trusted theme demonstrate shared
  layouts, overrides, resource selection, preview and rollback. `/`, existing
  page URLs, 404, and existing content survive activation or missing theme
  assets. Theme changes use the agreed cache and locale behavior. D5 policy
  and any changed resolver behavior have regression coverage.

## 7. Component System

[ANN-005](component-standard.md) is Accepted. Stage 7, D4 and D5 are CLOSED
for the qualified local profile with published Razor 2.3.0 in the production
lock. The [acceptance record](component-acceptance.md) retains the original
performance failures and the owner exception for the accepted runtime.
Commercial deployment and the expanded manual accessibility profile
remain open.

- **Dependencies.** Stages 4–6 and the published Razor and CodeMonster UI
  Razor contracts.
- **Scope.** Structured Pages, eight built-in types, the independent S3 FAQ,
  Admin editing, static preview, and reversible schema migration.
- **Done when.** Published packages and the exact production archive pass
  the reference scenarios, native/Vanilla interaction, qualified preview,
  rollback after live writes, and the approved performance budgets.

## 8. Module System

**CLOSED for the qualified local profile.** ANN-001 and ANN-006 are
Accepted. The [acceptance record](module-acceptance.md) retains the scoped
one-time A16 owner exception for the exact candidate and the measured failures.
Expanded manual accessibility and commercial qualification remain open.

- **Dependencies.** Stage 2 and the asset and Admin boundaries from stages 3
  and 5. A module that contributes content uses stages 6–7 as applicable.
- **Decisions.** Agree module ID, manifest format, version constraints, route
  and table ownership, permissions, dependencies, and public contracts.
  Resolve D2 ownership and coordinate changes to installed schemas with D1.
- **Done when.** One trusted optional module exercises declared routes,
  permissions, services, schema, assets and an Admin entry. Static and runtime
  checks cover conflicting names, missing dependencies, and impermissible
  cross-module access. Core and the documented supported module combinations
  boot after upgrade with existing data.

## 9. Extension Lifecycle

**CLOSED for the qualified local profile on 2026-12-03.**
[ANN-007](extension-lifecycle-standard.md) is Accepted. The
[acceptance record](extension-lifecycle-acceptance.md) records local
L01–L26 results and the [exact scope of the L23 owner exception](extension-lifecycle-performance-decision.md).
D1/D2 remain open. D4/D5 remain closed in the accepted profile. Separate
manual accessibility, commercial deployment, calendar retention, and
additional recovery qualification remain open.

- **Dependencies.** Stage 8, the S3 admission policy, and D1/D2 decisions on
  recovery, schema ownership, and migration identity.
- **Decisions.** Agree which artifact version may execute, which transitions
  are permitted, the recovery and rollback model, and which data survives
  disable or uninstall.
- **Done when.** The trusted reference extension can move through install,
  enable, update, disable, and uninstall. An incompatible version, unavailable
  registry, parallel operation, or interrupted update results in a documented
  safe state. Runtime activation and registry state agree with the admitted
  version and applied schema.

## 10. Extension Distribution & Licensing

**CLOSED.** On 2026-12-08 the owner accepted distribution, installation,
updates, licensing and recovery on exact CMS and Distribution Server
artifacts in the qualified isolated engineering profile. Feature Freeze
applies. ANN-008 and ANN-009 revision 0.2 are **Accepted** in this scope.
W10 passed the approved sequential budget. W9 absolute timing failures
retain **FAIL** and their disposition is **ACCEPTED WITH OWNER EXCEPTION**
for the [exact ANN-003 rows and pins](asset-management-standard.md#stage-10-w9-timing-exception).
R06 Revision 2 retains zero credited observations. C10.01–C10.05 remain
**NOT TESTED · DEFERRED** for commercial qualification.
[Stage 10 checkpoint](stage-10-checkpoint.ru.md) · [Engineering matrix](stage-10-engineering-acceptance.ru.md) · [Owner decisions](stage-10-completion.ru.md#решения-владельца)

- **Dependencies.** Stage 9, Release and Compatibility and Security evidence,
  and the approved first-party publisher and channel model.
- **Decisions.** Choose source and package format, provenance and admission,
  update channels, revocation, and supported license or entitlement states.
  Commercial terms and production support procedures belong to commercial launch.
- **Done when.** A published test extension can be verified, admitted,
  updated, recovered, and revoked in the trusted model. The accepted licensing
  rules and supported entitlement transitions have documented tests, and
  applicable security, data integrity, and resource controls are verified.

## 11. Production Website

**CLOSED.** On 2026-12-07 the owner accepted the preparation of Annabel CMS
and Company for initial deployment within the verified isolated profile. The
reproducible delivery kit, Company deployment guide and existing evidence are
retained.

**External deployment is DEFERRED.** The owner will deploy codemonster.net as a
separate operations task. Checks on the real production environment remain
**NOT TESTED**. The Company deployment guide and Stage 11 record retain the
checks required before opening public traffic.

- **Functional dependencies.** Use the accepted CMS capabilities from stages
  2–9 that the site needs. Pages, the Admin and the first-party theme can run
  independently of Distribution Server.
- **Architecture.** Keep the Company site separate from CMS, render with
  Razor and use trusted release artifacts and the existing operator workflow
  for independent extensions.
- **Security.** Keep S1–S6, protected deployment paths, admission and the
  applicable writer fence, backup and recovery controls in force. Verify them
  on the target environment before opening public traffic.
- **Commercial dependencies.** Commercial extension delivery and licensing
  require the applicable Stage 10 qualification and an owner decision.
- **Roadmap sequence.** Company used the accepted CMS capabilities while
  Stage 10 was paused. Any further stage requires a separate owner decision.
- **Verified preparation.** The retained evidence covers reproducible delivery,
  fresh installation, supported upgrade and restore on isolated copies, and
  Public and Admin checks within the tested profiles.

### Editorial backlog

This is the priority record used during Stage 11.

- **P0.** Reproducible CMS distribution, supported core upgrade with recovery on
  an isolated copy of the site, the CMS media library, image and file uploads,
  and image selection from the block editor.
- **P1.** Automatic feed of published articles and news, categories, dynamic
  `sitemap.xml`, footer navigation, and a published-page picker for menu items.
- **P2.** Revision history, drafts for published pages, and extended SEO settings.

## Commercial release conditions

- [ ] Qualify a traceable production artifact and its published dependency
  versions. Align installation documentation with the supported channel.
- [ ] Close the applicable security findings with evidence on the selected
  production topology. Enforce the trusted execution boundary.
- [ ] Demonstrate a fresh install, supported upgrades, data preservation,
  backup/restore, and operations ownership. Run acceptance on the artifact
  that will ship, including both frontend builds when in scope.
- [ ] Qualify the standards required by the features offered. Independent
  module updates require the lifecycle gate. Distribution or paid entitlements
  also require Stage 10 and the deferred commercial qualification C10.01–C10.05.
  A commercial website deployment requires Stage 11.

## Local public-site review

The Company repository documents its existing editing installation. The local
CMS checkout can demonstrate routes, server-rendered pages, the system theme,
and reference components. Use the existing
Razor server path and packaged assets within their audited compatibility scope.
Experiments against future UI contracts need pinned artifacts and conformance
checks. Marketplace, licensing, public release publication, multi-node
operation, and external module distribution are independent of this local work.
The stage gates still apply before offering the corresponding features.
