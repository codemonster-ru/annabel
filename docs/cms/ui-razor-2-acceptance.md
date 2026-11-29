# Stage 4 UI Razor 2.0 local acceptance

**CLOSED for the locally qualified profile on 2026-11-30.** The CMS candidate
was prepared on `codex/s1-authorization-hardening` at
`b504705b00f9f0143a388613efd374f8dc72f23f`, the accepted Administration
Modernization baseline. The CMS changes are ready for separate review. The
commercial deployment gates remain in the [roadmap](development-roadmap.md#commercial-release-conditions).

| Artifact | Exact identity |
| --- | --- |
| Published `codemonster-ru/ui-razor` `v2.0.0` | Source and dist reference `f9ae6da64dc62b2311b52b4670575cb851320ec9` |
| Published Composer dist | SHA-256 `64ccc2efffd19acfabee3ea709ff6173128ac578e422dffbe9d3e07e5e9ab796` |
| CMS production `composer.lock` | SHA-256 `9794b7e4ad5afdb1a13edad303c2cfffd9822da68cb76916fa044e36d4c74435` |
| `annabel-cms-ui-razor-2.0-local-candidate.tar.gz` | SHA-256 `8425d6148e35077b1c9dd063a850957a31ddcbf53875ce2c741c164ea655303c` |

The stable tag uses the accepted RC commit. The Composer dist is byte-for-byte
identical to the RC. Hosted CI passed on that commit across PHP 8.2–8.5 with
Composer lowest and highest, with 60 components, 178 canonical HTML cases, 72
behavior cases per engine and 276 exact visual comparisons. Clean installs of
the published stable dist passed standalone PHP and Annabel Framework smokes
and 60 browser checks. [Stable release](https://github.com/codemonster-ru/ui-razor/releases/tag/v2.0.0) ·
[Packagist](https://packagist.org/packages/codemonster-ru/ui-razor#v2.0.0) ·
[Hosted CI](https://github.com/codemonster-ru/ui-razor/actions/runs/46292512335) ·
[Migration guide](https://github.com/codemonster-ru/ui-razor/blob/f9ae6da64dc62b2311b52b4670575cb851320ec9/docs/migration.md)

## CMS integration and verification

- Composer resolves `^2.0` to published UI Razor `v2.0.0`. The other 45
  production packages match the prior lock, including Framework `v1.17.1`,
  Razor `v2.1.0`, View `v2.3.1` and Session `v2.2.0`. The CMS manifest retains
  PHP `>=8.2`. This exact lock requires PHP 8.4.1 or later. Two independent
  clean builds produced the same archive. The extracted artifact contained
  only registry dist dependencies and omitted development tooling, credentials
  and runtime state. Linux PHP 8.5.13 passed the platform check with PDO MySQL,
  sodium and OPcache. Node.js was used for builds and browser tests.
- Home and published Pages use the system theme, external page CSS and
  trusted UI Razor templates. Published text and metadata are escaped, the
  scheduled window opens and closes as before, and missing pages return 404.
  Pages and their 404 require same-origin external scripts and styles. The two
  executable caches are outside `public/`, separated and writable only by PHP
  under UID 33. The PHP user was denied writes to the operator-owned asset and
  package roots. [Security contract](security-hardening.md#trusted-templates-and-assets)
- The existing publisher verifies and delivers all 210 files as one release
  generation. The accepted cohort is CSS, tokens, utilities and Runtime
  `2.0.2`, icons `2.0.3` and `floater.js` `1.0.12`. Every file passed HTTPS
  digest and media type checks, including WOFF2 and ESM. The publisher rejected
  a destination with mismatched bytes. Admin and Setup use their independent
  Vite entries, rebuilt byte-for-byte from the same input versions.
- An isolated fixture rendered by CMS Razor exercised the published Runtime
  in Chromium, Firefox and WebKit. It covered SSR state, keyboard selection,
  focus, stopping and restarting the Runtime, same-origin CSP, native form
  submission and a native no-JavaScript fallback. Production Pages display
  their content without loading the Runtime. The upstream matrix documents
  strict style-attribute limits for other component scenarios.
  [CSP compatibility](https://github.com/codemonster-ru/ui-razor/blob/f9ae6da64dc62b2311b52b4670575cb851320ec9/docs/csp.md)
- Linux, PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB and HTTPS passed 95 PHPUnit
  tests with 762 assertions and no skips. Direct HTTPS and configured trusted
  forwarding passed. S1–S6 regression work included shared throttling,
  session and remember-token rotation, concurrent recovery and controlled
  TLS SMTP delivery and failure. Web and CLI Setup passed from the archive,
  with Setup closed after installation. Admin sign-in, account language
  persistence and Setup language selection passed in English and Russian.
  The accepted Admin and Setup graphs and account lifecycle checks retained
  [ANN-002 conformance](administration-standard.md#local-conformance-record).
- The existing reference module passed admission, install, activation, public
  Razor views, update, disable and restore. A PHP-FPM restart with OPcache
  timestamp validation off loaded the matching artifact digest for each
  generation. Restoring v1 removed v2 module paths from OPcache.
- Upgrades passed from the accepted Administration Modernization candidate
  and from `cms/v1.1.0` through S2, S3 and the accepted Administration
  Modernization candidate. Users, roles, grants, settings and Pages were
  preserved. The operator blocked HTTPS traffic during rollback, verified
  and restored the paired database and private setup backup, selected the
  previous UI Razor `v1.1.0` generation and restarted PHP-FPM. The restored
  owner signed in and public content, CSS digest and OPcache matched the
  previous generation. [Deployment and rollback](installation.md#build-and-qualify-a-distribution)
- PHPStan, formatting, architecture, API contract, API snapshot, release
  packaging, project hygiene, ecosystem smoke, the Admin and Setup builds,
  Composer audit, npm audit, frontend asset graphs and `git diff --check`
  passed. The historical architecture audit is byte-for-byte unchanged.

Commercial hosting needs qualification of the actual PHP-FPM worker identity,
filesystem ownership, ingress, static MIME types, database, recovery, and SMTP
when enabled. Manual VoiceOver, NVDA and physical Windows Contrast coverage
remain upstream limitations. No full WCAG 2.2 AA claim is made.

## Inputs to ANN-003 Asset Management

Define ownership of the Composer cohort and separate Vite bundles, an asset
namespace and dependency graph, immutable release paths with integrity and
MIME validation, route-specific Runtime loading and CSP, and behavior for
missing or corrupt resources. Qualify coherent release switching, invalidation
and rollback, including stale HTML and cached asset URLs. Measure cold and warm
PHP-FPM resolution and delivered bundle sizes for D4. ANN-003 is planned.
