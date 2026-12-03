# ANN-006 Module Standard

Status **Accepted** for the qualified Stage 8 local profile.
Module Author API 1 uses manifest schema 2.
MUST is required, SHOULD permits a documented deviation,
and MAY is optional. This profile covers trusted operator-admitted modules.

## Identity and manifest

An independent module MUST supply a UTF-8 `module.json` object of at most
128 KiB and depth 19. Unknown, duplicate decoded, null, and type-invalid
fields are rejected. The artifact has at most 512 nodes, 12 levels from its
root and 16 MiB of regular file bodies. Relative paths have slash-separated
segments. Each segment matches `[A-Za-z0-9][A-Za-z0-9_.-]*` or is exactly
`.gitkeep`. Use a `.gitkeep` marker to retain an empty `src/`. Links, special
nodes, case collisions, `vendor`, `node_modules`, Composer manifests and
locks, and deployment secrets are excluded. The S3 checksum algorithm
continues to cover the sorted full tree.

| Key | Requirement |
| --- | --- |
| `schema_version`, `type`, `module_api` | Required `2`, `cms-module`, and `1`. Schema syntax, API capability, artifact version and persisted schemas have separate versions. |
| `id`, `version` | Required `vendor/module` and `X.Y.Z`. Each ID segment matches `[a-z][a-z0-9]*(?:-[a-z0-9]+)*`, with 100 ASCII bytes total. `annabel`, `core`, `system` and `ui` are reserved vendors. Version segments are 0–999999999 with no leading zeros. Changed bytes require a new version. |
| `namespace`, `source` | Required `AnnabelExtension\Vendor\Module` and `src`. The namespace removes hyphens and capitalizes the first ASCII letter of each hyphen-separated word. The actual prefix, case-insensitive collisions and containment are checked. |
| `compatibility` | Required object with `cms`, `framework` and `php` ranges. CMS uses its release configuration, Framework its installed published package version, and PHP the running version. Module API is checked independently. |
| `requires` | Required JSON object from module ID to required version range. Use exact built-in names from this release's catalogue, excluding Setup. An absent, disabled, incompatible or cyclic requirement blocks its dependent at runtime. |
| `provider` | Optional contained provider class. |
| `views`, `migrations`, `seeds`, `tables` | Optional `views`, `database/migrations`, `database/seeds` and list of table names. If declaring tables, supply their migration directory. Seeds require declared tables. |
| `permissions`, `server_routes`, `admin` | Optional owned contributions described below. |
| `localization` | Optional `{"defaultLocale":"en","catalogues":{"en":"locales/en.json","ru":"locales/ru.json"}}`. EN is required for a module catalogue and RU is optional. |
| `assets`, `author` | Optional `{"schema_version":1,"manifest":"assets/manifest.json"}` and `{"name":"…","url":"https://…"}`. Author URL is optional and its metadata grants no authority. |

Ranges use exact `X.Y.Z`, `*`, or one to four AND terms using `=`, `>`, `>=`,
`<` or `<=` with one ASCII space. PHP requires a concrete lower bound at or
above 8.2.0. Empty intervals are invalid. Schema 2 resolves roots and
dependency keys bytewise, with dependencies before consumers. Schema 1
retains its declaration order. There is one runtime digest per ID. The
operator manages host package dependencies separately. Dependencies are
hard requirements. Runtime selects installed, enabled and eligible
dependencies. The schema operation plan may include an installed,
disabled dependency whose pinned artifact and applied schema are valid.

Eligible schema 1 artifacts retain their existing IDs, permissions, routes,
version, digest and data. A schema 2 upgrade is explicit and requires a
new version and S3 admission. The system MUST reject unavailable or
incompatible instances before executing their optional PHP. Bundled profiles
and legacy acceptance remain governed by [S3](module-admission.md).

## Services and routes

A provider uses Framework `Codemonster\Annabel\Contracts\ServiceProviderInterface`.
CMS registers providers in dependency order, applies optional routes, and
boots providers in dependency order. A module uses constructor DI and MUST
register bindings only for its own FQCNs. Providers MUST NOT replace
another owner's bindings or instances, register routes directly, or mutate
host middleware. Register and boot must avoid data or network mutation and
output. These author requirements remain part of trusted artifact review.
A dependent
module MUST use a declared hard dependency and the owner's published
interface. Owned synchronous PSR‑14 listeners and S1 policy registration
are supported. PSR‑16 cache keys MUST be scoped to the module, with a TTL.

The route prefix is `/extensions/vendor/module`. Names, permission codes
and navigation IDs start with `vendor--module.`. Permissions are at most
120 bytes. Each route declares `surface`, `method`, `path` and `name`.
Paths are literal. A controller action is a public instance method with
either no argument or a Framework `Request` argument, returning a
`Codemonster\Http\Response`. Generate links with the Framework named
router. CMS checks names and method/path conflicts, including existing
system matcher results. System routes retain priority.

| Surface | Owned contract |
| --- | --- |
| `public` | Read-only GET, empty path or child outside `/admin` and `/api`. Requires `class` and `action`. |
| `admin` | `GET /admin`, host renderer with one declared settings descriptor and owned permission. |
| `api` | GET/POST at an owned `/api/…` child, with `class`, `action` and one owned permission. Authenticated same-origin JSON. |

Declare permissions with `code`, `name`, `category`, optional integer
`sort_order` and optional `delegation` (`restricted` default or `delegable`).
CMS checks `admin.access`, operation permission and current identity.
An API GET may omit `Origin`. A supplied origin must match the configured
CMS origin. An API POST MUST send that exact `Origin`, `X-CSRF-TOKEN`,
and `X-Annabel-Asset-Generation` equal to the pinned generation digest.
Send `Content-Type: application/json` with optional media type parameters,
a decimal `Content-Length` matching the raw body, and a strict JSON
object of at most 16 KiB and depth 8. Transfer encoding and method
overrides are unsupported. API handlers return JSON. CMS applies
`Cache-Control: private, no-store` to API handler responses and removes
`Access-Control-Allow-Origin` and `Access-Control-Allow-Credentials`.
Inside the S1 write transaction the actor is
refreshed again. A module write service MUST
check current actor authority and enforce its object policy where relevant
before mutating data. It MUST preserve data on a failed or stale write.

| Failure | Response |
| --- | --- |
| Missing actor, forbidden operation or invalid origin | 401 or 403 as applicable. |
| Unavailable optional route | 404. |
| Stale generation | 409 with `asset_generation_changed`. |
| Missing usable length or use of transfer encoding | 411. |
| Body over limit, unsupported media type or invalid CSRF token | 413, 415 or 419 respectively. |
| Invalid input or method override | 422. Settings value errors may carry `errors[field][]`. |
| Invalid API handler response | Controlled 500. |

Use the existing [ANN-002 failure semantics](administration-standard.md#http-authorization-and-concurrency)
and [S3](module-admission.md) bootstrap and pending-state behavior.

## Public presentation and settings

The approved CMS interfaces are
`ModuleMessages::get(string $owner, string $key): string` and
`ModulePublicPage::render(string $view, string $title, array $data, array $assetIds = []): Response`
under `Codemonster\Cms\Modules\Core\Contracts`. Both require the owning
request context. The page adapter requires an owning Public route.
Messages use the site locale on Public routes and the Admin account locale
then the deployment default on Admin/API routes. Catalogue lookup tries the
resolved locale, its base language and EN.

Each catalogue is a strict UTF-8 JSON object at most 64 KiB and depth 16,
with at most 512 entries. Keys are at most 96 ASCII bytes and match
`[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*`. A value is nonblank plain text of at
most 512 UTF-8 bytes. ASCII control characters, angle brackets and braces
are excluded. For a module with a catalogue, EN is required and RU is
optional. Every declared navigation, title, field and option label MUST
exist in EN. Missing dynamic keys return an ellipsis with private diagnostics.

The Public adapter resolves one owned Razor fragment, with an exact view
name such as `northstar--noticeboard::index`. Stage 8 uses the CMS module
shell with one ANN-003 generation and collector, bounded rendering,
RenderScope, safe response headers and D5 diagnostics. The active ANN-004
theme still governs standard Pages. Module Author API 1 uses the separate
CMS module shell. A future additive, opt-in ANN-004 capability can accept the
same bounded fragment and asset requirements. Existing themes retain the
module shell and the author-facing `render()` signature stays compatible.

The first Admin screen type is Settings Form. `admin.navigation` contains
one owned item under `settings`, with `label_key`, exact GET URL and its
grant. `admin.settings` names the Admin `page`, API `read` and `write`,
`title_key`, and `schema: "config/settings.json"`. Page and read share a
grant. Write uses a different grant. The 16 KiB boot descriptor contains
localized labels, typed options and checked same-origin URLs. A read-only
actor receives no write URL. Admin and Setup assets are release-owned.

The settings schema is a strict JSON object at most 16 KiB and depth 8.
Its exact keys are `settings_schema_version` (integer from 1 to 2147483647)
and `fields` (an ordered array of 1–16 field objects). Every field requires
`key`, `type`, `label_key` and a typed `default`. The unique field key
matches `[a-z][a-z0-9_]{0,47}`. Each field accepts exactly the common
keys and the required type-specific keys in this table. Defaults use the
same bounds as saved values. The server validates exact types without coercion.

| `type` | Required extra keys | Default and saved value |
| --- | --- | --- |
| `text` | `max_bytes` integer from 1 to 1024 | UTF-8 string up to `max_bytes`, including empty. ASCII control characters are excluded. |
| `multiline` | `max_bytes` integer from 1 to 4096 | UTF-8 string up to `max_bytes`, including empty. Tab, LF and CR are allowed among ASCII control characters. |
| `boolean` | None | JSON boolean. |
| `integer` | `min` and `max`, ordered JSON integers in the signed 32-bit range | JSON integer in the inclusive interval. |
| `enum` | `options`, an array of 1–16 closed `{value,label_key}` objects with distinct values matching `[a-z][a-z0-9_-]{0,47}` | A string equal to one of the option values. |

Defaults initialize new records. Both GET and successful POST return
HTTP 200 with a complete `{revision,values}` JSON object up to 16 KiB.
POST takes `{expected_revision,values}`. Each `values` object has exactly
the field keys of the schema. A successful write advances the revision.
Revisions are positive JSON integers up to 2147483647. The module owns persistence and
uses atomic compare-and-swap. Invalid fields return 422 with
`errors[field][]`. A stale revision returns 409. The Admin preserves the
draft and asks before discarding it.

## Data, resources and lifecycle

Schema 2 declares exact table names `m_<vendor>_<module>_<local>` within
64 ASCII bytes. Replace hyphens by underscores. New migration basenames
use `YYYY_MM_DD_HHMMSS_<vendor>_<module>_<operation>`. Old applied
basenames and bytes remain in the journal. Ownership claims are recorded
with the pending transition under existing locks before DDL. Claims are
append-only for the same module ID. A later version retains its declared
table history. Ownership transfer and claiming an unowned physical table
are outside this contract. Actual DDL/DML reviewed with the artifact
MUST target owned tables. Ownership checks do not isolate trusted PHP.
Cross-module data access uses the owning interface and may carry opaque IDs.
Install seeders initialize missing rows idempotently. Updates use migrations.

Use the [ANN-003](asset-management-standard.md) Public asset graph and
`module/vendor/module:entry` owner IDs. Use operator
[ANN-005](component-standard.md) enrollment for contained component artifacts
of the same vendor. Admin and Setup packages contain release-owned
JavaScript and CSS. Components keep their own data versions and may use their
admitted asset IDs.

All operations follow the existing S1 authorization and S3 locking and
pending-state rules. An operation that must exclude reverse dependencies
refuses to proceed if the applicable installed dependent metadata cannot be
verified against its exact artifact and version.

| Operation | Conditions |
| --- | --- |
| Install | An exact admitted artifact, an available schema plan and the schema maintenance window. Ends disabled. |
| Disable | An enabled optional module, no enabled installed dependent, and an ANN-005 reference check before removal. |
| Update | A pinned installed record, a strictly newer admitted candidate, the schema maintenance window and an available schema plan. Enabled installed dependents block the operation. Install and update require the selected digest in the schema 2 management request. An update ends disabled. |
| Uninstall | A disabled installed module, no installed dependent and an ANN-005 reference check before removal. Claims, owned data and migration history remain. |

The Update row applies to ordinary updates. A separately accepted and qualified coordinated deployment profile may retain an enabled dependent only when its exact installed identity and eligibility against both the source and target owner are verified. The transition MUST retain the writer fence and bind exact source and target deployment pins, a verified recovery point, explicit target owner activation, and target readiness before reopening writers. If any condition is missing, enabled installed dependents block the update.

The coordinated profile defined in [ANN-007](extension-lifecycle-standard.md#6-установка-активация-и-обновление) takes effect only after final acceptance of ANN-007 and completion of Stage 9.

Use the separate ANN-005 operator workflow for component schema changes and
references across an update. Recovery requires a matching set and follows
[Module Operations](module-operations.md).
Provider failure, a corrupt installed registry or pending schema state returns
a controlled 503 without dispatch. Optional ineligible routes are unavailable.
Required asset and rendering failures follow ANN‑003 and D5.

## Conformance

Module Author API, manifest schema and artifact versions are independent.
Public contract changes follow the [release policy](../../maintenance/RELEASE.md).
A manifest upgrade is explicit. Stored settings, component instances and
applied migrations keep their own compatibility and migration rules.
Preserve supported old data and coordinate persisted schema changes with
the owning migration and recovery workflow.

Follow the [Module Author Guide](module-author-guide.md) and
[Stage 8 acceptance](module-acceptance.md). The minimal artifact and
Noticeboard are separate deliveries. Qualification requires published
dependencies, reproducibility, lifecycle and recovery, browser and resource
evidence, and S1–S6 and ANN‑002–005 regressions. A PASS applies to its measured
profile. Manual accessibility and commercial deployment have separate evidence.
ANN‑007 through ANN‑009 retain their [roadmap](development-roadmap.md) scope.
