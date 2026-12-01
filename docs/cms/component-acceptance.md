# Stage 7 component acceptance

**Status: CLOSED for the qualified local profile. ANN-005 is Accepted.**
D4 and D5 are closed for the same profile. Production hosting and
commercial qualification remain separate.

## Candidate and contract

The branch starts at canonical Stage 6 merge
`7c07299a010b98d46151f83722068a015fe349e2`. The published Razor integration
was updated against canonical main `515545973b335e0839f4e7b871c0f59cb1e3173a`.
The retained Stage 6 archive is
`480473ca294b42977da389f3bb5f7ede6e324a815055ca018d324580d38b24ad`.
The candidate locks published Razor 2.3.0 at
`06f00f294e275f6a25f00d7d190b40442937cbcf` for source and dist. The other
45 production packages and npm lock retain their previous entries. The
profile uses Framework 1.17.1, View 2.3.1 and UI Razor 2.0.0.

The accepted production runtime archive is
`365fdbf1c140c80382ab703e20f1f4f4ae8ab92f175d35452bc59751c26c08ee`.
The production Composer lock SHA-256 is
`60eb011613f520ccfcb1a7d2ece4ad39cf0fa2f57e6590768dc38b1c576b10f8`.
The closure archives refresh the packaged documentation. Reuse this
qualification for those archives after verifying the runtime payload,
dependencies, production configuration and asset generation are identical.

## Scenario evidence

PASS applies to the named checks only. PARTIAL identifies checked portions.
NOT TESTED requires a future evidence run. A unit or fixture proof is not
used as evidence of production topology.

| # | Scenario | Status and evidence |
| --- | --- | --- |
| 1 | Fresh Web and CLI Setup | PASS for fresh CLI and Web HTTPS initialization in separate InnoDB schemas. Eight EN/RU pre-authority HTTPS GETs made zero database connections. The installed Web Setup endpoint was closed. |
| 2 | Legacy plain-text Page | PASS on the published Razor 2.2.0 candidate. Explicit HTTPS conversion preserved CR, LF, CRLF, tabs and spaces. A separate unchanged legacy Page served more than 1 MiB over HTTPS. |
| 3 | Structured Page | PASS for populated and empty saved Pages through HTTPS. |
| 4 | Multiple component types | PASS for eight types through one System Page. |
| 5 | Multiple instances of the same type | PASS for two FAQ instances with identical question text, distinct DOM IDs and one shared Runtime graph in three engines. |
| 6 | Stable order | PASS for keyboard reorder, draft Preview and the ordered document read after an InnoDB save. |
| 7 | Add, edit, remove, reorder | PASS for the automated persisted editor cases in Chromium, Firefox, and Playwright WebKit. Nested Features order, duplicate UUID, live announcement, focus, Rich Text AST, save/reload and Public SSR passed. The invalid save focused the field and preserved the revision. Manual assistive-technology evidence remains open. |
| 8 | Duplicate instance | PASS. A real HTTPS editor save preserved the original UUID and persisted a separate UUID for the duplicate. |
| 9 | Schema and transport | PASS for the combined boundary cases. A valid 128-block document of exactly 256 KiB and a request of exactly 512 KiB succeeded through HTTPS. The one-byte and one-block overflow cases returned 422 or 413 and preserved the revision. JSON duplicate checks remain effective for long and escaped strings. |
| 10 | Concurrent editing | PASS for the verified InnoDB commit orders. Two live HTTPS actors covered permission revocation, Page owner change, and update/delete in both orders. The losing write was refused, and revision, owner and bytes matched the winner. |
| 11 | Theme switching | PASS for tested compatibility. System and Fieldnotes rendered structured FAQ. Legacy Minimal served the saved projection at the same URL. Returning to System restored structured SSR. |
| 12 | Shared assets | PASS for scoped static delivery and the tested catalogues, one Runtime for repeated FAQ, missing or corrupt readiness and the operator retention, restore and withdrawal rehearsal. A live old Chromium tab loaded all eight lazy entries across the generation cutover; 24 JS/CSS files retained their bytes and a stale authenticated mutation returned 409. |
| 13 | No-JS and enhancement | PASS for native content with JavaScript disabled or blocked, Runtime stop/restart, and fallback after injected partial initialization failure in three engines. A separate Chromium history traversal preserved the document identity and fired `pageshow.persisted === true`. Firefox and Playwright WebKit exercised ordinary Back. |
| 14 | Localization | PASS for the local locale cases. Public and the separate interactive Theme Preview origin passed EN/RU. Prior browser runs cover localized Admin and static Content Preview. |
| 15 | Content Preview | PASS for the tested isolation and authority gates. A queued Content Preview POST lost access after revocation while it waited for the session lock. The response contained no draft and the Page revision was unchanged. Output boundary, CSRF, Origin, stale revision, GET, and opaque iframe behaviour remain verified. |
| 16 | Unknown component | PASS on the published Razor 2.2.0 candidate. HTTPS returned controlled 503. An operator restore recovered the original document, revision, projection and rendered Page. |
| 17 | Invalid persisted data | PASS. HTTPS rejected malformed JSON, unknown fields, unsupported instance schema, canonical drift and projection drift. Exact preimage restores returned the original HTML. |
| 18 | Missing artifact or asset | PASS for the demonstrated local faults. Corrupt Public catalogue, theme registry and component registry, missing or writable readiness, a valid catalogue missing one required entry and an unavailable theme template failed closed and recovered. Other operator and worker boundaries are tracked in the full matrix. |
| 19 | Renderer failure and D5 | PASS on the published Razor 2.3.0 candidate for Public and Preview output boundaries, intermediate and aggregate limits, nested UI Razor failures, private D5 and response recovery. |
| 20 | Supported upgrades | PASS from the exact Stage 6 archive through additive DDL, preserved journal, Page bytes, metadata and HTTPS. The retained cms/v1.1.0 fixture passed migration, seed, legacy adoption, journal and data preservation, superadmin sign-in and HTTPS with Stage 7. |
| 21 | Rollback after live writes | PASS for HTTPS and actual read-only recovery after live writes. Active, future, expired and inactive Page visibility matched on Stage 6 and the restored Stage 7. The effective Stage 6 identity denied INSERT, UPDATE and DELETE, Admin returned 503, and all Page hashes and revisions matched. |
| 22 | Independent reference | PASS for compatible S3 deployment, concurrent disable/uninstall refusal, emergency quarantine and exact rendered recovery. An interrupted schema migration left durable preimages. Repeating apply and restore preserved the expected Page revisions and projection. |
| 23 | Scope and security regressions | PASS for the qualified local profile. PHPStan, 131 PHPUnit tests and 915 assertions, local authorization, concurrency and the operator/FPM boundary passed. Manual accessibility and commercial deployment require separate qualification. |
| 24 | Performance | Accepted for the qualified local profile. The source-read, resolver and Theme context gates passed. The owner accepted final Typical p95 of 5.703 ms and allowed the 0.039 ms Admin warm excess for the exact accepted runtime. The original Typical and Admin FAIL results are retained. |
| 25 | Production packaging | PASS for the reproducible local production assembly. Two independent builds use the unchanged published locks and deterministic mtime. The final archive and byte delta are recorded in the acceptance report. |

## Performance gates

Preserve the published [Stage 6 budgets](theme-acceptance.md#final-owner-decision-and-evaluation)
for the existing routes. The owner approved these absolute targets for the
structured fixtures. An unexplained comparable regression above max(2 ms,
10%) requires investigation alongside the absolute results.

| Fixture | Warm p50/p95 ms | Replacement p95 | Fully cold p95 | Post-readiness p95 | Parse/plan/SSR p95 | Max fixture HTML |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Empty | 6/9 | 12 | 55 | 10 | 2 | 32 KiB |
| Simple, 1–3 | 8/12 | 16 | 65 | 13 | 4 | 64 KiB |
| Typical, 10–20 | 12/20 | 26 | 85 | 21 | 10 | 192 KiB |
| Complex, 50 | 24/40 | 50 | 120 | 42 | 25 | 512 KiB |
| Stress, 100–128 | 45/75 | 95 | 180 | 80 | 50 | 1 MiB |

Additional peak PHP memory is limited to 16 MiB for Typical and 32 MiB
for Stress. Non-interactive Vanilla transfer is zero. The FAQ incremental
JS budget is 64 KiB gzip and the component CSS delta is 8 KiB gzip.
Base readiness is at most 150 ms and the structured sequence is at most
300 ms. Confirm +0 SQL versus the matched legacy Page, one scoped asset
catalogue read, at most one additional prepared registry read, zero PHP
runtime JS/CSS/font body reads and integrity work proportional to distinct
template files. Collect raw samples, at least three runs, warm n≥200 per
route, replacement/cold n≥40 where possible, actual OPcache metrics,
memory and network bytes. The exact candidate's measurements and remaining
checks are recorded in the Razor 2.3.0 integration evidence.

### Razor 2.3.0 filesystem measurement

Source reads and hashes (including admission) fell from 31 to 13 on
Typical, 65 to 13 on Complex, and 143 to 13 on Stress. The number of
compiled marker reads and warm compiled PHP executions remained 22, 56,
and 134 respectively. The three profiles use the same 13 distinct sources.
Independent CMS module verification during bootstrap still reads admitted
artifact files, including templates in those artifacts. Those reads are
outside the render scope and do not multiply with component instances.
All ten response fixtures matched the Razor 2.2.0 baseline byte for byte.

### Baseline performance with Razor 2.2.0

Linux PHP-FPM 8.5.13 and MySQL 8.4.13/InnoDB served the candidate over
reused TLS. Warm ranges use three series of 200 responses per route. Each
other HTTP series uses 40 responses per route. Phase timing uses a separate
FPM probe against the exact installed parser, renderer and asset collector.

| Profile | Blocks | Warm p50/p95 ranges, ms | Replacement p95 | Fully cold p95 | Post-readiness p95 | Parse/plan/SSR p95 | HTML bytes |
| --- | ---: | --- | ---: | ---: | ---: | ---: | ---: |
| Empty | 0 | 3.92–3.95 / 4.17–4.28 | 7.05 | 42.54 | 5.40 | 0.02 | 1,684 |
| Simple | 3 | 4.31–4.39 / 4.75–5.02 | 7.24 | 43.06 | 5.26 | 0.40 | 2,405 |
| Typical | 16 | 5.13–5.16 / 5.49–5.79 | 8.10 | 44.40 | 6.28 | 1.26 | 5,272 |
| Complex | 50 | 6.63–6.71 / 7.20–7.29 | 10.24 | 45.46 | 7.89 | 2.81 | 12,276 |
| Stress | 128 | 10.01–10.38 / 10.99–12.35 | 13.79 | 49.39 | 12.13 | 6.33 | 28,949 |

Base and structured readiness p95 were 79.77 ms and 15.87 ms. Typical and
Stress added under 0.15 MiB and 0.55 MiB of peak PHP memory respectively.
The five profiles added zero SQL
queries versus legacy in 20-request series. Linux inotify saw one scoped
asset catalogue, one component registry on structured Pages, and zero
static JS, CSS and font opens during HTML requests. One repeated template
opened 3, 8 and 19 times in Typical, Complex and Stress respectively.
The CMS locator memoizes admission verification in the request. Razor
`Compiler::compile()` reopens the file and hashes its source for the cache
signature on every render. This older baseline exceeded the distinct-file budget.
The non-interactive corpus transferred zero JavaScript and the component
CSS added 305 gzip bytes.

## Local closure evidence

On the accepted Linux, PHP-FPM, MySQL/InnoDB and HTTPS deployment, the
operator ran as UID 10001. The FPM worker ran as UID/GID 33:33 with zero
effective capabilities. The worker could write to its 12 private runtime
directories across the installed and Setup deployments. Effective write
access was denied across 5,204 protected nodes in the deployed release
trees and active asset generation. The check covered the parent directories,
admissions, registries and generation metadata. All 24 private HTTPS
probes were denied. Public, Admin and Setup returned 200 with the pinned
generation. The operator could create and remove test files in the release
and asset staging directories.

The resolver timings use the Stage 6 probe around catalogue loading and
asset plan construction. Replacement samples used new workers with a warm
shared OPcache. Cold samples used a new FPM master with an empty OPcache.
Values are nearest-rank p95 in milliseconds. Resolver sample counts are
per surface.

| Instrumented phase | Public | Admin | Setup | Samples | Limit |
| --- | ---: | ---: | ---: | ---: | ---: |
| Warm resolver | 0.151 | 0.065 | 0.052 | 100 | 0.250 |
| Replacement-worker resolver | 0.261 | 0.230 | 0.199 | 64 | 0.400 |
| Fully cold resolver | 1.420 | 1.478 | 1.515 | 24 | 1.750 |
| Warm Theme context, SQL and lookup | 0.341 | — | — | 160 | 0.500 |

The intermediate Typical warm p95 was 38.496 ms against 20 ms and remains
FAIL. The owner accepted the final Typical p95 of 5.703 ms. The full final
Admin warm series remains FAIL at +1.539 ms against +1.500 ms. The additional
paired Admin result was +0.992 ms. The owner exception covers the 0.039 ms
excess only for the accepted runtime identified above and a verified
documentation-only repack. The causes of the tail delays remain unknown.
The general budgets remain in force.

## Accessibility and commercial qualification

Retain the EN/RU, light/dark/system, 320 CSS pixel, 200% text zoom, contrast,
keyboard, focus, editing, async error and no-JS matrix. Test Chromium,
Firefox and Playwright WebKit. Record manual Safari, VoiceOver, NVDA and
Windows Contrast evidence separately as available. There is no claim of
full WCAG 2.2 AA conformance.

The expanded Page editor passed the 320 CSS pixel and doubled CSS text
checks in Chromium, Firefox, and Playwright WebKit in EN and RU. Keyboard
editing, paste, list links, reordering, and draft Preview were exercised.
The test toggled light, dark, and system, and sampled heading contrast on
the published-dependency candidate. A later exact asset generation also
passed simultaneous 320 CSS pixel and 200% root text reflow in all three
engines for the complex editor and EN/RU Setup. Chromium restored the
same document through BFCache with `pageshow.persisted === true`. Manual
assistive-technology coverage remains NOT TESTED. Manual Safari, VoiceOver,
NVDA and Windows Contrast are required in the expanded accessibility
profile before commercial release.

Published Razor 2.3.0 bounds template, section and slot captures and reports
the first rejected write. CMS applies a 1 MiB cap to the full response and
reserves the Preview shell before composing blocks. The per-render capture
and aggregate limits are 1 MiB and 8 MiB respectively. Temporary PHP
allocations and execution time are outside the output contract.

The supported upgrade evidence, migration interruption and independent
Stage 6 read-only rollback after live writes are retained. Additional host
profiles, production ingress and external mail remain in commercial
deployment qualification.
