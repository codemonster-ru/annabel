# Annabel CMS Standards Registry

The [architecture baseline](architecture-baseline.md) is the current statement
of approved direction. This registry defines the scope of future standards.
**Planned** means the standard needs a draft and review. **Deferred** means
drafting depends on a product or commercial decision. Evidence from an existing
implementation is an input to the standard. Acceptance requires an explicit
review and a working reference implementation or other stated conformance
evidence. Dependencies identify inputs and applicable contracts. Drafts can
proceed in parallel while those contracts are being agreed. Stage numbers refer
to the [development roadmap](development-roadmap.md).

| Standard | Purpose and ownership | Dependencies | Status and drafting stage |
| --- | --- | --- | --- |
| **CMS Architecture Standard** | CMS ownership boundaries, supported composition/boot, module dependency rules, and compatibility between CMS and Framework extensions. | Approved architecture baseline and [monorepo architecture guide](../../maintenance/ARCHITECTURE.md). | Planned. Stage 1 baseline, reconcile during stages 2 and 8. |
| [**ANN-002 Administration Standard**](administration-standard.md) | CMS Admin and Setup build entries, Vue integration, screen IDs, navigation, error handling, and permission-aware server contracts. | CMS Architecture, Security, CodeMonster UI Vue, Release and Compatibility. | Accepted for the built-in reference implementation. [Local conformance record](administration-standard.md#local-conformance-record). |
| [**ANN-003 Asset Management Standard**](asset-management-standard.md) | CMS ownership of bundle manifests, dependencies, versioning, paths, content integrity, CSP, cache invalidation, and release switching. | CMS Architecture, Security, Release and Compatibility, [UI Razor 2.0 integration](ui-razor-2-acceptance.md), and the Admin and Setup Vite use cases. | **Accepted** for the qualified local profile on 2026-11-30. [Stage 5 and D4 closure](asset-management-acceptance.md). |
| **Theme Standard** | CMS theme registration, selection, layouts, override resolution, tokens, preview, fallback, and removal. Razor owns rendering semantics. | Asset Management, Security, UI Razor, Razor view resolution. Localization applies where supported. | Planned. Stage 6 with two reference themes. |
| **Component Standard** | CMS block IDs and versioned data, server renderers, slots, editor preview, client initialization, and unknown-block recovery. UI Razor owns shared primitives. | Razor component contracts, UI Razor parity, Asset Management, Theme, Security. | Planned. Stage 7 with one reference block. |
| **Module Standard** | CMS module metadata, dependency declaration, capabilities, namespaces, ownership of routes and schema, and supported extension points. | CMS Architecture, Security, Administration, Asset Management, Component registration where applicable. | Planned. Stage 8 with an optional reference module. |
| **Extension Lifecycle Standard** | CMS state transitions, version admission, activation, migrations, concurrency, recovery, disable/uninstall and data retention. | Module, Security, Release and Compatibility, D1/D2 migration and ownership decisions. | Planned. Stage 9 before distribution. |
| **Extension Distribution Standard** | Publisher and package identity, provenance, version compatibility, channels, verification, revocation, and installation handoff. | Extension Lifecycle, Security, Release and Compatibility, approved distribution model. | Deferred. Stage 10. |
| **Licensing Standard** | Product and extension license metadata, entitlement, support and renewal boundaries, and behavior when entitlement changes. | Commercial model decision, Extension Distribution, Release and Compatibility. | Deferred. Stage 10 if paid distribution is in scope. |
| **Security Standard** | CMS authorization, installation authority, execution trust, secrets, sessions, recovery, transport, and private reporting. | [Security register](security-register.md), [local acceptance record](security-hardening.md#local-acceptance-record), [security policy](../../SECURITY.md), deployment and trust decisions. | Stage 2 accepted for the local profile. Qualify each production host and extend the standard with asset and external lifecycle evidence in stages 5 and 9. |
| **Localization Standard** | CMS locale selection, catalogs and fallback, UI formatting, translated content, URL behavior, and extension-provided messages. | Content and localization decisions, Administration, Theme, Component, Release and Compatibility. | Planned. Start scope in stage 3 and validate public behavior during stages 6, 7, and 11 as needed. |
| **Release and Compatibility Standard** | CMS and UI Razor supported versions, public API/data compatibility, build provenance, release channels, upgrade/restore, and evidence for the artifact shipped. | [Annabel release policy](../../maintenance/RELEASE.md), Security, selected deployment model, and PHP/npm compatibility evidence. | Planned. Stage 1 records the release questions. Stages 3–4 validate artifacts and stage 11 validates deployment. |
