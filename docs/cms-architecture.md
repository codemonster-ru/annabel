# Annabel CMS Architecture

This page describes the current implementation. The
[architecture baseline](cms/architecture-baseline.md) records the approved
direction for future work.

- [Architecture audit, 28 November 2026](cms/architecture-audit-2026-11-28.md)
- [Security register](cms/security-register.md)
- [Security and core hardening](cms/security-hardening.md)
- [Technical debt register](cms/technical-debt-register.md)
- [Standards registry](cms/standards-registry.md)
- [Development roadmap](cms/development-roadmap.md)
- [ANN-002 Administration Standard](cms/administration-standard.md)

## Module Lifecycle

The CMS reads internal module.json declarations as data. The release catalog
defines the system inventory. Optional artifacts require local operator
admission and an enabled installation record matching the approved version
and digest. The CMS resolves the verified dependency graph before registering
the resulting request-local plan.

The [module admission and boot contract](cms/module-admission.md) describes
profiles, lifecycle operations, diagnostics, and migration. See
[S3 in the security register](cms/security-register.md#s3-module-discovery-and-registry-failure)
for the current acceptance status.

Modules may depend on another module's public contracts. They should not depend
on its controllers, persistence models, or concrete services.

## Authentication and Authorization Boundary

The Auth module publishes `AuthenticatorInterface`, `UserSessionInterface`,
`AuthorizationInterface`, and the immutable `AuthenticatedUser` identity
object. Admin depends on those contracts. The Auth module remains responsible
for users, roles, permission assignments, password verification, and session
persistence.

Permission definitions belong to the module that owns the protected operation
and are declared in its manifest. Role assignments store the stable permission
code, so installing a module does not require editing or synchronizing a
central Auth catalog.

Use `AuthorizationInterface::allows($user, $ability, $subject)` for global and
object-level checks. A module that owns an object policy registers it through
`PolicyRegistrarInterface`. CMS Auth resolves the reserved system role and
applies target and grant rules inside transactions. Admin routes require
`admin.access` along with their operation permission.

See [CMS authorization and privilege delegation](cms/authorization.md) for the
approved S1 model, module permission declarations, recovery, and the upgrade path.

## Frontend Assets

Vite compiles Admin and Setup at build time. The production publisher reads
both verified output graphs and uses the UI Razor publisher for the Composer
cohort. It writes protected immutable generations outside the web root.
The web server maps the approved public files to `/_assets/<generation>/`.
FPM reads one protected scope slice and resolves a request-local plan. Setup
reads only its release-controlled slice before optional module discovery.
Public resources from optional owners require an exact active admission.

See [ANN-003](cms/asset-management-standard.md) and
[operator instructions](cms/installation.md#publish-activate-and-retain-asset-generations).

## Public theme rendering

Pages supplies a public view model after route and publication checks.
[ANN-004](cms/theme-standard.md) defines the strict Razor lookup and
activation of exact themes over a prepared ANN-003 generation.

## Structured Page content

Pages stores ordered typed components and their plain-text projection in
one revision. The [ANN-005 candidate](cms/component-standard.md) defines
the data-only registry and strict Razor author contract. CMS gathers ANN-003
requirements before layout freeze and supplies the final fragment to a
capability-aware theme.

## Horizontal Scaling

The supported CMS web profile uses private file sessions on one node.
Framework provides Redis session storage for applications that qualify
shared state. CMS Setup also uses a local installation marker. See the
[deployment decision](cms/architecture-baseline.md#open-decisions).

The default file driver stores data in `storage/sessions`. The container
entrypoint creates this directory for the PHP-FPM user. Do not share a global
`/tmp` session directory between root CLI processes and PHP-FPM workers.

Moving a module to an independent service additionally requires a versioned
network API and service discovery. Filesystem modularity alone does not create a
distributed system.
