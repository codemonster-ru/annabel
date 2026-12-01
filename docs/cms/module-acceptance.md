# Stage 8 Module System acceptance

**Status: Stage 8 CLOSED for the qualified local profile.**

The owner accepted A01–A14 and A17–A19 and closed local A16 as
**ACCEPTED WITH OWNER EXCEPTION**. The qualified local profile has no
remaining mandatory technical blockers. The owner accepted
[ANN-001](architecture-standard.md) and [ANN-006](module-standard.md)
with the final documentation clarifications. D4 and D5 remain closed for
the local profile. The documented residual D1 and D2 remain open.
A15 and A20 are NOT TESTED for their separate profiles.

Stage 8 uses the canonical Stage 7 parent
`219d51415794aac7043c58d52673f23df48682bd`, CMS mirror
`ede9ecf4b8572bc1c93f8008b38193424ebd0278` and accepted Stage 7 production
digest `4b6847922ac8aa3c9f3fa8ab6cc3d81d958041f79b3a1bcfbdb06e5300da7013`.
The production and frontend locks retain their Stage 7 bytes. The paired
qualification started from implementation candidate SHA-256
`8e52c1c675f5f786abec3c24c7a4e7940811b80123b4eced307fc6a485a90211`.
Two independent production builds with the reviewed documentation normalized
to SHA-256 `a6e5d329328f771939d95a7ee3a7b85d86b66dfe3c69b9b43614d27b16d524bf`.
The archive delta comprises four documentation files. Runtime member bytes
and metadata are identical. The local qualification report contains the
regression and performance matrices, fixture pins, and raw evidence.

The two final documentation builds match SHA-256
`2318b0c7b9519976c733ab8750a107a69bc706bca83eefa260622a84ca451257`.
Their only payload changes from `a6e5d329…` are `ANN-001.md` and
`ANN-006.md`. Runtime, configuration, assets, production locks and tar
member metadata are identical. The previous qualification and the A16
exception apply with the same exact deployment and module pins.

## Local results

- Linux ARM64, PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB and local HTTPS
  qualified fresh Web Setup, installed module routes, CAS and the
  independent ANN-005 component. A same-revision write race returned
  one success and one conflict. MySQL statement counts confirmed one
  business read for GET and one atomic update plus one read for a
  successful write.
- The final candidate passed fresh CLI and Web Setup, the supported
  historical upgrade chain, and the direct Stage 7 upgrade. The upgrade
  preserved data, administrator access and installation identity. Local
  recovery used a separate database and file volume. The matching snapshot
  followed the confirmed writer stop and retained the committed Noticeboard
  row, Page and ownership claim.
- A separate authoring directory produced and admitted the Beacon module
  using the documented authoring interfaces. Real HTTPS verified named
  routing, separate Admin and Public locales, fallback, rendering and
  retirement. The exercise used the same maintainer and a clean authoring
  environment.
- Chromium, Firefox and Playwright WebKit passed the automated settings
  reflow cases in EN/RU and light, dark and system modes, plus the Setup
  shell, Admin sign-in, isolated Content Preview and no-JS Public replay.
  Manual accessibility qualification is separate.
- The live module graph replay covered order, cycles, range and disabled
  dependencies. The provider replay covered synchronous events, cache TTL
  and a controlled runtime failure with Management still available.
- Local A01–A14 and A17–A19 passed. The largest
  measured warm planning increase was 0.185 ms and the largest measured
  peak PHP allocation increase was 22,584 bytes across the 0/1/10 enabled
  series. The inherited ANN-003 resolver and theme-context limits passed.
  The exact Stage 7/8 HTTP controls used the same schema 1 fixtures at
  0, 3 and 10 enabled and 10 disabled. The original four failures did not
  recur in the three-shared-fixture controls. In the exact Stage 8 realistic
  schema 2 series, both replacement limits and the cold Public limit were
  exceeded again. Authenticated post-readiness with 10 shared modules exceeded
  5 ms on both releases under the fresh-cache procedure. The Stage 5 warm
  relative control passed. The owner accepted the remaining required A16
  rows and approved the exception below.
- The final archive passed the three-engine Theme Preview handoff and
  standalone Content Preview exact-size limits. HTTPS verified System theme
  settings save, reset, stale revision refusal and append-only restore.
  The ANN-005 maintenance replay resumed an interrupted FAQ schema
  migration against InnoDB and restored both original documents exactly.
- Local S5 confirmed verified TLS SMTP and one-time reset redemption.
  S6 confirmed remember rotation and revocation for an eligible panel
  account, shared throttling, and a password-authenticated session without
  a remember credential for the optional-granted fixture. The historical
  session and ingress evidence carries forward under identical locked
  dependencies and session code in the qualified local profile.

## A16 owner exception

The owner approved option C in the Stage 8 Performance Decision for
`a6e5d329…` and its byte-identical measured runtime, assets, locks and
corresponding metadata. The final documentation build carries that same
runtime. The exception covers only the
five listed rows for the exact module pins and the measured local Linux
ARM64, PHP-FPM 8.5.13, OPcache, MySQL 8.4.13/InnoDB and HTTPS profile.

| Deployment, route and phase | Original / repeat p95 (ms) | Budget (ms) |
| --- | ---: | ---: |
| Realistic, Public `/`, replacement worker | 8.612 / 8.446 | 8 |
| Realistic, authenticated `/admin`, replacement worker | 7.848 / 7.987 | 7.5 |
| Realistic, Public `/`, fully cold FPM | 45.324 / 45.216 | 43 |
| Realistic, authenticated `/admin`, post-readiness | 6.201 / 4.755 | 5 |
| 10 equivalent enabled modules, authenticated `/admin`, post-readiness | 5.0235 / 5.5006 | 5 |

The realistic profile uses `example/minimal`, `northstar/noticeboard` and
`example/notice-reader` at 1.0.0. Its exact pin inventory
`realistic-installed.tsv` has SHA-256
`74ddd3db67095f1172622a414fb96514c26729733be39ead7ca9da6c4017b3fb`.
The 10-equivalent profile uses `bench/fixture-01` through `bench/fixture-10`
at 1.0.0. Its enabled pin inventory `profile-10-8.tsv` has SHA-256
`1a52234afd8da52b289dbdc53ebc96780f0a3a81c670d416edbc0251b861585e`.

The original FAIL results, sample counts, readiness procedures and paired
controls remain in the Performance Matrix and raw evidence. The realistic
Admin repeat omitted Setup from readiness. The fresh-private-cache
10-module control returned 5.7330 ms on Stage 7 and 5.5006 ms on Stage 8
for authenticated Admin. The causes of the exceedances remain unresolved.
The exception grants no authority for Stage 9, Stage 10, another artifact
or a commercial deployment.

The original [Stage 6 HTTP qualification](theme-acceptance.md#performance)
used an ordinary Page with the System theme, anonymous `/admin/login` and
pre-authority Setup, with zero enabled optional modules. Stage 7 retained
those base HTTP budgets and added [structured Page targets](component-acceptance.md#performance-gates)
for the reference deployment with its schema 1 FAQ owner. All existing
budgets, relative guards, O7 planning and memory limits, D4/D5, ANN-003,
S3 verification and operator/FPM boundaries remain in force. There are no
new capacity budgets.

The equivalent Stage 7 realistic deployment, an identical repeat of
realistic post-readiness with Setup, the Stage 5 warm guard with matching
optional deployments, and the 256-file/2-MiB fixture endpoint remain
NOT TESTED comparison boundaries.

## Gates

| ID | Stage 8 check | Evidence boundary |
| --- | --- | --- |
| A01 | Independent authoring | Separate minimal, Noticeboard, compatible update and consumer fixture trees. |
| A02 | Manifest and artifact integrity | Schema 1 and 2, strict types and limits, exact version/digest pins. |
| A03 | Dependency plan | Deterministic order, required version, absence and disable fencing. |
| A04 | Provider/DI | Owned interface, authenticated route scope, dependent fixture. |
| A05 | HTTP | Public/Admin/API routes, rejection cases and S3 compatibility. |
| A06 | Administration | Release-owned Settings Form, typed fields, draft and stale-read handling. |
| A07 | Permissions | Installed exact module, S1 host checks and renewed write-service authority. |
| A08 | Data | MySQL pre-DDL ownership, pending and immutable migrations, retained rows. |
| A09 | Locale/settings | EN/RU chrome, typed and bounded values, exact CAS. |
| A10 | Assets/D4 | ANN-003 publish, generation, isolation and resource behavior. |
| A11 | Components/D5 | Independent ANN-005 enrollment, render, preservation guard and diagnostic path. |
| A12 | Existing lifecycle | Install, enable, update, disable, uninstall and reinstall. |
| A13 | Upgrade/recovery | Fresh Setup, Stage 7 and supported historical upgrade, exact recovery point. |
| A14 | Browser | Chromium, Firefox and Playwright WebKit across the accepted locale, theme and size conditions. |
| A15 | Manual accessibility | Separate. Native Safari, VoiceOver, NVDA and Windows Contrast require individual evidence. Full WCAG 2.2 AA is outside the claim. |
| A16 | Performance | **ACCEPTED WITH OWNER EXCEPTION** for the exact local profile. The five scoped rows retain their measured verdicts. |
| A17 | Production package | Two independent production builds, normalized output and offline extraction. |
| A18 | Published dependencies | Exact lock and public dist, separately from source platform tests. |
| A19 | S1–S6 / ANN-002–005 | Existing acceptance records and new candidate regression result are tracked separately. |
| A20 | Commercial deployment | Separate target-specific approval and evidence. |

## Presentation decision

Stage 8 provides a separate CMS Public shell. The published ANN-004
`layout.default` is reached from theme-owned entries through a contained
locator, and its documented context is a Page, Home or Page 404. Mounting
a module fragment directly would require a new explicit theme policy for
its section, data context and cache identity. Treat a future opt-in as an
additive theme capability. Existing themes would keep the separate shell
for module routes. Supporting themes would receive a CMS-provided trusted
bounded fragment through a new entry or section, with a matching asset
collector and separate regression for Pages and Preview. No change to
`ModulePublicPage::render()` is needed for either layout policy.

## Status policy

PASS applies to a completed profile with traceable evidence. Failed limits
and unexecuted tests stay visible. The owner exception closes the local A16
gate. The normative decisions and local closure are recorded above.
Target-specific commercial qualification remains separate.
