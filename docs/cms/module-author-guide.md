# Author an independent Annabel module

Use [ANN-006](module-standard.md) and keep the module tree separate from
CMS. Start with the complete [minimal artifact](../../applications/annabel-cms/tests/fixtures/modules-v2/minimal).
The release must advertise Module Author API 1. The sample ranges illustrate
compatibility declarations. Qualification applies to exact runtime and lock combinations.

## Implement a feature

The [Noticeboard artifact](../../applications/annabel-cms/tests/fixtures/modules-v2/noticeboard)
runs without changes to the host app or its package manifests:

- `module.json` declares a provider, its owned routes and permissions,
  one settings screen, a table, migration and seed roots, EN/RU and Public CSS.
- `src/Provider.php` registers its concrete store and read-only `NoticeReader`
  interface. The [dependency fixture](../../applications/annabel-cms/tests/fixtures/modules-v2/noticeboard-reader)
  consumes the interface with a versioned hard dependency, without a direct database query.
- `src/NoticeStore.php` refreshes S1 identity and checks the operation grant
  before the revision-checked UPDATE in the CMS-managed Auth transaction.
  A write action must avoid starting a second transaction on the same connection.
- `config/settings.json` shows defaults and every supported type. Keep users'
  stored values and schema versions separate from translation labels and defaults.
- `views/index.razor.php` is an owned, escaped fragment. Its CSS entry is
  selected through ANN-003. The CMS chooses the document layout.
- `components/notice` adds a separate ANN-005 content block under operator
  enrollment. The block renders its own editor data through Razor. Its
  renderer has no database or service lookup.

The compatible 1.0.1 fixture uses the same tree, with only `module.json`
`version` changed to `1.0.1` and
[the replacement Russian catalogue](../../applications/annabel-cms/tests/fixtures/modules-v2/noticeboard-update/locales/ru.json).
The update leaves migration bytes, data schemas, permissions and component
bytes intact.

In a Public route, use the Framework's `router()->route('vendor--module.name')`
for links to declared routes. Use the `ModuleMessages` and `ModulePublicPage`
interfaces listed in ANN-006 for text and rendering. Catalogue values are
plain text and exclude angle brackets and braces. Translate a key in `en`
first, then add a locale-specific value in `ru`. Keep links and markup in
the owned template, which escapes values when it renders them.

## Prepare for admission

Publish only the artifact tree and prebuilt Public assets. Keep the
development toolchain, secrets and deployment files outside it. Run the
host `php bin/modules digest HANDLE` over the final contained tree.
Document required public PHP packages and provide tested version evidence
to the operator. Test the disabled owner, missing requirements, malformed
settings, stale revision, read-only actor and native Public output.
See [Module Operations](module-operations.md) for admission and recovery.
