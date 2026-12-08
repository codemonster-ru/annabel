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
- Runtime MUST avoid network lookup and MUST NOT rehash frontend bodies in normal HTML requests, subject to the [Stage 10 S3 source tree exception](#stage-10-s3-source-tree-exception). Publication MUST expose operator-safe diagnostics and a verification path. Public errors MUST omit private paths and sensitive metadata.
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
- A normal HTML response MUST read at most one prepared metadata slice for its scope and MUST NOT read JavaScript, CSS or font bodies for asset validation. The separate [S3 source tree exception](#stage-10-s3-source-tree-exception) applies exclusively to S3 artifact integrity. An ordinary Public Page MUST load zero bytes of Vanilla JavaScript.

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

### Performance qualification method

Qualification MUST cover the applicable modes for normal warm runtime,
worker startup and fully cold FPM, deployment readiness, extension capacity,
and resource guarantees. Each mode MUST use the published absolute budgets,
comparative guards, and integrity guarantees within their original workloads
and profiles. Maintenance readiness MUST verify the pinned generation before
ingress reopens and respect Setup authority. The smoke duration and the
first request after it MUST be measured separately from restarts,
publication, activation, and other lifecycle phases.

Before measurement, the protocol MUST specify the exact artifacts and
deployment pins, workload and session state, environment and background
load, initial FPM and cache state, timer boundaries, run order, sample sizes,
and validity criteria. Each series MUST retain raw observations, environment
snapshots, and a record of deviations. The p95 MUST use nearest rank, the observation at rank ⌈0.95 × n⌉ in the
sorted sample. All valid successful observations are included. An incomplete applicable series MUST be
marked INCOMPLETE.

For each row, the report MUST state the absolute result, inter-version
delta and applicable comparative guard result, within-version capacity
result, whether the absolute failure is shared with the baseline, the scope
of comparability, and the confirmed cause or UNRESOLVED. An absolute PASS
requires a value within the limit. A comparable delta gives the measured
direction and is checked against the comparative guard where a rule
applies. When the candidate exceeds its absolute limit, its FAIL stands
regardless of the baseline result or direction of the delta. An incomparable pair
MUST be marked INCOMPARABLE with the reason, and any valid standalone
absolute assessment MUST be retained.

Applicable mandatory budgets and integrity guarantees MUST be verified at
acceptance of each stage. Where the applicable policy permits an
exception, the owner MUST explicitly approve ACCEPTED WITH OWNER EXCEPTION
for the listed rows, exact runtime, deployment pins, environment, and
workload. The original results, the causes or UNRESOLVED status, and the
scope of the exception MUST be retained. Any other artifact, stage, or commercial
deployment requires its own basis for acceptance.

A change to a normative budget or an approved reference profile MUST have
a separate owner decision stating its scope. A newly approved reference
environment applies within the scope of that approval. Historical profiles,
results, and exceptions retain their original scope. Artifact identity and
integrity, Setup isolation, and authority checks MUST be verified in their
applicable scope independently of the performance verdict.

### Stage 10 S3 source tree exception

The owner approved this conditional exception on 2026-12-08. For the
qualified Stage 10 W9 installation, PHP-FPM MAY read source ESM and CSS
bodies once as part of the full SHA-256 verification of the exact
admitted [ANN-006](module-standard.md) source tree before loading optional
PHP. The operator owns the admitted trees and immutable asset generations.
PHP-FPM MUST mount both read-only. Nginx serves the published bodies from
the exact generation, with the existing MIME, integrity and static 404
requirements. PHP-FPM MUST NOT open, read or map published bodies.

The original qualified pins cover CMS archive SHA-256
`1aea1f422b608dc08a17eee2af5f2b6d38710a172e1f9b75cee87a050e9cd3b4`,
generation `86804f7521e0fa04080e0e57da0e7f8691889b5fc39802de9b05f187232f6ce4`,
and the 15 active pins recorded by W9 in geometry receipt SHA-256
`c87bee4c7ee03cfa352b0544d574cc9cb1c34c33f4755b4576a4cf79e80033e5`.
The isolated runtime uses Linux ARM64, PHP-FPM 8.5.13, MySQL 8.4.9 and
Nginx 1.28.3. The measured HTML routes are Public `/` and authenticated
`/admin/settings/general`. The bound on source bytes is the sum of the
pinned tree payloads. Ten boundary trees each have 16 MiB, 512 entries
and depth 12. The other five active carriers retain their individual
pins. Work scales with payload bytes, entries and path depth. Memory
remains bounded by the streaming digest and the bounded tree inventory.
A different active set, storage arrangement or artifact requires an
applicability analysis and verification of any changed inputs.

The original source-body I/O result remains FAIL under the original
zero-read rule. The qualified routes read 167,765,160 source bytes each
with one prepared scope slice and zero published body access by PHP-FPM.
Verification of the same source-read exception covers final CMS archive
`65f7abdea36338db63bb1226c0c22e638af2647a182b918c5c59ac264c0ae320`,
generation `6bd9d8c45f98611ad4bfd0779c1482e2be5fc730a04a166bf39605155aabb2af`,
and registry `bc1d6d606216261324e66cb2437e617e8b4ca028b86c455f73c2369544ae7440`.
All 15 active S3 pins and both routes match the original W9 geometry.
On the isolated Linux ARM64 persistent profile, PHP-FPM had read-only
release and asset mounts. Each traced Public and Admin HTML request read
the same bounded source bytes and one prepared scope slice, with zero
open, read or map operations on published bodies. Nginx served the exact
generation with matching SRI and a static 404 for a missing asset. The
changed source fixture was excluded from Runtime until its original bytes
were restored.
The trace summary is pinned by SHA-256
`424aa77bcc8c5162cc3d31b1d6185dfe3370c6a573cc427f3e7e2ca730bc9c16`.

This exception leaves HTTP and resolver timing budgets, Setup isolation
and all other ANN-003 requirements applicable within their own profiles.
The [Stage 10 W9 record](stage-10-engineering-acceptance.ru.md#применимый-остаток-r06)
reports the measured CPU, memory, latency and limits of comparability.

### Stage 10 W9 timing exception

On 2026-12-08 the owner recorded **ACCEPTED WITH OWNER EXCEPTION**
for the 19 absolute p95 failures below in the isolated Stage 10
engineering profile. Each exceeding measurement retains **FAIL**.
The scope is the intersection of the listed phase, route, activation
profile and exact measurement pins.

- CMS source `dbfc63da69839b04293615f63989d39392ee2af3` and archive
  SHA-256 `65f7abdea36338db63bb1226c0c22e638af2647a182b918c5c59ac264c0ae320`.
  Asset generation `6bd9d8c45f98611ad4bfd0779c1482e2be5fc730a04a166bf39605155aabb2af`
  and registry `bc1d6d606216261324e66cb2437e617e8b4ca028b86c455f73c2369544ae7440`.
- Both profiles use the same 18 installed module records and exact
  digests. The SHA-256 of the `A0-final-pins.json` receipt for zero
  active S3 is `6184bcc9e6116f479e5d358382f11ab982338643de60cca3bea868f7f4c1c68d`.
  The SHA-256 of `B15-initial-pins.json` for 15 active S3 is
  `0c20e6a50df60f70a5b1757b484ad8af68560ea1b71f2ec68fec79e838fdc867`.
- One isolated Linux ARM64 installation, local persistent storage,
  CPU set 0–3, PHP-FPM 8.5.13 as UID 33 with two static workers,
  MySQL 8.4.9 and Nginx 1.28.3. OPcache timestamps are off for the
  immutable release. The recorded service images, mounts and phase
  procedure are bound by the HTTP protocol manifest SHA-256
  `bf75343c2cc10add206ade02366f8d1e6e7f156531a9b30d4bc545bc4d8748ad`.
- Public `/` and `/admin/login` are anonymous. Admin
  `/admin/settings/general` uses the recorded S1 session. HTTP time is
  the full response over verified loopback TLS after the handshake.
  Full FPM cold retains Razor and the guest page cache. The post-readiness
  phase starts with a fresh private Razor cache. The timed smoke uses
  credential-free Public and Admin login, one exact SRI resource per
  route and the closed Setup response (404).

| Phase | Route | Limit (ms) | A0 p95 (ms) and result | B15 p95 (ms) and result |
| --- | --- | ---: | ---: | ---: |
| Replacement worker with shared OPcache | `/` | 8 | 18.890250 **FAIL** | 141.606750 **FAIL** |
| Replacement worker with shared OPcache | `/admin/login` | 7.5 | 10.815000 **FAIL** | 11.313334 **FAIL** |
| Replacement worker with shared OPcache | `/admin/settings/general` | 7.5 | 12.559583 **FAIL** | 136.982166 **FAIL** |
| Fully cold FPM | `/` | 43 | 53.566416 **FAIL** | 187.112334 **FAIL** |
| Fully cold FPM | `/admin/login` | 42 | 50.011542 **FAIL** | 51.627417 **FAIL** |
| Fully cold FPM | `/admin/settings/general` | 42 | 73.558333 **FAIL** | 199.862208 **FAIL** |
| First request after readiness | `/` | 7 | 18.679458 **FAIL** | 145.182125 **FAIL** |
| First request after readiness | `/admin/login` | 5 | 26.881209 **FAIL** | 12.480875 **FAIL** |
| First request after readiness | `/admin/settings/general` | 5 | 14.877333 **FAIL** | 147.721625 **FAIL** |
| Readiness smoke sequence | Recorded credential-free sequence | 150 | 96.990750 **PASS** | 301.422375 **FAIL** |

The final W9 evidence manifest SHA-256 is
`854b8a1d74d7707162804028e95e98d10b6847df69713b084b8cfc46af1be197`.
The machine comparison SHA-256 is
`2b9a5a114a706aefd900ef28aad31d765fbf617e9daa0fe63a0d6e5629f20378`.
The 3 of 3 like-workload warm comparisons and 12 of 12 resolver rows
passed their existing limits. The within-version capacity deltas and
the historical qualification results retain their recorded scope.
Relative budgets, resolver and regression checks, SHA-256, signatures,
integrity, authority and writer-fence requirements remain in force.
Changed inputs require applicable requalification. Extending an exception
to other rows, artifacts or profiles requires a separate owner decision.
[Engineering record](stage-10-engineering-acceptance.ru.md#проверка-w9-на-итоговой-сборке)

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
