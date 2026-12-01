# ANN-001 CMS Architecture Standard

Status **Accepted** for the qualified Stage 8 local profile.
This document formalizes the approved
[Architecture Baseline](architecture-baseline.md) and its existing CMS
profile. The [historical audit](architecture-audit-2026-11-28.md) retains
its original evidence.

## Composition and ownership

- Annabel CMS is a modular monolith. Annabel Framework and its packages own
  application lifecycle, routing, middleware, DI and reusable infrastructure.
  CMS owns installation, accounts, authorization, content, settings, module
  admission and release composition.
- Razor owns template evaluation, layouts, escaping, bounded rendering and
  diagnostics. CMS owns the approved input and template resolution policies.
  CodeMonster UI owns the component semantics and tokens. UI Razor maps them
  into PHP/Razor. Admin and Setup use the published Vue adapter in separate
  builds.
- Public content is server-rendered. JavaScript enhances explicitly selected
  surfaces through ANN-003. Authored data and executable template roots
  have separate trust requirements.

| CMS owner | Responsibility |
| --- | --- |
| Pages | Content storage, Page routing, publication, access control and revisions. |
| Themes | Site-wide presentation and layouts for standard Pages under ANN-004. |
| Components | Typed content schemas and rendering under ANN-005. |
| Modules | Application services, functional contributions and their owned data under ANN-006. |
| Asset Management | Resource graph, generation selection and publication under ANN-003. |
| Administration | The consistent, release-controlled Admin experience under ANN-002. |

- Module Author API 1 renders owned Public route fragments inside the
  CMS module shell. The module supplies content and its asset requirements
  through ANN-006.
- A bundled module belongs to the release. A trusted independent module can
  contribute after operator admission. Request eligibility derives from its
  installed state and the module plan. Independent extensions MUST depend on
  published author contracts. CMS implementation details are outside those
  contracts.

## Boot and authority

- Setup and recovery have explicit bundled plans. The pre-authority Setup
  path MUST avoid database and optional module lookup. Management can inspect
  pending optional operations with a bundled execution plan.
- Runtime MUST select the exact installed and enabled version/digest and
  satisfy its declared dependencies and schema. An unavailable required
  component MUST fail closed under its owning standard. A bootstrap failure
  MUST preserve the installed Setup state and omit private HTTP details.
- Retain the single-host operator/PHP-FPM split from S2–S6. The operator owns
  release, artifact and asset roots and their parents. FPM can write the
  designated private runtime directories. Trusted PHP executes with FPM
  authority. Package identity and runtime isolation are separate properties.
- Auth owns permission, session authority and the protected role lifecycle.
  CMS features consume its interfaces. Retain delegated and object-specific
  authorization.

## Compatibility

- Qualify exact published packages and matching built frontend assets.
  Changes to public contracts follow the compatibility and versioning rules
  in the [release policy](../../maintenance/RELEASE.md).
  The source policy is PHP ≥8.2; a distribution's effective floor comes from
  its production lock.
- Preserve existing data, supported upgrade paths and published contracts.
  The [debt register](technical-debt-register.md) records existing
  cross-module schema relationships.
- Follow [ANN-002](administration-standard.md), [ANN-003](asset-management-standard.md),
  [ANN-004](theme-standard.md), [ANN-005](component-standard.md) and
  [ANN-006](module-standard.md) as applicable. The [roadmap](development-roadmap.md)
  defines lifecycle, distribution and commercial qualification gates.
