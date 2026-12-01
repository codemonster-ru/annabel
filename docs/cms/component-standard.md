# ANN-005 Component Standard

Status: **Accepted for the qualified local profile.** The exact runtime,
closure evidence and remaining commercial qualification are recorded in the
[component acceptance record](component-acceptance.md).

MUST is required. SHOULD permits a documented alternative with equivalent
evidence. MAY identifies a supported choice.

## Ownership and author API

Pages owns routing, publication, metadata, authorization, ordering, the
content document and revision. Components define typed content and render
its public presentation. Themes own layout, design tokens and placement.
Modules own business services. CodeMonster UI supplies shared primitives.
ANN-003 owns asset publication, eligibility, generations, SRI and retention.

The author API is the manifest, schemas, component instance and documented
Razor bindings. Registry encoding, persistence, cache paths, controller
routes and editor implementation are internal. Trusted executable artifacts
run with the worker's authority. The author API MUST exclude ORM, Auth,
container, filesystem and network operations.

## Manifest and admission

An artifact MUST have a UTF-8 `component.json` object of at most 64 KiB and
depth 16. Unknown or duplicate decoded keys are invalid. Values MUST match
their exact JSON types.

| Field | Requirement |
| --- | --- |
| `schemaVersion` | Required. Integer 1 for the manifest format. |
| `id` | Required. Two lowercase ASCII publisher/name segments, each 1–32 bytes. A segment matches `[a-z][a-z0-9]*(?:-[a-z0-9]+)*`. `annabel/*` is reserved for the release. |
| `name`, `description` | Nonempty plain name up to 120 bytes. Optional plain description up to 512 bytes. |
| `version` | Required stable three-part SemVer. Up to nine digits per part, with no leading zeros, prerelease, prefix or build metadata. The operator binds identity and version to exact tree bytes. |
| `compatibility` | Required `componentApi:1` and exact `uiRazor:"2.0.0"`. Optional `cms` contains `min` inclusive and `maxExclusive`. Optional `capabilities` lists up to eight unique supported names. The initial capability is `ui.accordion`. |
| `instanceSchemaVersion` | Required integer from 1 to 2,147,483,647. One schema per active definition in v1. |
| `dataSchema`, `settingsSchema` | Required closed objects containing ordered `fields` lists. Up to 32 KiB per schema. |
| `renderer` | Required `entry:"component.main"` and `views` containing that entry and up to seven named `partials.*`. Paths MUST be contained under `views/` and end in `.razor.php`. |
| `assets` | Optional closed object with up to 16 distinct Public IDs in `required`. Use allowed shared or exact owner resources. Asset files use the existing ANN-003 owner manifest. |
| `localization` | Optional `defaultLocale` and `catalogues` map. Up to eight locale files, including the default. Each is at most 64 KiB with up to 512 plain values of up to 512 bytes. Placeholder sets MUST agree between translations. |
| `category`, `preview` | Optional segment and optional closed `{"summary":"…"}` with a plain string up to 256 bytes. |

The operator MUST prepare a protected release registry from release-owned
definitions and explicitly enrolled exact S3 modules. Inventory and discovery
MUST handle declarations as data. Reject invalid paths, symlinks, aliased
files, collisions, duplicate IDs and a version/digest conflict. Each optional
definition MUST match its admitted owner version and digest. Its owner MUST
also be enabled for request eligibility. The request MUST pin the registry to
its asset generation and module snapshot. No discovery of a newer version or
registration of CMS type names in the Razor tag registry is permitted.

## Document and schema

A structured Page document has `version:1` and an ordered `blocks` array.
Each block contains `id`, `type`, `schemaVersion`, `data` and `settings`.
ID is a lowercase UUIDv4 unique within the Page. Reordering and editing MUST
retain it and copying MUST assign a new one. Data and settings are JSON
objects, including empty objects. Validation MUST distinguish JSON lists,
objects and null. Editing MUST reject invalid or unknown fields without
dropping stored content. Defaults are typed literals and MUST be materialized
when creating a block or in an explicit migration. Reading a canonical document
MUST NOT insert a default.

Each field descriptor contains `key` and `type`. Keys match
`[a-z][a-zA-Z0-9]{0,47}` and are unique at that object level. Descriptors MAY
add `required`, `nullable`, `default` and `labelKey`. Required means
present, nullable means explicit null is allowed. A list item has a type
descriptor without key, required, default or label key.

| Type | Exact values and additional constraints |
| --- | --- |
| string, multiline | UTF-8 with required `maxBytes` up to 4,096 or 98,304 respectively and optional `minBytes`. Multiline preserves tabs and LF, CR and CRLF. Reject other C0 controls and DEL. |
| boolean | JSON boolean. |
| integer | JSON integral token within signed int32. Optional paired `min` and `max`. |
| decimal | Exact string with up to 12 digits, a point and required scale from 1 through 6. Optional paired bounds of the same form. No exponent, leading zeros or negative zero. |
| enum | One of 1–32 unique strings up to 120 bytes or int32 values of the same type. |
| url | At most 2,048 bytes. A root-relative Page URL, a bounded local ASCII anchor or HTTPS with ASCII DNS host, no userinfo and port 443 if set. Reject encoded controls and backslashes. |
| color | `#RRGGBB`, normalized to lowercase. It never becomes an authored CSS declaration. |
| richText | Top-level data only. Restricted AST below. |
| object, list | Ordered `fields` or `item` and required `maxItems` with optional `minItems`. Closed object keys. |
| mediaRef | Reserved. Rejected by v1. |

Settings permit boolean, integer, decimal, enum and color presentation fields.
The server MUST enforce all limits together.

| Boundary | Limit |
| --- | --- |
| Raw and canonical document, plain projection | 256 KiB each |
| Blocks, canonical instance | 128 blocks and 128 KiB per instance |
| Structured HTTP transport | 512 KiB before body capture |
| Object, list, composite nesting | 32 fields, 32 items, three composite levels |
| Raw JSON, aggregate parsed nodes | Depth 24 and 8,192 nodes |
| Rich text | 200 nodes per block |
| Template graph and request | Eight include levels, 16 resolutions per instance, 512 component resolutions per Page |
| Complete structured HTML and Content Preview responses | 1 MiB, including layout or preview shell |
| Razor intermediate capture, aggregate writes per render operation | 1 MiB per capture and 8 MiB across nested captures |

Rich text is `{"nodes":[…]}`. Paragraph, H2, H3 and quote have `children`.
Ordered and unordered lists have `items`, each itself a flat list of inline
nodes. A code block has multiline `text` up to 16 KiB. Inline `text`,
`em`, `strong`, `code` and `link` carry plain `text` up to 4 KiB.
Links additionally require a validated `url`. Other tags, markup, attributes,
media and executable nodes are invalid. Only the CMS presenter emits HTML.

The projection MUST retain block, field, list and rich-text node order.
A link carries its label and URL. Null and absent fields are skipped, and
settings are excluded. One Plain Text instance projects to its exact text.
Pages MUST store this projection, the canonical document, the revision and
Page metadata in one write. `NULL content_document` retains the previous
plain-text Page behavior. Conversion MUST be explicit and preserve the
original bytes. Stage 6 emergency reads use the saved projection.

## Rendering, themes and assets

Use the published Framework 1.17.1, View 2.3.1, Razor 2.3.0 and UI Razor
2.0.0 qualification profile. An instance is rendered once through the
exact component root. Includes MUST use declared literal partial names and
MUST NOT select a theme or global view. Private executable cache identity
includes release, generation, component/owner digests, compiler and UI
registry signature, lookup policy and render role.

An installed Page uses one Razor render scope for component templates, the
theme layout and nested UI Razor engines. Content Preview uses its own
scope. Trusted artifact and component locators verify the admitted template
digest against the same source bytes used by the compiler. These bytes are
retained for the scope and read again on a subsequent request. The scope
preserves the legacy content payload and output contract.

The template receives `$contentData`, `$settings`, `$context` with read-only
`locale`, `isPreview` and `domId`, `$texts->get()`, and `$fragments` for
CMS-rendered rich text. Razor escapes text and validated URLs. Trusted
`RenderedHtml` is used only in HTML body. D5 must retain the source
location or nearest verified boundary and the original exception cause.

Rich text and ordered component aggregation MUST enforce the remaining
output budget before appending. Each component receives the remaining final
fragment limit. Content Preview reserves its fixed shell before rendering.
Nested Razor engines inherit the active capture and aggregate budgets.
Exact-size output is allowed. Overflow returns a controlled 500 before any
partial HTML is sent. Output limits bound retained HTML bytes. PHP may
allocate a large temporary string before a write reaches the handler. These
limits provide no guarantee for PHP peak memory or execution time.

An ANN-004 theme with `content.components-v1` receives
`page.content.kind=components-v1` and one `html` fragment. Legacy Pages
always get `plain-text`. A legacy theme gets the verified projection
without rendering components or requesting their presentation assets.
A structured renderer failure MUST NOT trigger a representation switch.

CMS MUST collect all eligible resource requirements before the theme freezes
the one Public plan. Use ANN-003 exact owner eligibility and dependency
ordering. Deduplicate shared CSS and Vanilla. Non-interactive consumers
transfer zero Vanilla JS. Required content MUST remain available without
JavaScript, and enhancement SHOULD support disconnect and restart. Only
eligible pages request the shared accordion bootstrap.

## Editing, preview and recovery

The Admin editor MUST preserve server-authoritative schemas, Page ACL,
revision conflicts and dirty drafts. Add, edit, remove, duplicate and reorder
MUST be keyboard operable and use localized labels. Public and Admin locale
selection are independent. Definition text falls back from exact locale to
primary language to the declared default. Author content keeps its own text.

Editing and publication follow current Page permissions. Show the live-edit
effect before saving an already published Page. Corrupt or unavailable
stored content MUST remain read-only in the editor until recovery.

Content Preview MUST pass a same-origin HTTPS browser gate before it is
enabled. It uses bounded POST, CSRF, expected revision and Page policy,
then renders into a static opaque iframe with enforce-mode CSP. The final
HTML is checked, links are inert and the only style is fixed CMS typography
authorized by its hash. The response MUST prevent storage, indexing,
referrers, active forms, navigations and network resources. Theme Preview
remains the separate ANN-004 path for published content.

Manifest, API, artifact, document and instance schema versions are
independent. Compatible artifact updates retain Page bytes. Schema upgrades
MUST use a reviewed operator conversion, bounded inventory, validated
preimages, CAS and resumable recovery. Disable/removal MUST be guarded
against references across published, unpublished and scheduled Pages.
Emergency disable preserves bytes and surfaces an unavailable definition.

Invalid input returns 422, oversized transport returns 413 and stale
revision returns 409. Missing required assets or definitions return 503.
Corrupt persisted data, incompatible instance schema and rendering failures
return 500. A broken deployment pin fails readiness. No failure returns
partial HTML or private content. Use a public correlation reference and
bounded private diagnostic details.

Conformance includes the [acceptance matrix](component-acceptance.md),
the [author example](component-author-guide.md) and the
[recovery runbook](component-operations.md). Meet the accepted Stage 6
barriers and separately verify the approved structured resource budgets.
