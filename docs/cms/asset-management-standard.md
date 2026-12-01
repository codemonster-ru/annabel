# ANN-003 Asset Management Standard

Status: Accepted for the qualified local profile on 2026-11-30. See the
[local conformance record](asset-management-acceptance.md).

## Ownership and identity

- Producers MUST deliver prebuilt files from a trusted release or an exact admitted artifact. The publisher MUST verify owner identity, artifact digest, file SHA-256, MIME, and the declared file graph.
- Entry IDs MUST have the form `owner-namespace:local-name`. Each segment MUST match `[a-z][a-z0-9]*(?:-[a-z0-9]+)*`. An ID is at most 128 bytes. Core reserves `core/`, `system/`, and `ui/`. Optional modules use `module/<normalized-id>`. Definitions MUST be unique, including identical duplicates.
- A file path MUST be relative to its producer root and contain only ASCII letters, digits, underscores, periods, hyphens, and slash separators. Components MUST start with a letter or digit. Publishers MUST reject dot segments, case collisions, links, special files, and ambiguous or external URLs.
- Metadata MUST carry exact owner and artifact identity, version, scope, kind, path, MIME, SHA-256, and ordered required dependency IDs. A public URL MUST derive from the verified filename, publication namespace, and generation. File inventory entries MAY exist without an HTML entry. Manifest limits and schema revisions belong to the implementation and MUST be enforced before reading declarations.

## Request resolution

- Supported scopes are Public, Admin, and Setup. Scope governs inclusion in HTML. Server authorization applies independently.
- Setup MUST use a release-controlled slice before any optional lookup. Public and Admin MUST honor the successful admission snapshot. Optional assets are Public-only in this version.
- Each response MUST pin one generation and exact owners. The collector MUST deduplicate repeated requirements, reject late requirements, and freeze before response bytes are sent. Dependency order MUST preserve the declared stylesheet order. Cycles, missing dependencies, incompatible scopes, owner eligibility and UI cohort mismatches MUST fail closed.
- Trusted routes, controllers, views and Razor components MAY request IDs. Razor body requirements MUST be collected once, before layout head or an explicit freeze. Lazy content after freeze MUST declare required assets earlier.
- The renderer MUST escape typed tags and support only its kind-specific attributes. JavaScript MUST be external. Classic scripts SHOULD defer. Async requires independent execution. Producer ESM imports express evaluation dependencies. Preload and modulepreload MAY be explicitly requested. Applicable script and stylesheet entries MUST carry SRI.

The [ANN-005 candidate](component-standard.md) uses the same Public
collector and freezes one plan from component and theme requirements.
Use existing shared, core and S3 owner namespaces. Static Content Preview
uses its own fixed typography and no Public bundle.

## Publication and conformance

- A generation MUST include exact schema and policy versions, catalogue digest, immutable owner/file records and scope slices. The publisher MUST stage outside HTTP, validate the full inventory, and atomically publish the complete directory. HTTP MUST serve the exact named generation under `/_assets/<generation>/` with approved MIME, `nosniff` and a static 404.
- Activation MUST verify HTTP against exact bytes. Deployment MUST switch the matching release, generation, admission, database and private state during maintenance and restart PHP-FPM with fresh private executable caches. An unavailable required generation MUST return a controlled failure.
- The default profile retains previous generations for 30 days, keeps at least two, supports a 30-day rollback and a 7-day live tab. Retention MUST cover the maximum applicable HTML TTL, stale period, rollback and live-tab window. Public HTML SHOULD avoid shared caching by default. Admin and Setup MUST use private, no-store.
- Reuse of a generation ID MUST preserve bytes. Retirement MUST be explicit, refuse active or required rollback generations and check archive recoverability. Emergency withdrawal MUST be explicit and may break already issued HTML. Rollback MUST restore the matching complete release and state.
- Runtime MUST avoid network lookup and MUST NOT rehash frontend bodies in normal HTML requests. Publication MUST expose operator-safe diagnostics and a verification path. Public errors MUST omit private paths and sensitive metadata.
- Changes to the catalogue schema or validation policy MUST carry an explicit version. Producers and consumers MUST declare exact compatibility where required. An incompatible version or owner MUST fail before asset tags are sent.
- Conformance requires the reference Public and Vanilla pages, Admin, Setup, admitted and disabled module behavior, dependency errors, byte corruption, generation switch, stale HTML and rollback on the recorded platform. Production host qualification is separate.

The draft [ANN-004](theme-standard.md) uses optional Public
\`theme/vendor/name\` owners. Policy 2 binds a protected theme index to the
generation digest and checks exact owner eligibility. Policy 1 generations
remain available for their retained Stage 5 releases.

## Performance qualification

- Qualification MUST record warm requests, replacement workers with a populated shared OPcache, and a full FPM restart separately. Record fresh deployment caches and a dropped guest page cache as distinct conditions.
- Qualification MUST use comparable artifact and process configurations. Record archive member times and OPcache eligibility with the measurements.
- The maintenance readiness smoke MUST verify the pinned generation before ingress reopens. Use credential-free GETs and retain the existing Setup authorization boundary. Measure readiness separately from full cold FPM, publication, activation and process restart.
- A normal HTML response MUST read at most one prepared metadata slice for its scope and MUST NOT read JavaScript, CSS or font bodies for asset validation. An ordinary Public Page MUST load zero bytes of Vanilla JavaScript.

The following p95 budgets apply to the qualified Stage 5 local profile. HTTP
triplets are Public / Admin / Setup. Qualify a commercial host separately.

| Phase | Resolver | HTTP |
| --- | ---: | --- |
| Normal warm requests | ≤ 0.25 ms | Regression ≤ max(1 ms, 5%) against a comparable warm baseline. |
| New worker with populated shared OPcache | ≤ 0.25 ms | ≤ 7 / 6 / 5 ms |
| Fully cold FPM and OPcache | ≤ 1.00 ms | ≤ 40 / 42 / 36 ms |
| After deployment readiness smoke | — | ≤ 5 / 4 / 3 ms |
| Readiness smoke sequence | — | ≤ 150 ms after FPM is listening. |

The owner approved the following Stage 6 limits for the qualified local
profile on 2026-11-30. Each resolver limit applies to all three surfaces.

| Phase | Resolver p95 | HTTP p95 |
| --- | ---: | --- |
| Normal warm requests | ≤ 0.25 ms | Public and Admin regression ≤ max(1.50 ms, 5%). Setup regression ≤ max(1.00 ms, 5%). Compare each surface with the paired Stage 5 baseline. |
| New worker with populated shared OPcache | ≤ 0.40 ms | ≤ 8.00 / 7.50 / 5.00 ms |
| Fully cold FPM and OPcache | ≤ 1.75 ms | ≤ 43 / 42 / 36 ms |
| After deployment readiness smoke | — | ≤ 7 / 5 / 4 ms |
| Readiness smoke sequence | — | ≤ 150 ms after FPM is listening. |

The [Stage 6 acceptance record](theme-acceptance.md#final-owner-decision-and-evaluation)
records the original and final budgets, the evidence and the historical
failures. The metadata, SQL, integrity, static resource and JavaScript
boundaries continue to apply.

Record guest page-cache cold measurements separately. The [paired
qualification](asset-management-acceptance.md#budget-decision) retains the
historical cold failures and the owner's budget decision.

## Reference consumers

The [Pages controller](../../applications/annabel-cms/app/Modules/Pages/Controllers/PageController.php)
and [Razor layout](../../applications/annabel-cms/app/Modules/Pages/views/layout.razor.php)
collect `core/pages:styles` and `core/pages:icon` before freezing the Public
plan. The [reference admitted module](../../applications/annabel-cms/tests/fixtures/modules/demo/src/Screen.php)
requests `module/example/demo:script` and selects the forms Runtime with
`core/pages:forms`. Its [manifest](../../applications/annabel-cms/tests/fixtures/modules/demo/assets/manifest.json)
declares the exact shared stylesheet dependency and verifies its cohort.

With an installed CMS and a prepared local asset store, run these commands
from the release root to publish and verify the built-in consumer graph.
The [deployment procedure](installation.md#publish-activate-and-retain-asset-generations)
shows store permissions and HTTPS activation.

```sh
generation=$(php bin/assets publish "$CMS_ASSET_STORE")
php bin/assets check "$CMS_ASSET_STORE" "$generation"
```

Asset ID semantics, scope, exact versions, collection, freeze and verified
publication are the internal contracts for consumers. PHP class names,
catalogue encoding, directory organisation and the Vite adapter are CMS
implementation details.
