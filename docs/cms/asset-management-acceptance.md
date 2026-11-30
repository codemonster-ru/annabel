# Stage 5 asset management qualification

Status: Stage 5 and D4 are closed for the qualified local profile on
2026-11-30. ANN-003 is Accepted. Commercial host qualification remains open.

## Repository and artifact identity

The Stage 5 branch starts at `810a807c59005cb548080713186aa4c2090be025`.
[PR #5](https://github.com/codemonster-ru/annabel/pull/5) integrated the 11
accepted Stage 1–4 commits and the isolated split fix
`7fa0ffb72b6b16574a2d63dc9de3c8da81998775`. The exact PR head passed 189
checks. The publication job was intentionally skipped on the PR.
[Tests](https://github.com/codemonster-ru/annabel/actions/runs/46341481890)
passed all 93 jobs on main and
[Split Packages](https://github.com/codemonster-ru/annabel/actions/runs/46341481911)
passed on the same SHA. Of 30 mirrors, 29 were unchanged and CMS advanced
by fast-forward from `a739d2309953e85542aca1d216abaae93f7839c8` to
`5de69d69a9c9f1aeb975c86bf4c8b93e1709088d`. The 189 observed tag refs
across the monorepo and mirrors were unchanged.

Two independent Stage 5 archives used for functional and performance
qualification matched SHA-256
`e2a2a87a4469b3bfbe36a5525bc2642f8d6b13cc54a39516d03355921e18d0bb`.
The built-in asset generation was
`4410e26b95118ebfdc63b1e51efce8e237220e93b6fd135c90b7f58ffc039a26` and
contained 238 static files. Clean extraction, platform checks, and asset
publication passed in an isolated Linux container with no network or
Node.js. Published dependency locks, existing migrations and the
historical architecture audit kept their original bytes.

The final distribution includes the approved versions of
`ASSET-MANAGEMENT.md` and `INSTALLATION.md`. Two separate clean extractions
of the qualified archives were repackaged with the deterministic
normalizer and matched SHA-256
`bbfa961cb5283d6fcc0f3e62fd84eb655f5df78af5228bc4704a9662276ada8c`.
Only the two documentation files changed. The other 1,836 file bodies
and the order and metadata of all 2,212 archive entries match the
qualification archive. In particular all 977 PHP members retain the
same bytes and the qualified nonzero mtime. The accepted evidence
applies to this byte-identical runtime payload.

## Reference scenarios

The web profile used Linux AArch64, PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB,
Nginx TLS, an operator UID and a separate PHP UID 33, protected trees,
private Razor caches and OPcache with timestamp validation disabled.
Browser coverage used Chromium, Firefox and Playwright WebKit.

| Scenario | Evidence |
| --- | --- |
| Public Page with CodeMonster UI | PASS. SSR, three integrity-checked style entries and no Vanilla scripts or entry requests. |
| Public page with selected Vanilla Runtime | PASS. A trusted fixture selected the forms entry under strict CSP and preserved its native checkbox without JavaScript in all three browsers. |
| Admin Vite entry | PASS. External entry, boot JSON, authenticated EN/RU, lazy JS and its relative CSS. |
| Setup Vite entry | PASS. External entry, inert boot JSON, EN/RU, clean Web and CLI Setup, and closed Setup after completion. Eight pre-authority shell requests opened zero MySQL connections. |
| Admitted optional Public module | PASS. Exact admitted descriptor and digest, Public CSS and ESM only, including execution through the real route. |
| Two consumers of one dependency | PASS. Shared stylesheet emitted once and deterministic diamond ordering exercised. |
| Missing dependency | PASS. Resolver fails closed with the required ID. |
| Cycle | PASS. Resolver reports the cycle chain and produces no plan. |
| Corrupted resource | PASS. Operator check withdrew readiness, affected HTML returned a controlled 503 and activation required renewed verification. |
| Disabled module | PASS. The optional route closed and its previously published public JS remained available until explicit withdrawal. |
| Generation A to B | PASS. New HTML pinned B. Previously-issued A remained reachable and no A URL appeared in the new document. |
| Stale HTML | PASS. A links and Admin lazy chunk remained available, Stage 4 legacy entry retained its original bytes, and a stale authenticated write returned a reload code without changing locale. |
| Rollback B to A | PASS. The lab restored MySQL, private Setup state and the admission snapshot, restarted workers with fresh Razor caches and returned byte-identical A HTML. Both generations stayed available. |

Concurrent publication, interrupted staging, failed rename, sequential
collection isolation, late lazy requirements, archive-gated retirement,
active and minimum-retention refusal, restoration, emergency withdrawal,
and static 404 without FPM were exercised in focused tests or the Linux
lab. PHP-FPM refused a group-writable ancestor. The Razor test rendered a
child layout, include, nested components and lazy slots once.

## S1–S6 and ANN-002 regression

| Gate | Stage 5 evidence |
| --- | --- |
| S1 delegated administration | PASS locally. MySQL access control, role and object permissions, and legacy superadministrator authority after upgrade. |
| S2 installation authority and recovery | PASS locally. Web and CLI install, token and recovery tests, pre-authority zero-DB shell, and restored private Setup state. |
| S3 module admission | PASS locally. Exact admitted request, independent Public asset verification, disabled owner and rollback from the admission snapshot. |
| S4 trusted templates and Admin script execution | PASS locally. Razor nesting and freeze, protected parents, strict script CSP and external Admin JavaScript. |
| S5 reset origin and revocation | PASS for the MySQL application regression, including account email boundaries and session and remember-token revocation. Commercial SMTP and ingress remain open. |
| S6 sessions, remember-me and throttling | PASS for the MySQL application regression and HTTPS authentication smoke. Commercial session and ingress qualification remains open. |
| ANN-002 administration | PASS for the Stage 5 regression. Both builds, three browser engines, EN/RU, Admin authentication, lazy loading, authorization, CSRF and existing application tests. |

The full CMS PHPUnit run used host PHP 8.5.9 and the isolated Linux MySQL
server. It passed 110 tests and 838 assertions with no skips. This includes
the real MySQL authorization, Setup and admission lifecycle integration.
PHPStan, formatting, architecture, API contract, API snapshot, packaging,
ecosystem smoke, both Vite builds, Composer audit, npm audit, asset graph
checks and Git whitespace checks passed.

The paired performance run below used the same accepted production bytes.
Its targeted HTTPS and asset I/O smoke was repeated. The functional and
quality gate results above remain the evidence for that digest.

The upgrade replay started from the retained `cms/v1.1.0` fixture and went
through the accepted S2, S3, S1–S6, Stage 3 and Stage 4 artifacts. The final
Stage 4 and Stage 5 SQL snapshots were byte-identical. Legacy user ID,
superadministrator authority, Pages and migration history were retained.

## D4 performance

HTTP was measured over local HTTPS after the TLS connection was open.
Warm series have 160 samples per route. FPM-cold series have 24 samples
after worker pool restart. The resolver probe used 100 warm and 12 first
calls, with independent guest page-cache samples. Its counters include
kernel read calls and PHP autoload files. With warm OPcache the excess over
control was three read calls and about 1.4 KiB for an Admin or Setup slice.
Normal requests did not read the body of a JS, CSS or font asset for validation.
Public Pages loaded zero Vanilla bytes. The verified 238 public files
occupied 2,131,101 logical bytes, with an operator SHA verification of
14.1 ms in one CLI observation. The full built-in generation used
2,245,464 logical bytes on disk, including metadata. The tested generation
with the optional module used 2,259,945 bytes.

| Surface | Stage 4 warm / FPM-cold HTTP p95, ms | Stage 5 default OPcache | Stage 5 experimental optimizer off |
| --- | ---: | ---: | ---: |
| Public Page | 14.692 / 21.015 | 2.935 / 40.051 | 3.410 / 24.468 |
| Admin login | 14.345 / 21.764 | 2.989 / 40.283 | 2.875 / 25.049 |
| Setup shell | 12.070 / 18.662 | 1.559 / 36.515 | 1.860 / 21.586 |

| Resolver | Warm / FPM-cold p95 with default OPcache, ms | Warm / FPM-cold p95 with optimizer off, ms |
| --- | ---: | ---: |
| Public | 0.076 / 1.353 | 0.077 / 0.668 |
| Admin | 0.063 / 1.249 | 0.053 / 0.655 |
| Setup | 0.052 / 1.166 | 0.055 / 0.656 |

| Asset graph | Stage 4 raw / offline gzip, bytes | Stage 5 raw / offline gzip, bytes |
| --- | ---: | ---: |
| Public stylesheet graph | 239,764 / 55,221 | 239,764 / 55,221 |
| Admin Vite graph | 625,472 / 144,016 | 625,793 / 144,071 |
| Setup Vite graph | 418,552 / 89,929 | 418,599 / 89,945 |
| Selective forms Runtime | 51,032 / 15,882 | 51,032 / 15,882 |
| Full Runtime | 127,698 / 36,271 | 127,698 / 36,271 |

The full graphs include transitive resources. The origin served identity
encoding in the reference profile. HTTPS payloads for the sampled direct
entries totalled 27,792 bytes for Public, 532,320 for Admin, 409,666 for
Setup and 130 for the optional module's own CSS and ESM. These totals
exclude transitives and response headers. Warm probe median CPU was
41–58 µs by scope with a 15–20 KiB increase in peak PHP memory.

The original artifact used zero member times and did not cache those PHP
classes in the lab. The deterministic final archive uses a fixed nonzero
member time. PHP-FPM then cached the classes, reducing warm latency and
adding cold compilation work. The optimizer-off experiment met both
resolver budgets. Its cold HTTP p95 still exceeded the approved allowance
on all three surfaces. The default OPcache configuration was restored
after the experiment. These are the original comparisons, evaluated
against the budgets in force at the time.

### Paired performance qualification

Both accepted archives were verified before use. The Stage 4 SHA-256 was
`8425d6148e35077b1c9dd063a850957a31ddcbf53875ce2c741c164ea655303c`.
Stage 5 used the SHA-256 recorded above. The deployed runtime and Setup
trees matched all 1,821 Stage 4 and 1,838 Stage 5 archived files in each
mode. The runtime environment was byte-identical between candidates, as
was the separate, pre-authority Setup environment.

The ABBA sequence ran in one isolated VZ guest on a Mac16,8 with 12 logical
CPUs and 24 GiB RAM. The guest used three vCPUs, 4 GiB RAM, Ubuntu 24.04.4
AArch64, Linux 6.8.0-117 and local guest storage. Nginx 1.30.8 terminated
TLS with the same verified test certificate. PHP-FPM 8.5.13 used UID 33
and one dynamic pool, with five maximum and two initial workers. Both
candidates used OPcache with timestamp validation off, optimizer
`0x7FFEBFFF`, 128 MiB and JIT disabled. Both Composer loaders used static
maps with PSR fallback and platform checks. Their class maps had 758 and
770 entries respectively.

MySQL 8.4.13/InnoDB used the same runtime and Setup databases, with
17 tables each, a 128 MiB buffer pool and repeatable-read isolation. The
runtime fixture contained the same administrator, module state, settings
and probe Page throughout. Its deterministic SQL dump SHA-256 was
`2f767f6dec9239ce4db2d1b086a8a79483f5040450f545f8325beb86d6ca3fcb`
before and after the readiness checks. There were no concurrent load
generators. Guest load before profiling was 0.25 / 0.29 / 0.12.

The client sent serial unauthenticated GET requests with
`Accept-Encoding: identity` and no cookies, and reused TLS connections
when available. It measured request write through complete response
read after the handshake. The original series opened a new connection
for each request and used separate deployments. Its cold numbers
represent a full FPM restart with the Razor and guest page caches
retained. The new cold numbers are lower in absolute terms. The
release directories, connection handling and run order differ, so
the earlier results remain historical evidence and the ABBA run is
the controlled comparison.

| Request state | Meaning | HTTP / resolver samples per route and candidate |
| --- | --- | ---: |
| Warm | Shared OPcache, existing workers and populated Razor caches. Normal traffic. | 160 / 80 |
| New worker | Replaced children with the same FPM master and populated shared OPcache. Applies to normal worker recycling. The Stage 5 resolver probe retained 523 cached scripts. | 24 / 24 |
| Full FPM cold | Restarted the process group. The probe starts with its own script as the only cached script. Razor and Linux page caches remain. Applies to restarts and recovery. | 30 / 30 |
| First deployment request | Restarted FPM and used fresh private Razor caches at the pinned release. Repeated samples use the exact same release and generation. A separate handoff exercised Stage 4 to Stage 5. | 16 / — |
| Deployment ready | First request after the read-only maintenance smoke on a restarted group with fresh Razor caches. | 16 / 12 |
| Guest page cache cold | Restarted FPM and dropped the guest Linux page cache. The eight observations describe this additional condition. | 8 / — |

HTTP times are p50 / p95 in milliseconds. Routes are ordered Public,
Admin sign-in and pre-authority Setup shell.

| State | Stage 4 Public | Stage 5 Public | Stage 4 Admin | Stage 5 Admin | Stage 4 Setup | Stage 5 Setup |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Warm | 12.961 / 14.059 | 2.811 / 3.103 | 13.353 / 14.355 | 2.446 / 2.775 | 11.129 / 11.866 | 1.466 / 1.672 |
| New worker | 15.494 / 16.198 | 4.958 / 5.348 | 15.981 / 16.785 | 4.397 / 4.629 | 13.266 / 14.058 | 2.976 / 3.112 |
| Full FPM cold | 15.464 / 16.497 | 31.312 / 32.665 | 15.975 / 17.456 | 31.615 / 34.467 | 13.027 / 14.053 | 28.190 / 29.790 |
| First deployment | 15.954 / 29.854 | 31.894 / 49.867 | 16.001 / 33.396 | 31.320 / 33.657 | 12.942 / 14.879 | 28.082 / 29.271 |
| Deployment ready | 13.343 / 14.614 | 3.340 / 3.805 | 13.421 / 15.584 | 2.892 / 3.197 | 11.348 / 12.207 | 1.959 / 2.144 |
| Guest page cache cold | 31.789 / 34.405 | 48.919 / 51.853 | 32.130 / 32.880 | 48.867 / 51.087 | 27.672 / 30.232 | 45.188 / 46.945 |

Stage 5 HTTP median absolute deviation across routes was 0.045–0.092 ms
warm, 0.037–0.137 ms for new workers, and 0.450–0.486 ms fully cold.
Razor cache creation increased deployment variance, with a Public cold
tail of 49.867 ms. With eight guest-cache samples, p95 is the observed
maximum. The separate raw series retain sample counts, ranges and
variability by surface.

Resolver p50 / p95 are measured inside the FPM request after Composer
autoload. Stage 4 Public has static tags and serves as a timed no-op.

| State | Stage 4 Public | Stage 5 Public | Stage 4 Admin | Stage 5 Admin | Stage 4 Setup | Stage 5 Setup |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Warm | <0.001 / <0.001 | 0.055 / 0.071 | 0.370 / 0.410 | 0.038 / 0.045 | 0.154 / 0.180 | 0.038 / 0.049 |
| New worker | <0.001 / <0.001 | 0.154 / 0.175 | 0.581 / 0.653 | 0.135 / 0.174 | 0.283 / 0.308 | 0.136 / 0.164 |
| Full FPM cold | <0.001 / <0.001 | 0.816 / 0.854 | 0.559 / 0.597 | 0.802 / 0.866 | 0.259 / 0.292 | 0.807 / 0.859 |
| Deployment ready | <0.001 / <0.001 | 0.074 / 0.086 | 0.433 / 0.492 | 0.054 / 0.058 | 0.202 / 0.235 | 0.062 / 0.074 |

### Cold cost and deployment readiness

Stage 4 contains 964 PHP files with archive mtime zero. OPcache missed
its Composer autoload and most application scripts, even with a warm
process group. Stage 5 contains 977 PHP files with deterministic mtime
946684800. After three route primes the identical pool held one cached
script with exact Stage 4 and 523 with exact Stage 5. Changing only
the PHP mtimes in a disposable Stage 4 copy gave 509 cached scripts
and warm HTTP p95 of 3.142 / 3.001 / 1.898 ms. Setting Stage 5 copy
PHP mtimes to zero gave one cached script and 14.480 / 14.171 / 12.195 ms.
The large warm improvement is attributable primarily to OPcache
eligibility. The resolver change accounts for a smaller portion.

Diagnostic timing marks ran only on separately instrumented copies.
The following cold Stage 5 medians use nested, inclusive spans. The
native HTTP series used neither the timing marks nor the asset I/O hook.

| Cold operation, median ms | Public | Admin | Setup |
| --- | ---: | ---: | ---: |
| Composer autoload | 1.997 | 2.041 | 2.056 |
| Framework bootstrap | 13.619 | 13.613 | 13.610 |
| CMS boot | 4.070 | 4.083 | 2.198 |
| Module registry snapshot | 0.097 | 0.106 | — |
| Admission snapshot and verification, empty optional inventory | 0.006 | 0.006 | — |
| Database connect / queries | 0.346 / 0.834 | 0.343 / 0.786 | — |
| Session start | 0.936 | 0.948 | 0.932 |
| Asset catalogue | 0.253 | 0.232 | 0.233 |
| Asset collection / dependency freeze | 0.001 / 0.022 | 0.001 / 0.020 | 0.001 / 0.019 |
| Asset tag rendering, head plus body | 0.006 | 0.007 | 0.007 |
| Razor / PHP view | 1.279 / — | — / 0.058 | — / 0.032 |

The instrumented cold routes loaded 268 / 268 / 243 PHP files
(1,052,566 / 1,067,789 / 1,006,711 source bytes) and grew the cache to
269 / 269 / 244 scripts. Cold CPU was about 30.0 / 30.2 / 27.8 ms, PHP
peak memory growth about 1.41 / 1.41 / 1.28 MB, and read calls
342 / 314 / 285. Warm CPU was 1.88 / 1.42 / 1.04 ms and read calls
81 / 46 / 42. The standalone warm resolver used a median 61 / 43 / 43 µs
of CPU and 21 / 16 / 16 KiB of peak PHP memory growth, including
measurement bookkeeping. Aggregate counters include PHP sources,
bootstrap state and the probe's own reads.

The normalized Stage 4 control had cold HTTP p50
30.920 / 31.617 / 28.630 ms, within 0.5 ms of exact Stage 5 across all
routes. Its traces loaded seven to nine fewer PHP files. With the
optimizer disabled only in the diagnostic arm, Stage 5 cold HTTP p50
fell to 19.350 / 18.649 / 15.934 ms. The difference of roughly
12–13 ms estimates the additional optimization work. A compile-only
replay used the files captured on each exact route and ran ten
samples per route in a fresh FPM group. Median `opcache_compile_file`
totals were 26.878 / 27.148 / 25.669 ms with the optimizer and
13.622 / 14.080 / 13.215 ms with it disabled. These are synthetic
compile and cache insertion costs without application dispatch. They
corroborate the profile of the common bootstrap. The matched-mtime
control and sub-millisecond asset spans gave no product defect
warranting an additional runtime change. The optimizer was restored
after the run.

Readiness can reuse the post-deployment smoke. Keep external ingress
in maintenance after the matching generation passes HTTPS activation.
Use credential-free GETs for a known Public page and Admin sign-in.
Require the exact generation in emitted URLs and successful static
delivery. On an installed release the Setup shell must stay closed.
For a new installation the pre-authority shell can join the smoke only
through its configured origin. A failed check keeps ingress in
maintenance. The three-route lab sequence took 82.159 / 85.629 ms
p50 / p95, excluding activation, FPM restart and TLS handshake.
It passed the pinned URL, CSP, static 404 and zero-DB Setup checks.
The separate Stage 4 to Stage 5 handoff took 320.629 ms for full
HTTPS asset activation and 61.865 ms for the first Public GET with
fresh private caches. These are single observations. In that handoff,
the installed Setup shell returned 404 and eight fresh pre-authority
Setup GETs opened zero MySQL connections.

### Budget decision

| Original budget at the time of measurement | Historical paired result |
| --- | --- |
| Warm resolver p95 ≤ 0.25 ms | PASS. 0.045–0.071 ms, with new workers at 0.164–0.175 ms. |
| Fully cold resolver p95 ≤ 0.75 ms | FAIL. 0.854 / 0.866 / 0.859 ms. |
| No runtime reads of JS, CSS or font bodies | PASS. Scoped I/O trace confirmed zero such reads. |
| At most one read of prepared scoped metadata | PASS. One matching slice in each traced route. |
| Zero Vanilla bytes on ordinary Public Pages | PASS. HTTPS response and accepted browser evidence agree. |
| HTTP p95 regression ≤ max(1 ms, 5%) | PASS warm and for new workers and the ready profile. FAIL fully cold. Observed increases were 16.168 / 17.010 / 15.737 ms, against 1 ms per route. |

On 2026-11-30 the owner approved phase-specific budgets for the qualified
local profile. In the paired experiment, archive member timestamps
explained the large warm difference. The matched-mtime and compile-only
controls attributed most of the full-restart gap to first-load compilation
and optimization. With a populated shared cache, replacement workers
met the runtime objective. The approved criteria keep ordinary traffic
and full restarts separately measurable.

| Approved criterion | Evidence from the accepted candidate | Result |
| --- | --- | --- |
| Warm resolver p95 ≤ 0.25 ms | 0.071 / 0.045 / 0.049 ms | PASS |
| New worker resolver p95 ≤ 0.25 ms | 0.175 / 0.174 / 0.164 ms | PASS |
| Fully cold resolver p95 ≤ 1.00 ms | 0.854 / 0.866 / 0.859 ms | PASS |
| Warm HTTP p95 regression ≤ max(1 ms, 5%) | 3.103 / 2.775 / 1.672 ms against the matched-mtime warm baseline of 3.142 / 3.001 / 1.898 ms. All three improved. | PASS |
| New worker HTTP p95 ≤ 7 / 6 / 5 ms | 5.348 / 4.629 / 3.112 ms | PASS |
| Fully cold HTTP p95 ≤ 40 / 42 / 36 ms | 32.665 / 34.467 / 29.790 ms | PASS |
| Post-readiness HTTP p95 ≤ 5 / 4 / 3 ms | 3.805 / 3.197 / 2.144 ms | PASS |
| Readiness smoke p95 ≤ 150 ms | 85.629 ms after FPM listens, excluding asset publication, activation and FPM restart. | PASS |
| At most one scoped metadata read | One matching slice per traced request. | PASS |
| Zero JS, CSS or font body reads for runtime validation | Zero in the scoped I/O trace. | PASS |
| Zero Vanilla JavaScript bytes on ordinary Public Pages | Zero in the accepted browser checks and HTTPS smoke. | PASS |

## ANN-003 conformance and Definition of Done

| Requirement | Status |
| --- | --- |
| Exact ownership, scopes, identity and dependency graph | PASS locally. Schema, owner and cohort checks, and all three scopes exercised. |
| Response collection, freeze and typed rendering | PASS locally. Razor, CSP, SRI, dependency and sequential-request scenarios passed. |
| Verified immutable publication and delivery | PASS locally. Protected store, digest, MIME, TLS, static delivery and failure scenarios passed. |
| Retention, legacy origin and rollback | PASS locally. Pinned URLs, stale tab behavior, retirement and restore scenarios passed. |
| Reproducible packaging and supported upgrade | PASS locally. Two equal archives, offline installation checks and legacy upgrade replay. |
| D4 performance | CLOSED for the qualified local profile. The exact candidate passed all owner-approved phase-specific budgets. |
| Formal acceptance | CLOSED for the qualified local profile. ANN-003 is Accepted and Stage 5 is CLOSED. |
| Commercial hosting | OPEN. Requires evidence from the deployment host. |

Theme System can use accepted ANN-003, the trusted Razor layout and
template boundary, stable Public IDs and exact owner and cohort binding.
Theme assets will need explicit requirements before freeze and deployment
through the matching generation and rollback procedure.
