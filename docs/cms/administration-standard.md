# ANN-002 Administration Standard

**Accepted** for the built-in Admin and Setup reference implementation.

## Scope

This standard applies to built-in Admin screens and the independently built
Setup application. Annabel CMS owns permissions, resource state, and workflows.
CodeMonster UI owns component semantics and tokens. MUST, SHOULD, and MAY
express requirements, defaults with permitted exceptions, and options.

## Screens, registration, and layout

- A built-in screen MUST retain its HTML route, stable internal screen ID,
  operation permissions, and navigation relationship. Features MUST be
  explicitly included by the Admin entry and MAY lazy-load their screens.
  A lazy screen MUST offer an accessible loading status and a recovery action
  after a failed load.
- The server MUST resolve current permissions and remove inaccessible
  navigation branches. A current page link MUST expose its active state.
  The shell SHOULD own the page heading and action area. A mobile drawer MUST
  move focus into navigation, keep the background inert, and return focus to
  its trigger on close. Escape MUST close the currently active layer first.
- Setup MUST build from its own entry and preserve its operator authorization
  and pre-database boot path. System Updates MUST describe available inventory
  accurately. Dashboard MAY provide links and orientation.

## Tables, forms, and actions

- Lists MUST key rows by stable resource identifiers and use the normalized
  server page and size. Current size options are 10, 25, and 50. Loading,
  empty, error, and populated states MUST be distinguishable. Persisted
  visibility MUST remain scoped to the user and table.
- Forms MUST associate labels and server validation messages with controls,
  expose invalid state, and guide focus to the relevant error. Tabs MUST
  retain valid control and panel relationships. An applicable dirty form MUST
  warn before losing changes. A failed or conflicting write MUST retain the
  draft until the user chooses to discard it.
- Mutations MUST prevent duplicate submission and require explicit confirmation
  for destructive actions. Command menus and groups of checkbox controls MUST
  use their corresponding keyboard and accessibility semantics. Dialogs MUST
  open with an appropriate focus target and restore focus on dismissal.
- Interfaces MUST reflow at 320 CSS pixels. Large tables MAY scroll within
  their own region. Verification SHOULD include populated tables, translated
  labels, keyboard navigation, and light, dark, and system themes.

## HTTP, authorization, and concurrency

- Preserve HTML and JSON GET routes and same-origin form POST with CSRF.
  The server MUST enforce admin.access and the operation permission.
  The operation MUST retain applicable object policies and Auth transaction
  invariants. UI capabilities are for presentation.
- A JSON error SHOULD include message and MAY add a stable code. Existing
  exception responses MAY carry the code in X-Annabel-Error-Code.
  Validation errors use 422 with errors[field][]. Clients MUST handle 401
  (authenticate), 403 (forbidden or recent confirmation), 404 (resource
  unavailable), 409 (read the machine code), 419 (recover session/CSRF),
  429 (respect Retry-After), and 503 (temporary or operator action).
- Clients MUST ignore late responses for superseded reads and MUST NOT
  automatically repeat a mutation with an unknown result.
- Users and Roles MUST use access_revision. Pages and Settings MUST return
  revision on reads and successful writes and compare it atomically on
  updates and applicable deletions. The revision_conflict code identifies
  stale data. A reload replaces a draft only with user consent.

## Language and CodeMonster UI

- EN and RU are supported interface locales with EN as the fallback.
  Admin account preference takes precedence over the deployment default.
  Setup resolves its own choice before connecting to the database. Site
  locale is a separate setting. The shell MUST set document language.
- Use stable message keys, preserve machine codes, and retain user-authored
  content. Render dates and numbers with explicit locale formatting, and keep
  API and persistence timestamps in ISO/UTC semantics. The timezone policy is
  browser local time for presentation and input, independent of language.
- Use public CodeMonster UI exports and semantic tokens. CMS wrappers MAY
  adapt domain behavior or bridge a documented public-contract gap.
  The CMS shell owns branded slots, permission-filtered navigation, and the
  persisted sidebar layout. `CmThemeProvider` uses the existing
  `annabel-admin-theme` preference. Dropdown, disclosure, dialog, tabs, and
  most form controls use published UI primitives.

The current adapters cover these public API gaps in CodeMonster UI 2.0.2:

| Contract | CMS adapter | Minimal upstream change to evaluate separately |
| --- | --- | --- |
| One navigation tree across a persistent desktop sidebar and a mobile drawer | `AppAdminLayout` owns the responsive sidebar, focus boundary, and inert background. `AppNavMenu` keeps the active branch open and connects its disclosure button to the controlled list. | Add deterministic branch IDs and `aria-controls` to `CmNavMenu`. Expose a drawer initial-focus target and a supported shared persistent-sidebar mode before replacing the layout. |
| Keyboard access to a table whose rows contain no focusable controls | `AppDataTable` uses the public `CmTable` root as the named scroll region. It also owns server pagination and stored column visibility. | Expose a focusable, nameable scroll region directly on `CmTable`. |
| Return focus from a dialog launched by a command menu | `AppConfirmDialog` keeps the command menu's trigger as its explicit return target. | Allow `CmDialog` to receive a return-focus element for cases where the original menu item is removed. |

Admin and Setup shells carry boot data in an inert JSON element and load the
matching external Vite entry. Their HTML is private and must not be stored.
An unavailable lazy screen offers an explicit reload. An old tab may retain
its original assets within the deployment's retention window. A retained
bundle does not guarantee compatibility with changed HTTP behavior.

## Conformance

- Pages demonstrates a built-in list, form, per-object policy, and revision.
- Users and Roles demonstrate permission-aware actions, Auth conflicts, and
  assignment controls. Account Email demonstrates transaction-bound workflows.
- Setup demonstrates an independent build, operator-gated steps, locale
  resolution before database access, and machine-coded failures.

Acceptance MUST record both reproducible frontend builds and their manifests,
Linux MySQL/HTTPS evidence, supported upgrade and restore evidence, and the
browser and accessibility results against the examples above. Record
unexecuted scenarios explicitly. The boot JSON, feature descriptors,
navigation metadata, layout slots, DOM/CSS selectors, and preference schema
are internal implementation contracts. External module UI contracts belong
to the future Module Standard.

### Local conformance record

- On 29 November 2026, Node 24.19.0 and npm 11.17.0 reproduced both
  manifest and bundle trees byte for byte. Two independently installed
  production distributions matched. Clean Web and CLI Setup passed.
- The accepted local production candidate,
  `annabel-cms-stage3-candidate.tar.gz`, has SHA-256
  `7094d90352e257dfcec16927b595b39ac19fc98c28863eb57ab41b535d010b83`.
- PHP 8.5.13, Linux AArch64 PHP-FPM, MySQL 8.4.13/InnoDB, HTTPS, and
  certificate-verified TLS SMTP passed the local acceptance profile. CMS
  PHPUnit passed 95 tests and 759 assertions. HTTP checks exercised CRUD,
  permission boundaries, revision conflicts, and the account lifecycle.
- Chromium 159, Firefox 159, and Playwright WebKit 27.2 each passed 240
  authenticated screen checks at 1280, 768, 390, and 320 CSS pixels in
  English and Russian with light, dark, and system themes. Each engine
  also checked 40 guest Auth routes and eight pre-database Setup views.
  Chromium exercised keyboard focus, disclosure, table scrolling,
  stale drafts, failure recovery, and expired authentication. Its 28
  axe-core WCAG A/AA checks passed across light and dark views.
- The accepted S1–S6 release and the supported upgrade chain from
  `cms/v1.1.0` preserved data, migration history, and administrator sign-in.
  The original release booted and accepted the original administrator
  against its backup restored on a separate MySQL instance.
- **NOT TESTED** on native Safari, VoiceOver, and NVDA. For manual
  assistive-technology verification, announce the current Admin link,
  open and dismiss the mobile drawer and the Account Menu password
  confirmation, verify focus returns to each trigger, submit a form
  with an invalid field, and inspect the announcement of the associated
  error and the named scroller on the populated Modules page.
  Each production host requires separate deployment qualification.
