# Stage 6 theme acceptance

**Stage 6 is CLOSED for the qualified local profile on 2026-11-30.**
ANN-004 is Accepted. D4 and D5 are closed. Commercial qualification is
tracked separately.

## Release identity

The CMS worktree is based on canonical Annabel `2fbb21c6ba83825e935b92469a30b012bb20d7f6`.
Production requires Razor `^2.1.1` and locks published `v2.1.1` at
`a7ef4a8cb7cbdf9963b18a3ce2f2796b03129304` for both source and dist. The other
45 production lock entries are unchanged. CMS uses View `v2.3.1` and UI
Razor `v2.0.0`. The Razor lowest profile retains View 2.0 for components and
standalone compilation. RazorEngine requires View 2.1 or later.

Independent frontend builds and Composer dist installs produced matching
production archives. The production candidate accepted for runtime
qualification has SHA-256
`9882d5f9b642fb491dfc043550b68abf8763797174547fa7c2f612e031c327d3`.
Compared with the full runtime test archive `87106b1bae19e82b906d3e3a9a1353add66cfc2aa5622bab35f185346cc01916`,
only the shipped `ANN-004.md` changed. All other members and the normalized
ownership, permissions and nonzero timestamp matched. Fresh final A
extraction served the pinned generation over HTTPS. Final B bootstrapped
Composer on isolated Linux PHP without network, Node.js or development
dependencies. The distribution contains no private configuration,
installation state, sessions, logs or executable caches.

Two independent final repacks with the owner-approved documentation have
SHA-256 `480473ca294b42977da389f3bb5f7ede6e324a815055ca018d324580d38b24ad`.
They are byte-identical. The four changed archive members are `ANN-004.md`,
`ASSET-MANAGEMENT.md`, `INSTALLATION.md` and `THEME-OPERATIONS.md`. All other
file bodies and all archive member metadata match the runtime qualification
candidate. The production lock and executable payload retain their tested
bytes, so the functional and operational results apply to these repacks.

## D5 Razor source lines

Razor 2.1.0 reported source line 3 after a component and line 4 inside a
component for directives on line 5. Compiler fragments lost their original
source offsets. Razor 2.1.1 carries original spans through component and
slot compilation and retains reliable source information through nested
renders. Razor package acceptance covered PHP 8.2–8.5, the supported View
profiles, Framework and UI Razor consumers, slots, layouts, includes,
cache reuse, exception causes and the cases where only a template boundary
is available.

The CMS operator prepared independent negative theme fixtures. System
reported line 5 after a component, Minimal reported line 5 inside one, and
Fieldnotes reported line 5 inside a nested named slot. Each actual HTTPS
request returned a generic 500 without rendered fragments. Its correlation
reference matched the private FPM event with the theme ID, exact artifact,
entry, resolution boundary, source path and line, and exception origin.
The release's private cache identity includes the Razor reference, release
path, generation, theme digest and component signature. FPM reported
OPcache timestamp validation disabled, the front controller, Composer
loader and CMS bootstrap cached, and two compiled theme templates resident.

## Local runtime and operation checks

Linux AArch64, Nginx 1.30.8, TLS, PHP-FPM 8.5.13 and MySQL 8.4.13/InnoDB
were used. The operator owned the release and assets at UID 10001. PHP
worker UID 33 could read published artifacts and write its private caches.
The worker's operator CLI invocation was rejected.

- Fresh Web and CLI Setup bound System. Eight EN/RU pre-authority GETs
  opened zero MySQL connections. The legacy upgrade traversed the accepted
  S2, S3, S1–S6 and Stage 3–5 artifacts, added exactly the two Stage 6
  migrations, and retained business data, prior migration rows, installed
  state and legacy superadministrator authority.
- Admin HTTPS writes created Pages, changed site settings, added a user
  and role, and assigned a permission and role membership. Switching to
  the exact accepted Stage 5 release served the new Page and the retained
  Stage 6 URL. Business and authority data, migration history and private
  installed state matched their hashes before and after the switch.
  A separate MySQL and FPM instance restored the matching server identity,
  full logical dump and private state. The final archive served the new
  Page from that instance over HTTPS.
- True InnoDB lock waiters exercised activation/activation, save/save,
  save/reset, save/activation, revocation before commit, and readiness
  loss before commit. Exactly one competing mutation committed where
  applicable. An in-flight reader retained the complete earlier tuple.
  A lost response did not duplicate a committed write. Operator maintenance
  fenced a competing activation. Audit failure rolled its mutation back.
- Delegated settings were distinct from activation and Preview authority.
  Anonymous access, missing CSRF, wrong origin and expired prompt
  confirmation failed without changing the selection. Preview used a
  separate TLS origin, private no-store responses, a host-only cookie and
  one-time redemption. Tests covered concurrent redemption, expiry,
  settings revision change, logout, draft and scheduled content, and the
  Standard Profile without Preview. After logout, back navigation and
  reload returned 403 in Chromium, Firefox and Playwright WebKit.
- Chromium, Firefox and Playwright WebKit exercised Public and Preview.
  Admin passed in all three engines in EN and RU at 320, 390, 768 and 1280
  CSS pixels. Tests included keyboard, visible and restored focus, settings,
  metadata, confirmation dialogs, and CSS text sizes doubled on the page
  and in a dialog. System light/dark/system modes, both Fieldnotes palettes,
  Minimal, semantic content, public heading contrast and native controls
  were covered. Separate manual Safari, VoiceOver, NVDA and Windows
  Contrast evidence is outstanding.
- Operational ANN-003 regression covered exact admitted owners,
  dependency rejection and deduplication, scope isolation, SRI/MIME, CSP,
  stale Admin mutations, optional-module disablement and generation A/B
  retention. Old lazy chunks and archived Stage 4 bytes remained reachable.
  Corrupt content revoked readiness, static misses bypassed FPM, and
  retirement/restore/withdrawal used an independent verified archive.
  Fieldnotes 1.0 to 1.1 and back preserved settings and the old asset URL.
  Its selective Vanilla forms Runtime preserved native no-JS behavior.
  Linux captured 24 request traces. Each opened one scope catalogue, with
  a separate theme registry read for Public. No static body opened while
  rendering the measured HTML routes.
- CMS PHPUnit passed 117 tests and 860 assertions with MySQL. PHPStan,
  formatting, architecture, API contract and snapshot, packaging, ecosystem
  smoke, both Vite builds, asset graph and dependency audits passed.

## Performance

### Historical qualification under the original budgets

Two ABBA runs paired the accepted Stage 5 artifact with the Stage 6
runtime bytes over reused TLS on the same guest. Values are p95 milliseconds
for Public / Admin / Setup. Samples are per release and surface per run.

| Phase | Samples | Stage 5 run 1 | Stage 6 run 1 | Stage 5 run 2 | Stage 6 run 2 |
| --- | ---: | --- | --- | --- | --- |
| Warm | 160 | 3.092 / 2.713 / 1.732 | 4.228 / 3.289 / 2.020 | 3.666 / 2.856 / 1.787 | 5.102 / 4.057 / 2.329 |
| Replacement worker | 24 | 5.275 / 5.027 / 3.548 | 7.072 / 6.453 / 3.777 | 6.242 / 5.103 / 3.785 | 6.267 / 6.603 / 3.519 |
| Cold FPM master | 30 | 36.263 / 36.250 / 33.382 | 39.858 / 36.960 / 33.713 | 36.840 / 35.923 / 32.727 | 38.656 / 36.703 / 33.808 |
| Readiness smoke | 16 | 73.694 / 74.059 / 70.686 | 77.359 / 79.590 / 79.112 | 72.307 / 74.746 / 71.570 | 78.968 / 78.969 / 82.848 |
| Post-readiness | 16 | 5.400 / 3.848 / 2.217 | 4.418 / 3.506 / 2.490 | 4.758 / 3.695 / 2.409 | 5.354 / 3.481 / 3.316 |

Warm Public and replacement-worker Admin exceeded the approved limits in
both runs. Replacement-worker Public also exceeded its limit in run 1.
Warm Admin and post-readiness Public and Setup exceeded limits in run 2.
Both runs passed the cold FPM HTTP and readiness smoke limits. Warm theme
context and lookup passed at 0.350 ms p95 against the 0.50 ms limit.
Warm and replacement-worker asset resolver p95 passed for all surfaces.
The cold resolver measured 1.658 / 1.498 / 1.575 ms against 1.00 ms. The
accepted Stage 5 control also exceeded that limit in the same probe
at 1.516 / 1.380 / 1.421 ms. The historical resolver result remains FAIL
under the original 1.00 ms limit.

A separate guest page-cache cold sample used eight observations per
surface. Stage 5 measured 57.357 / 59.899 / 54.626 ms and Stage 6 measured
56.705 / 52.730 / 49.155 ms. These measurements describe the additional
filesystem-cold condition.

### Interim owner decision and evaluation

The owner approved three Stage 6 local limits. Warm Public HTTP may regress
by at most `max(1.50 ms, 5%)`. Fully cold Public HTTP must stay at or below
43 ms. Fully cold resolver time must stay at or below 1.75 ms on each
surface. Other limits remain in force. Historical verdicts use the limits
in effect at the time of each run.

HTTP runs I and II are the two controlled A/B/C runs, with A as the paired
Stage 5 baseline and C as the exact Stage 6 candidate. Warm HTTP reports
C minus A. Warm and fully cold resolver and theme context use the earlier
and controlled direct measurements. Replacement-worker resolver uses the
24-sample controlled run and the 64-sample repeat. Triplets are Public / Admin
/ Setup. Time values are p95 in milliseconds. Sample counts are per surface
and series. Maximum excess uses the current budget and the two listed results,
with nonexceeding values shown as zero. The original HTTP runs remain above.

| Metric | Surface | Original limit | Current limit | I | II | Samples I / II | Max excess | Result and attribution |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Warm HTTP regression | Public | ≤ max(1.00 ms, 5%) | ≤ max(1.50 ms, 5%) | +1.171 | +0.857 | 160 / 160 | 0 | PASS. Theme dispatch adds registry, selection and integrity work. |
| Warm HTTP regression | Admin / Setup | ≤ max(1.00 ms, 5%) | Same | +0.544 / +0.292 | +0.531 / +0.182 | 160 / 160 | 0 / 0 | PASS in the controlled pair. Historical Admin FAIL retained below. |
| Replacement-worker HTTP | Public / Admin / Setup | ≤ 7 / 6 / 5 | Same | 7.127 / 4.747 / 3.510 | 6.262 / 5.698 / 3.842 | 24 / 24 | 0.127 / 0 / 0 | FAIL Public. The failing p95 request recorded 6 ms upstream. The individual tail cause is unresolved. Historical Admin FAIL retained below. |
| Fully cold HTTP | Public / Admin / Setup | ≤ 40 / 42 / 36 | ≤ 43 / 42 / 36 | 41.819 / 39.041 / 34.139 | 41.993 / 37.076 / 33.159 | 30 / 30 | 0 / 0 / 0 | PASS. Cold Public compiles additional theme classes. |
| Post-readiness HTTP | Public / Admin / Setup | ≤ 5 / 4 / 3 | Same | 4.193 / 4.213 / 2.389 | 5.803 / 4.412 / 2.889 | 16 / 16 | 0.803 / 0.412 / 0 | FAIL Public and Admin. At n=16 p95 is the maximum. Run II recorded 5 / 3 ms upstream for the failing requests. Exact tail causes are unresolved. Historical Setup FAIL retained below. |
| Readiness smoke | Public / Admin / Setup | ≤ 150 | Same | 74.162 / 75.298 / 95.848 | 86.061 / 83.461 / 83.613 | 16 / 16 | 0 / 0 / 0 | PASS |
| Warm resolver | Public / Admin / Setup | ≤ 0.250 | Same | 0.091 / 0.049 / 0.051 | 0.092 / 0.056 / 0.060 | 100 / 100 | 0 / 0 / 0 | PASS |
| Replacement-worker resolver | Public / Admin / Setup | ≤ 0.250 | Same | 0.271 / 0.337 / 0.222 | 0.308 / 0.274 / 0.235 | 24 / 64 | 0.058 / 0.087 / 0 | FAIL Public and Admin in both. The slow Admin samples spent 0.320–0.339 ms on catalogue loading and 0.015–0.018 ms on traversal. The exact operation causing the tail is unresolved. |
| Fully cold resolver | Public / Admin / Setup | ≤ 1.000 | ≤ 1.750 | 1.658 / 1.498 / 1.575 | 1.570 / 1.531 / 1.506 | 12 / 24 | 0 / 0 / 0 | PASS. The principal cold cost is compiling seven runtime classes under the normal optimizer. |
| Warm theme context, SQL and lookup | Public | ≤ 0.500 | Same | 0.350 | 0.309 | 160 / 160 | 0 | PASS |
| Scoped asset metadata opens | Public / Admin / Setup | ≤ 1 per request | Same | 1 / 1 / 1 | — | 8 per surface / — | 0 / 0 / 0 | PASS on the retained trace. Public also opens its separate theme registry once. |
| Static JS, CSS and font body opens during HTML validation | Public / Admin / Setup | 0 | Same | 0 / 0 / 0 | — | 8 per surface / — | 0 / 0 / 0 | PASS on the retained trace. |
| Vanilla JavaScript on an ordinary Page | Public | 0 bytes | Same | 0 | 0 | 160 System / 160 Fieldnotes | 0 | PASS. System and Fieldnotes are separate surface samples. |
| Initial Setup database boundary | Setup | 0 connections before authority | Same | 0 MySQL connections | 0 connection calls and SQL statements | 8 / 12 | 0 | PASS. The first series used MySQL connection counters. The second used FPM spans. |

The original Warm Public, Fully Cold Public HTTP and Fully Cold Resolver
limits remain in the table. The later controlled data would have exceeded
the original Warm Public limit by 0.171 ms in run I, the original cold
Public HTTP limit by 1.819 / 1.993 ms, and the original cold resolver limit
on all three surfaces. Approved limits pass those rows today.

### Proposals considered before the final owner decision

The interim matrix had five failing metric and surface combinations. The
following proposals were based on the measured p95 maxima with a margin
and the original sample definition.

| Metric and surface | Current limit | Largest listed p95 | Proposed limit | Margin above measured p95 |
| --- | ---: | ---: | ---: | ---: |
| Replacement-worker resolver, Public | 0.250 | 0.308 | 0.320 | 0.013 |
| Replacement-worker resolver, Admin | 0.250 | 0.337 | 0.350 | 0.013 |
| Replacement-worker HTTP, Public | 7.000 | 7.127 | 7.250 | 0.123 |
| Post-readiness HTTP, Public | 5.000 | 5.803 | 6.000 | 0.197 |
| Post-readiness HTTP, Admin | 4.000 | 4.412 | 4.500 | 0.088 |

Three other HTTP series had historical failures under the original limits.
Warm Admin regression reached +1.201 ms against +1.000 ms.
Replacement-worker Admin HTTP reached 6.603 ms against 6.000 ms.
Post-readiness Setup reached 3.316 ms against 3.000 ms. Both controlled runs
passed the interim limits on those surfaces. The exact causes of the
historical tails remain unresolved.

### Final owner decision and evaluation

The owner approved the final local Stage 6 limits on 2026-11-30. The
Razor-only 2.1.1 control preserved warm Public latency and passed the
replacement-worker Admin HTTP budget. Public theme lookup, selection SQL
and integrity checks account for measured additional work. Admin and Setup
traces loaded no theme service. The cold resolver timings include PHP
compilation with the normal OPcache optimizer. The investigation found no
material removable defect. The limits allow for observed timing variation.
Historical FAIL verdicts above retain the limits in effect at the time.

Triplets are Public / Admin / Setup in p95 milliseconds. HTTP runs I and II
use the paired Stage 5 baseline, which is subtracted in the warm row.
Resolver and theme context series use the sample definitions recorded in
the interim matrix. The last column includes the highest comparable p95
of the retained historical and controlled series. Every time row passes
its final budget. The evaluation uses the existing raw measurements.

| Metric | Original limit | Final local limit | I | II | Samples I / II, per surface | Highest retained p95 |
| --- | --- | --- | --- | --- | --- | --- |
| Warm HTTP regression | max(1.00 ms, 5%) on each surface | max(1.50 ms, 5%) Public and Admin. max(1.00 ms, 5%) Setup | +1.171 / +0.544 / +0.292 | +0.857 / +0.531 / +0.182 | 160 / 160 | +1.436 / +1.201 / +0.542 |
| Replacement-worker HTTP | ≤ 7 / 6 / 5 | ≤ 8.00 / 7.50 / 5.00 | 7.127 / 4.747 / 3.510 | 6.262 / 5.698 / 3.842 | 24 / 24 | 7.127 / 6.603 / 3.842 |
| Fully cold HTTP | ≤ 40 / 42 / 36 | ≤ 43 / 42 / 36 | 41.819 / 39.041 / 34.139 | 41.993 / 37.076 / 33.159 | 30 / 30 | 41.993 / 39.041 / 34.139 |
| Post-readiness HTTP | ≤ 5 / 4 / 3 | ≤ 7 / 5 / 4 | 4.193 / 4.213 / 2.389 | 5.803 / 4.412 / 2.889 | 16 / 16 | 5.803 / 4.412 / 3.316 |
| Readiness smoke | ≤ 150 | ≤ 150 | 74.162 / 75.298 / 95.848 | 86.061 / 83.461 / 83.613 | 16 / 16 | 86.061 / 83.461 / 95.848 |
| Warm resolver | ≤ 0.250 | ≤ 0.250 | 0.091 / 0.049 / 0.051 | 0.092 / 0.056 / 0.060 | 100 / 100 | 0.092 / 0.056 / 0.060 |
| Replacement-worker resolver | ≤ 0.250 | ≤ 0.400 | 0.271 / 0.337 / 0.222 | 0.308 / 0.274 / 0.235 | 24 / 64 | 0.308 / 0.337 / 0.235 |
| Fully cold resolver | ≤ 1.000 | ≤ 1.750 | 1.658 / 1.498 / 1.575 | 1.570 / 1.531 / 1.506 | 12 / 24 | 1.658 / 1.531 / 1.575 |
| Warm theme context, SQL and lookup, Public | ≤ 0.500 | ≤ 0.500 | 0.350 | 0.309 | 160 / 160 | 0.350 |

The retained boundary evidence passes. Public adds one theme selection and
settings SQL query, one theme registry read and the required integrity
checks. Each surface opens one scoped asset catalogue. PHP opens no JS,
CSS or font bodies for runtime asset validation. Ordinary Public Pages
serve zero Vanilla JavaScript bytes. Pre-authority Setup opens zero MySQL
connections. The original and controlled raw series, sample statistics and
prior reports are retained in the integration evidence bundle with SHA-256
`18c3c16636f83e7f90944935abf7ebbc91daf6d91480e69bfb7ff1a6a5e63265`.

## Closure decision

D4 and D5 remain closed. The accepted runtime passed the 23 ANN-004 and 13
ANN-003 scenarios, applicable S1–S6 and ANN-002 checks, upgrade, rollback
after live writes, and the final local performance budgets. ANN-004 is
Accepted and Stage 6 is closed for the qualified local profile. Commercial
host qualification follows the [roadmap](development-roadmap.md#commercial-release-conditions).
