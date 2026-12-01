# ANN-004 Theme Standard

Status: Accepted for the qualified local profile on 2026-11-30.
The [Stage 6 acceptance record](theme-acceptance.md) records the scope and
the owner's final performance decision.

MUST defines a requirement. SHOULD allows a documented deviation with
equivalent conformance evidence. MAY identifies a supported choice.

## Trust and compatibility

A theme MUST present the public result supplied by the CMS. The CMS owns
routing, permissions, publication, data storage, HTTP status and security
policy. Themes MAY use published Razor and CodeMonster UI components. The
operator MUST review PHP/Razor, CSS, JavaScript, expected bytes, and their
provenance before admission. The author API limits supported integration.
Trusted theme code executes with the worker's authority.

Setup and Admin MUST retain separate execution roots and ANN-003 scopes.
Theme code MUST use only the presentation contract, excluding direct
filesystem includes, queries, network I/O, authorization, and service
container access. Theme manifests MUST be declarative. Standalone executable
PHP, module providers, migrations, routes, and Composer autoloading are
outside the contract. Production assets MUST be ready without Node.js.

A theme ID MUST be two ASCII segments separated by a slash. Each segment is
1–32 bytes and matches `[a-z][a-z0-9]*(?:-[a-z0-9]+)*`. The release reserves
`annabel/*` and ships `annabel/system`. A version MUST be three numeric
SemVer components with at most nine digits each and no leading zeros,
prefix, prerelease or build suffix. An ID and version bind to one SHA-256
tree digest. Directory markers and file hashes are sorted by path. The
operator's admission record stores the digest outside the hashed tree.

The version 1 compatibility declaration MUST specify Theme API 1 and exact
published UI Razor 2.0.0 for this profile. Optional CMS version bounds use
inclusive minimum and exclusive maximum. Up to eight distinct capability
codes MAY be declared. The version 1 profile recognizes `ui.icons`,
`ui.vanilla-forms` and the ANN-005 candidate `content.components-v1`. An unavailable capability, API or cohort makes the
theme incompatible.

## Manifest and tree

`theme.json` MUST be a UTF-8 JSON object of at most 64 KiB and depth 16.
Reject duplicate keys, unknown fields, wrong types, BOM and unsupported
schema. Required names must remain nonempty after trimming.

| Field | Requirement |
| --- | --- |
| `schemaVersion` | Required integer 1. |
| `id`, `version` | Required stable identifiers defined above. |
| `name` | Required plain text, at most 80 Unicode characters. |
| `description`, `author`, `license` | Optional text, at most 512, 100, and 128 characters. License is informational. Description MAY contain LF. |
| `compatibility` | Required `cmsThemeApi` and `uiRazor`. Optional `cmsVersion` contains `minInclusive` and `maxExclusive`. |
| `requires` | Optional list of capabilities, empty by default. |
| `templates` | Required `root`, `layout`, `page`, and `notFound`. Optional `home`. Views are relative to `root`. |
| `assets`, `settings` | Optional object referencing `manifest` or `schema` respectively. |
| `localization` | Optional object with `defaultLocale` and `catalogues`. |
| `previewImage` | Optional contained PNG/WebP path, at most 1 MiB and 1600×1200 pixels. Inspect actual bytes before display. |

All other file references are relative to the artifact root. Segments MUST
match `[A-Za-z0-9][A-Za-z0-9_.-]*` and the complete relative path MUST fit
in 240 bytes. Reject absolute paths, dot segments, symlinks, hardlinks,
special files and case collisions. Allow at most 1,024 file/directory
entries, 12 levels, 64 MiB total and 256 Razor files of 256 KiB each.
An author MAY organize directories under the manifest roots. The examples
use `views`, `assets`, `locales` and `settings.schema.json`.

## Admission, selection and recovery

Discovery MUST inspect bounded metadata without executing theme code.
Only the operator has authority to install an exact verified artifact into
a protected location. The prepared registry MUST be tied to a published
generation and protected from worker changes. The worker MUST lack write
authority over all executable roots, traversed parents, registry bytes
and asset storage. System Theme is release-controlled. Staged candidates
MUST stay outside execution, asset resolution and preview.

Discovered means a candidate exists. Admitted means the operator accepted
its exact tuple. Available requires confirmed identity, supported capability
and intact, ready templates and assets. Active is the committed choice.
Record incompatible, invalid and unavailable conditions without private
paths. A running release supports one exact version per ID in its generation.

The CMS MUST pin ID, version, digest, asset generation, settings revision
and activation revision throughout a response. Activation MUST check
availability, the ready generation and current permissions, reject stale
revisions with 409, and atomically commit the choice and redacted audit.
Short write transactions MUST exclude rendering, network calls and file
publication. Initial installation and upgrade MUST bind System. Only an
explicit authorized switch or matching operator recovery may change the
choice after failure.

An omitted Home entry MUST select the generic page. A missing published
record MUST return themed 404. A missing required template, corrupt
required artifact, missing choice, invalid settings fingerprint, or
missing generation MUST produce controlled 503. Failure of a valid
template during Razor rendering MUST produce controlled 500. ANN-003
mandatory asset failures MUST retain 503. Discard buffered output.
Require no-store and a diagnostic reference without private paths. Keep
System Theme available for authorized recovery. Restore old snapshots as
new revisions and retain assets according to ANN-003.

## Templates and data

| Entry | Rule |
| --- | --- |
| `layout.default` | Required document template. It has no parent layout. |
| `page.content` | Required published page. |
| `page.home` | Optional separate Home. |
| `error.not-found` | Required Pages 404, with null page. |
| `partials.*` | Contained logical lookup. `partials.nav.primary` maps to `partials/nav/primary.razor.php` under the template root. |

The locator MUST use exact theme paths and expected bytes, and MUST
bound nested lookups. Namespace/global fallback, paths from request inputs
and selection of the PHP engine are excluded. Use literal Razor references
and contained partials. Missing or cyclic references MUST fail before sending
HTML. Template bytes MUST be compiled into private per-release and
per-artifact paths bound to compiler, components, and resolution policy.
Preview uses a distinct cache scope. Committed settings and locale are
data inputs. Executable path reuse requires identical source bytes,
including with OPcache timestamp validation disabled.

Private diagnostics MUST correlate the public error reference with the
selected theme, entry, resolution boundaries and available Razor source
location. When a precise source line is unavailable, report the nearest
known template boundary. Public error responses MUST omit template paths,
exception details and partially rendered HTML.

`$site` carries name, locale, and CMS homeUrl. `$page` is nullable and
carries title, slug, url and content with `kind=plain-text` and string
`text`. Home is canonical at `/`. `/pages/home` remains readable.
`$meta` carries title and optional description and canonicalUrl.
`$context` carries surface (home/page/not-found), themeId and isPreview.
`$settings` is the normalized settings map. `$texts` supplies
`get(key, params)` and locale resolution. `$uiMode` is light, dark or
system independently of the active theme. `$assets` offers `require`,
`head`, and `body`. Internal records and ORM objects are excluded.

Use Razor 2.1.1 `@extends('layout.default')`, `@section('content')`,
`@yield('content')`, and `@include('partials.header')`. UI named slots
use `<razor-slot name="header">`. Layouts MUST emit an escaped title,
optional metadata, language, charset, viewport, skip link, header, footer
and one main landmark. Themes MUST escape public text and settings,
preserve plain-text line breaks and use validated URL contexts.
Use native keyboard and focus behavior, test all palettes and UI modes,
and retain access to essential content without JavaScript.

The [ANN-005 candidate](component-standard.md) adds the
`content.components-v1` capability. When enabled, a structured Page carries
`content.kind=components-v1` and a `RenderedHtml` `content.html` fragment.
Place that fragment once inside the content area. Legacy Pages keep
`plain-text` and `text`. A theme without the capability receives the
verified plain-text projection. The current selection screen reports this
behavior. Theme Preview continues to render saved published content.

## ANN-003 assets

Optional assets use owner `theme/vendor/name`, exact artifact identity,
stable local IDs, Public scope and the published UI cohort. `assets.manifest`
is at most 128 KiB. It declares `schema_version=1`, up to 512
`files` with MIME and SHA-256, and up to 128 `entries`. Each entry
has name, file, kind, ordered requires and optional versions/media.
Paths are relative to the descriptor directory. Serve only declared
static assets. The theme allowlist covers CSS, JS/MJS, PNG, WebP, JPEG,
GIF, ICO and WOFF2. Shared UI SVG/icons remain release-controlled.

Theme entries may depend on their own owner and the shared UI tokens,
styles, fonts and utilities. All relative CSS and ESM resources must
resolve within the published graph. The operator verifies shared Runtime
imports as part of cohort qualification. Request eligibility MUST be
enforced transitively. Only the selected owner's requirements are
eligible. Collect before first head output, deduplicate, and use the
same frozen plan for body. Use SRI, strict public CSP, external CSS/JS,
scoped token overrides and finite CSS presets. Ordinary public pages
MUST retain zero Vanilla JavaScript bytes.

## Settings and localization

A settings schema MUST be a bounded JSON object (32 KiB) containing
`schemaVersion=1` and at most 32 fields. A field has key, type, label
(up to 80 characters), default and optional catalogue labelKey. Keys
match `[a-z][a-zA-Z0-9]{0,47}`. Define types as follows.

- String requires maximum length 1–512. Trim and validate plain Unicode text
  with optional LF when multiline is enabled.
- Boolean accepts only JSON true/false. Integer uses signed 32-bit bounds
  with explicit minimum and maximum.
- Enum accepts one of at most 16 distinct stable lowercase values.
- Color normalizes only hex `#RRGGBB`. Settings MAY select a finite set of
  audited external CSS presets.
- URL permits a validated published route or HTTPS hyperlink without unsafe
  schemes, credentials or control characters, limited to 2,048 bytes.
  A URL setting is used only as a hyperlink.

Omitted values get validated defaults. Unknown keys and invalid
values MUST return 422. A snapshot of at most 16 KiB binds exact ID,
digest, revision and schema fingerprint. Save, reset and restore append
snapshots. A settings update for the active theme advances the active
selection revision in the same transaction. Author-defined executable
settings migrations are excluded. Operator version changes retain only
values that pass the new schema with an explicit incompatibility report.

Localization MAY declare up to eight distinct normalized language tags
of at most 20 ASCII bytes. Catalogue JSON is at most 64 KiB and 512
entries. Keys (at most 96 bytes) match
`[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*` and values are plain text up to 512
characters. Named scalar placeholders use `{name}`, with identical
required names across translations. Resolve the site tag, its base,
default locale, then EN. Missing keys return a safe placeholder.
Annotate fallback fragments with their resolved language. Admin can
translate metadata and schema labels using its independent locale.
System and Fieldnotes MUST cover EN and RU.

## Admin and preview

Every operation MUST enforce admin.access and its server policy.
`themes.view` and `themes.settings.update` are delegable.
`themes.activate` and `themes.preview` require permanent superadministrator
authority and existing recent password confirmation (at most 15 minutes).
Settings and selection operations MUST use CSRF, explicit HTTPS origin,
revisions, and audited writes. Admission and file publication are
operator-only.

The standard profile MUST operate without preview configuration. The
preview-enabled profile MUST serve a separate explicitly allowed HTTPS
hostname and dedicated paths. No Admin session cookie or Setup/Admin API
is accepted there. Preview can read only published Pages. Apply validated
draft settings, pinned version/digest/generation and base revision.

Handoff MUST be a one-time credential via POST body (at most 60 seconds),
followed by 303 to a clean URL. Preview uses a host-only Secure HttpOnly
cookie for at most 10 minutes. Verify live original Admin session, current
authorization and pinned settings and deployment before rendering. Logout,
expiration, account disable, revocation and pin change invalidate preview.
Support explicit exit. Require private no-store, noindex/nofollow,
no-referrer and frame-ancestors none on preview responses. Token and
credential material MUST be absent from URLs and diagnostics.

## Versioning and conformance

Manifest, template names, supported data, settings, locales, assets and
failure behavior form the author contract. SQL, storage, routes, cache
paths and implementation classes belong to the CMS. Make incompatible
contract changes explicit with a new version.

Acceptance requires the built-in System theme and an independently
admitted reference. Verify CMS S1–S6, ANN-002, ANN-003, D5, browser behavior,
exact published dependencies, performance, packaging, fresh installation,
upgrades and rollback preserving post-cutover writes. Record evidence for
the qualified Linux/FPM/MySQL/HTTPS profile. Commercial qualification is
separate. See the [author guide](theme-author-guide.md), [operator
procedures](theme-operations.md) and [acceptance record](theme-acceptance.md).
