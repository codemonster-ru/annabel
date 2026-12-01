# Author Page components

Use the [ANN-005 contract](component-standard.md) and review the exact
built-in artifacts under [resources/components](../../applications/annabel-cms/resources/components).
Each contains a complete manifest, a Razor renderer and English/Russian
label catalogues. Templates receive validated values as `$contentData`.
They render independently of a theme's layout.

| ID | Content and settings | Rendering |
| --- | --- | --- |
| `annabel/plain-text` | Multiline text up to 96 KiB | Escaped text with whitespace preserved |
| `annabel/rich-text` | Restricted rich-text AST | Typed CMS-rendered fragment |
| `annabel/heading` | Text and level 2 or 3 | Fixed semantic heading |
| `annabel/hero` | Heading, optional body and paired action label/URL, finite variant | Section with optional link or inert preview label |
| `annabel/call-to-action` | Heading, optional body, link label and URL, finite emphasis | Native link |
| `annabel/code-block` | Code and finite language | Escaped pre/code without a highlighter |
| `annabel/features` | Optional heading and up to 12 items with title, description and paired action | Responsive grid and ordered authoring |
| `annabel/divider` | Empty data and settings | Semantic hr |

The [built-in conformance document](../../applications/annabel-cms/tests/fixtures/components/built-ins.json)
contains all eight types.

A Page can contain up to 128 components and up to 256 KiB of serialized
UTF-8 JSON. Encoded quotes and backslashes count toward that byte total.
Object keys must be unique after JSON escape decoding. Keep large-content
examples within both the individual field limit and the whole document limit.

## Minimal definition

[Plain Text](../../applications/annabel-cms/resources/components/plain-text/component.json)
defines one multiline field, an empty settings schema and the entry
`component.main`. Its renderer is:

```razor
<div class="annabel-content-text">{{ $contentData['text'] }}</div>
```

A document supplies an exact instance identity and schema version:

```json
{
  "version": 1,
  "blocks": [{
    "id": "270fb372-2d69-4c3c-9c6b-1bb64d11271f",
    "type": "annabel/plain-text",
    "schemaVersion": 1,
    "data": {"text": "Overview\nSecond line"},
    "settings": {}
  }]
}
```

Never interpolate field data into a logical view name or raw HTML. Use
`{{ $fragments['body'] }}` for a CMS-owned rich-text fragment inside the
HTML body. `$data` is an evaluator variable in Razor 2.2.0. Use
`$contentData` for the component's fields.

Keep output proportional to the content. The component's final limit is
the bytes remaining after earlier blocks, and the layout or preview shell
counts toward the complete 1 MiB response. Repeated writes through includes
and lazy slots also count against the per-render aggregate budget. Avoid
allocating large strings in trusted PHP before writing them.

## Independent FAQ

Copy the [optional S3 reference module](../../applications/annabel-cms/tests/fixtures/modules/content-reference)
as a separate artifact and follow [operator enrollment](component-operations.md).
Its manifest contains no executable provider, permission, route or
migration. The source directory satisfies S3 metadata requirements.
The content schema stores questions, answers and a presentation setting.
The renderer generates per-instance DOM IDs from `$context->domId`.
It shows native details/summary before any JavaScript is available. Its
`ui.accordion` capability requests the shared release bootstrap. Only
successful initialization reveals the UI Razor Accordion and hides the
native controls. Native output stays available with JS blocked. Static
Content Preview uses the native presentation only.

The [v2 reference artifact](../../applications/annabel-cms/tests/fixtures/component-upgrades/content-reference-v2)
renames the question field to `prompt`. Use the reviewed migration in the
operations guide to prove the schema upgrade and exact recovery.

## Edit a Page

Open Pages and choose Structured content on a new Page. Existing plain
Pages offer conversion. Save the conversion with the original text before
editing its blocks. Use the keyboard-labelled controls to add, move,
duplicate and remove entries. Open a block to edit its fields, and use
the Rich Text controls for paragraphs, headings, lists, code and links.
The paste panel imports plain text as paragraphs.

The server applies Page authorization and compare-and-set rules. Keep the
draft on a validation or network failure. A conflict requires a reload and
an explicit decision about the draft. Saving an already published Page
updates its public content immediately. When enabled for the qualified
release, Preview draft content opens the static sandboxed view without
saving or changing the active theme.
