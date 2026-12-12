# Release Policy

Annabel packages follow Semantic Versioning once a package reaches `1.0.0`.

## Versioning

- `MAJOR`: breaking public API changes, removed deprecated APIs, or changed
  behavior that existing applications cannot reasonably absorb automatically.
- `MINOR`: backward-compatible features, new public APIs, and deprecations with
  a documented replacement.
- `PATCH`: bug fixes, documentation, tests, internal refactors, and security
  fixes that preserve public API compatibility.

Packages may be released independently, but a framework release must be tested
against the full ecosystem and skeleton with `composer quality`.

## Public API

Public API is defined by `composer api:contract` and captured by
`composer api:snapshot`. It includes public package contracts, framework
extension points, middleware, engines, models, query builders, exceptions, and
global helpers, plus public/protected methods on non-internal classes.

Internal API is implementation detail. It may change in minor releases, but
should stay tested because framework code depends on it.

Parameter names are not part of Annabel's compatibility promise unless a method
explicitly documents named-argument support. Parameter order, requiredness,
types, defaults, visibility, return types, class inheritance, implemented
interfaces, public/protected properties, and public/protected constants are part
of the snapshot. Global helper signatures are also part of the snapshot.

## Deprecations

Prefer a deprecation before a breaking change:

1. Add the replacement API.
2. Keep the old API working.
3. Trigger a deprecation notice with `deprecate($package, $version, $message)`.
4. Add or update tests that assert the deprecation notice.
5. Document the deprecation in the package changelog.
6. Remove the deprecated API only in the next major release.

Security fixes may introduce a breaking change if there is no safe compatible
alternative. Such releases must call out the break explicitly.

## Release Checklist

Before authorizing a publication:

1. Run `composer quality`.
2. Review API snapshot changes. If intentional, run
   `composer api:snapshot:update` and document the change.
3. Update affected package changelogs.
4. Verify the skeleton remains clean with `composer project:hygiene`.
5. Check the target mirror and its distribution channel. For Packagist
   packages, verify the registry source and target package version.
6. Merge the preparation through a verified pull request into protected
   `main`. Wait for Tests, Commit subjects and Split Packages to succeed on
   the exact source commit.

## Publisher operations

`Split Packages` validates all configured package subtrees against the mirror
inventory and checks remote refs. A mirror branch may lag the monorepo.
Divergence or an unexpected package tree fails qualification.

Start **Actions → Package Publisher** manually from protected `main` with the full qualified
source SHA. Choose the appropriate operation.

- **Branch publication.** List the selected package IDs. The operation
  fast-forwards their mirror branches, which may update `dev-main` in
  Packagist. Stable tags and Releases stay at their existing refs.
- **Stable release.** After qualifying the source, create an authorized
  package-scoped monorepo tag `PACKAGE_ID/vMAJOR.MINOR.PATCH`, for example
  `datetime/v1.0.0`. Provide this tag to Publisher. The operation verifies
  that it resolves to the qualified source, creates the matching
  `vMAJOR.MINOR.PATCH` tag at the package split, and creates the GitHub
  Releases. The monorepo Release is excluded from Latest and the mirror
  Release uses GitHub's legacy Latest selection. Mirror branches stay at
  their previously authorized revisions. Verify the matching mirror tag,
  Release and registry version afterward.

GitHub Release creation cannot be conditional on a specific existing tag
object. Stable publication remains blocked until protection of the exact
canonical and mirror tag refs is verified before and during Release creation.
Once created, the tags must be protected against replacement or deletion.
The Publisher's post-check detects a mismatch after creation. If any check
fails, stop and inspect the actual tags, Releases and registry. A retry
requires verified tag protection.

The Publisher first prepares a plan without write credentials. The owner
checks the run and its first attempt, workflow revision, source, tag where
applicable, operation, plan digest, targets and expected refs. Approval in the
protected environment authorizes that execution. The Publisher verifies the
plan and current refs before writing.

The owner may start and approve a run using the same account. Independent
engineering reviews remain mandatory. The owner has accepted that a mistaken
approval, approval of a different workflow on an allowed branch, or account
compromise can affect both initiation and approval. The environment awaits
approval and limits the branch. Selecting the correct workflow and exact plan
is the owner's responsibility.

## Read-only Split cutover

Keep `ANNABEL_PUBLISH_ENABLED` unset at repository level and in all
organization variable scopes that apply to Annabel. Leave the Publisher
environment and secret unprovisioned during the read-only cutover.

1. Before the separately authorized merge, record mirror branch heads, all
   canonical and mirror tags, and registry versions. Identify the old mirror
   credential and its dependencies with the issuer. Agree on the consequences
   of revocation and the recovery plan with the owner.
2. With the owner's separate authorization, disable the legacy Split Packages
   workflow, ID `288653054` at `.github/workflows/split.yml`, from its **Actions**
   page. Confirm that specific workflow is disabled. A new workflow file
   does not retire the old identity or its reruns. The legacy tag path can
   also write a monorepo Release with `GITHUB_TOKEN`.
3. Review runs and attempts of that legacy workflow across all refs, including
   branch, tag and manual runs. Disabling a workflow prevents new runs and
   reruns but does not cancel queued or active work. Confirm every outstanding
   run is terminal, cancelling nonterminal legacy runs during the authorized
   transition. Recheck the disabled state and the run queue before merging.
4. Revoke the old mirror credential at its issuer after confirming the
   consequences. Remove the repository-level `MONOREPO_SPLIT_TOKEN` and
   remove this repository's access to any inherited secret that could supply
   the same credential. Confirm the old source of write authority is gone.
   Removing a stored secret alone cannot invalidate a credential already
   available to a queued or running job. After retiring the credential and
   immediately before merging, verify again that the legacy workflow is
   disabled and all its runs across all refs are terminal.
5. After the separately authorized merge, verify that the active read-only
   workflow at `.github/workflows/split-ci.yml` has an ID distinct from
   `288653054` and that the legacy identity remains disabled. Confirm Tests,
   Commit subjects and Split Packages on the exact merged SHA. Compare mirror
   branch heads, canonical and mirror tags, and registry refs with the
   baseline. Keep Publisher unprovisioned and disabled.

## Publisher setup and activation

Complete the read-only cutover and independent qualification on isolated
targets before authorizing Publisher activation.

1. In **Settings → Environments**, configure `annabel-publisher` with required
   reviewer `KolesnikovKirill`. Select **Branch** `main` in **Deployment
   branches and tags**. Disable administrator bypass and allow the approved
   same-account confirmation. Verify these settings before storing a secret.
2. Put the new scoped mirror credential in `ANNABEL_PUBLISH_TOKEN` **only** in
   `annabel-publisher`. The credential must have write access to the authorized
   mirrors. Keep it out of repository and organization secret scopes used by
   this repository. Leave the old credential revoked.
3. After separate owner authorization for activation, set
   `ANNABEL_PUBLISH_ENABLED` to `true` in **Settings → Secrets and variables →
   Actions → Variables**.

If recovery is needed, unset the activation variable and stop outstanding
publishing runs. Keep read-only Split validation active, with the old workflow
disabled and its credential revoked. Resume distribution through an approved
Publisher run after checking the cause and current refs.

## Mirror updates and retries

Publisher uses the same split algorithm as Split Packages. It checks all
selected mirror refs before writing. An existing ref at the requested commit
is a no-op. A branch update requires fast-forward ancestry. An existing tag
at a different SHA stops the operation.

Publication checks the remote ref and the ref advertised to a normal Git
push. A concurrent change or a remote rejection stops publication. The
result records the package, repository, ref, expected and observed SHAs,
candidate SHA and reason for failure.

Mirrors are updated independently. After a partial publication, retain the
successful updates and inspect the remainder. For a retry, dispatch a new
run with the same qualified source, operation, target set and tag. Review and
approve the new plan. Refs already at the candidate SHA are skipped. A
diverged mirror or conflicting tag requires reconciliation through the
repository's normal workflow.

## Autonomous stable Publisher

The hosted controls and App permissions were qualified for the ten releases
recorded below. The protected controller, GitHub App, Environment and tag
rules remain configured and can be reused for future stable releases.
Branch and `dev-main` publication require separate authority.

### Current operating state

The ten releases on 2026-12-12 used a temporary enablement window and
per-run Environment approvals through the owner's authorized `gh` session.
Both switches were unset at the end of that cycle.

The owner subsequently authorized permanent operation. The repository variable
`ANNABEL_AUTONOMOUS_PUBLISH_ENABLED` is set to `true` and the legacy
`ANNABEL_PUBLISH_ENABLED` switch remains unset. The `annabel-publisher`
Environment has no required reviewer. It admits only `release-control`,
keeps administrator bypass disabled, and holds the existing credentials for
the GitHub App scoped to the approved mirrors. Routine stable releases use
this configuration without a new enablement window or per-run approval.

Use an explicit `.github/release/request.json` change with `source` set to the
full qualified `main` SHA and `tag` set to `PACKAGE_ID/vMAJOR.MINOR.PATCH`.
The request workflow dispatches Publisher in `autonomous` mode to
`release-control` with the repository `GITHUB_TOKEN` and `actions: write`. An
explicit `workflow_dispatch` accepts `mode=autonomous`, `source` and `tag`.
Ordinary product merges without a change to that request file continue to run
the read-only Split Packages workflow. Independent Engineering acceptance
remains part of the source PR. GitHub CI records check execution for the source
SHA. Direct `workflow_dispatch` was exercised during the accepted release
cycle. Verify the hosted handoff from the request file and release execution
without reviewer approval on the next real stable release.

Publisher checks the live protected controller and exact source CI before
planning. A separate job without publishing credentials runs `composer quality`
and resolves production dependencies from published packages against the PHP
8.2 baseline. The dependency check uses no local path repositories, plugins or
scripts. The privileged job
executes controller code and treats release source and artifacts as data. It
recomputes the plan, verifies version and release history, checks permanent tag
protection and checks both repositories for pre-existing tags and Releases,
including drafts, before the first write. A major bump requires a
`major_releases` entry mapping the version to its authorized source SHA. An
unrelated mirror history additionally requires `legacy_split_transition` with
exact `version`, `source`, `previous_split` and `split` values. Stale or related
divergent revisions are refused. Existing Latest behavior remains in effect.

### Administrator trust

The owner trusts Codex processes with access to the owner's `gh` session
as administrators for the Annabel Publisher. The owner and these processes
share one administrative trust boundary. Within their actual permissions,
these processes can modify `release-control`, rulesets, the Environment and
the App. The owner accepts this risk for Annabel. CodeMonster's existing
authorization and workflows continue under the same model.

### One-time setup after owner approval

1. Establish `release-control` at the independently qualified controller
   revision. Restrict its creation, updates and deletion to authorized control
   administrators. Keep `.github/release/policy.json`, controller code and
   workflow definitions under that protection. In the policy, limit publication
   to approved existing mirrors and pin the controller, canonical tag and
   mirror tag rulesets. Policy `schema` is `1`. Each `controller_rule`,
   `canonical_rule` and package `rule` pin has `id` and `updated_at`. Use the
   package IDs from [the mirror inventory](../.github/scripts/package-mirrors.tsv)
   and the exact `repository`, Composer `name` and registry `channel`
   (`packagist` or `github`) for each permitted package. Restrict CI jobs and
   the release request dispatcher to their existing repository-scoped
   permissions. Keep the App key confined to the publishing Environment.
2. Under **Settings → Rules → Rulesets**, install active tag rulesets with
   `refs/tags/<package-id>/v*` in the canonical repository and `refs/tags/v*` on each approved mirror. Require update and
   deletion restrictions with an empty bypass list while permitting first
   creation. Verify scope, overlapping rules and existing tag compatibility
   before replacing any exact-ref rules. Pin ruleset IDs and revisions from
   an administrative read. Keep existing branch protections and quality gates.
3. Register a private [GitHub App](https://docs.github.com/en/apps/creating-github-apps/registering-a-github-app/registering-a-github-app)
   under `codemonster-ru` with **Only on this account** and the webhook disabled.
   Grant repository **Contents: Read and write** and **Metadata: Read** only.
   [Install the App](https://docs.github.com/en/apps/using-github-apps/installing-your-own-github-app)
   with **Only select repositories** and select exactly the approved package
   mirrors from the controller policy. Exclude the canonical Annabel repository
   and unrelated repositories from the installation.
4. Under **Settings → Environments → annabel-publisher**, select only the
   **Branch** `release-control` in **Deployment branches and tags**. Exclude
   `main` and verify the restriction with the existing reviewer still in place.
   Keep administrator bypass disabled.
   Set the Environment variable `ANNABEL_PUBLISH_APP_CLIENT_ID` to the App's
   Client ID. Generate the App private key and store it only in the Environment
   secret `ANNABEL_PUBLISH_APP_PRIVATE_KEY`. The pinned official GitHub action
   issues a short-lived Contents-write token for the exact planned mirror.
   Canonical tag and Release writes use the canonical repository `GITHUB_TOKEN`.
5. Keep the repository Actions variables `ANNABEL_PUBLISH_ENABLED` and
   `ANNABEL_AUTONOMOUS_PUBLISH_ENABLED` unset while independently verifying
   hosted dispatch, the protected controller, branch-only Environment access,
   App repository scope and tag protection.
   During qualification, verify the minted token through the authenticated
   installation repository listing and confirm it contains only the planned
   mirror. Run that one-time check on `release-control` under the existing
   reviewer gate with the same pinned App action and parameters. The
   qualification job must contain no tag or Release commands. Both publication
   switches stay unset. Reuse earlier hosted tag and Release evidence where
   controls are unchanged.
   After the hosted checks pass and the owner authorizes permanent operation,
   verify that both switches are effectively off, including inherited
   organization variables, and that no Publisher runs are active or queued.
   Remove only the required reviewer and verify that the Environment still
   admits only `release-control` with administrator bypass disabled. Set
   `ANNABEL_AUTONOMOUS_PUBLISH_ENABLED` to `true` at repository scope. Keep the
   legacy switch unset. After activation, follow the approved release plan
   without changing these settings between routine releases.

### Stop and verify

An invalid request, missing CI evidence, changed rules or refs, or partial write
stops the run. Unset `ANNABEL_AUTONOMOUS_PUBLISH_ENABLED` and cancel outstanding
runs if containment is needed. Verify tags, Releases, Latest and Packagist
before resuming. Preserve immutable tags and reconcile any partial publication
before requesting another release. On suspected key exposure, suspend the
installation or revoke the App key and verify the effects before restoring access.

The App key can issue tokens for the entire selected installation. The workflow
requests one mirror per run, subject to the mirror’s repository protections.
Tag protection permits initial creation by authorized writers. Release creation
and writes across repositories are separate operations and can leave partial
state.

## Engineering Compliance Remediation release record

On 2026-12-12 the owner accepted all ten official releases and closed the
initiative in the qualified scope. Twenty of 22 findings were addressed in that
scope. The audit baseline remains 406 requirements, with 12 approved and 394
draft catalog records.

| Official release | Channel |
| --- | --- |
| [API Resource 1.0.1](https://github.com/codemonster-ru/api-resource/releases/tag/v1.0.1) | Packagist |
| [Database 2.4.0](https://github.com/codemonster-ru/database/releases/tag/v2.4.0) | Packagist |
| [HTTP Client 2.0.0](https://github.com/codemonster-ru/http-client/releases/tag/v2.0.0) | Packagist |
| [Logging 2.0.0](https://github.com/codemonster-ru/logging/releases/tag/v2.0.0) | Packagist |
| [Queue 2.0.0](https://github.com/codemonster-ru/queue/releases/tag/v2.0.0) | Packagist |
| [Framework 2.0.0](https://github.com/codemonster-ru/annabel-framework/releases/tag/v2.0.0) | Packagist |
| [Skeleton 2.0.0](https://github.com/codemonster-ru/annabel-skeleton/releases/tag/v2.0.0) | Packagist |
| [Annabel CMS 2.0.0](https://github.com/codemonster-ru/annabel-cms/releases/tag/v2.0.0) | GitHub Releases |
| [SSR Bridge 3.0.0](https://github.com/codemonster-ru/ssr-bridge/releases/tag/v3.0.0) | Packagist |
| [View SSR 3.0.0](https://github.com/codemonster-ru/view-ssr/releases/tag/v3.0.0) | Packagist |

Independent acceptance used the official CMS ZIP and its production Composer
lock. Clean installation and upgrade from CMS 1.1.0 passed on isolated MySQL
8.4.13, including data preservation, the Queue 2.0.0 migration, a no-op migration
rerun, backup restoration and a real worker. View SSR was qualified separately
with SSR Bridge 3.0.0 and the unchanged published View 2.3.1. Target production
deployment and production-specific qualification remain deferred.

- **SEC-04 · PARTIAL.** The old Annabel Actions publication path was closed
  and read-only Split CI was verified. Official stable releases exercised
  protected source and mirror tags and per-run mirror credentials. The link
  between the removed Actions secret and the revoked PAT remains unverified.
  The shared administrative trust boundary and the operating limits above
  remain in effect.
- **SEC-06 · PARTIAL.** The qualified JSON 5xx responses and correlated server
  diagnostics shipped with Framework 2.0.0 and CMS 2.0.0. The private production
  log profile still requires qualification of the sink, access controls,
  retention, transport, redaction and failure handling before production use.
