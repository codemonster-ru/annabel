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

This path remains dormant until the owner approves the trust change and
separately authorizes activation. The existing Publisher policy and settings
remain in force during qualification. The autonomous path publishes stable
versions only. Branch and `dev-main` publication require separate authority.

Put one package admission in `.github/release/request.json` and its detached
signature in `.github/release/request.sig`. The source must already qualify
on protected `main` before the request merges. `request-release.yml` dispatches
`publisher.yml` in `autonomous` mode to `refs/heads/release-control` with the
repository `GITHUB_TOKEN` and `actions: write`. The request job has no mirror
credential. Ordinary merges continue to run read-only Split Packages.

The release custodian signs the exact JSON bytes in SSH namespace
`annabel-release` with the isolated identity `annabel-admission`. Before signing,
the custodian verifies the independently recorded verdicts, SemVer decision,
`composer quality` and dependency resolution for the exact release. Submit
release metadata and receipt hashes only. The signature identifies the
custodian and supplies no human approval. The admission binds the controller
revision and expires within 24 hours.

Publisher checks the signature, source, applicable exact CI runs, live prior
release and dependency refs, manifest and split archive hashes. Composer
constraint resolution and the API compatibility decision are attested by
receipts. Candidate code never runs in the privileged job. Routine releases
advance the previous split and canonical revision, when present. The policy
pins each admitted major to its source SHA. For a qualified move from unrelated
legacy split history it may also pin `legacy_split_transition` to the exact
`version`, `source`, `previous_split` and `split`. Related divergent and older
histories remain blocked. The Publisher requires both destination tags and
Releases, including drafts, to be absent before the first write. The existing
Latest behavior and publication order remain in effect.

### One-time setup after owner approval

1. Establish `release-control` at the independently qualified controller
   revision. Restrict changes to authorized control administrators and confirm
   ordinary development cannot create, update or delete that branch. Keep the
   signer SSH trust roots in `.github/release/allowed_signers` and publication policy
   in `.github/release/policy.json` under that protection. Pin the controller
   branch rule, canonical tag rule and each allowed mirror tag rule. Provision
   the custodian signing identity and verify that ordinary development
   sessions lack access to its signing key.
2. Install active tag rulesets for each allowed package namespace in Annabel and
   each allowed mirror. Include `refs/tags/<package-id>/v*` in the canonical
   rule and `refs/tags/v*` on mirrors. Require update and deletion restrictions
   with an empty bypass list while permitting first creation. Check coverage, existing tags,
   and overlapping rules before replacing any exact-ref rules. Record the full
   rules from an administrative read and pin their repository, ruleset ID and
   revision in the controller policy. The Publisher can check visible rules
   and revision drift using its scoped access. Administrative evidence covers
   fields GitHub withholds from that access.
3. Restrict `annabel-publisher` to the **Branch** `release-control` and verify
   that isolation before removing its required reviewer. Keep administrator
   bypass disabled. Store one fine-grained PAT only as the Environment secret
   `ANNABEL_PUBLISH_TOKEN`. Scope it to the explicitly authorized mirrors with
   Contents read/write and Metadata read. Keep canonical release creation on
   the repository `GITHUB_TOKEN`. Rotate the PAT on expiry or compromise, or
   when the approved mirror scope changes. Repository and organization secret
   scopes must remain free of the publishing PAT.
4. Verify the new dispatch route, controller and signing custody, Environment
   branch isolation and permanent tag scope. Reuse earlier hosted tag and
   Release evidence where the control is unchanged. Record the separate
   authorization before setting `ANNABEL_AUTONOMOUS_PUBLISH_ENABLED` to `true`.
   Keep `ANNABEL_PUBLISH_ENABLED` unset.

### Stop and verify

An invalid admission, missing CI evidence, changed rules or refs, or partial
write stops the publication run. Unset `ANNABEL_AUTONOMOUS_PUBLISH_ENABLED` and
cancel outstanding runs if containment is needed. The custodian verifies the
canonical and mirror tags, Releases, Latest and Packagist and holds subsequent
admissions on any mismatch. Keep published tags immutable. Reconcile a partial
release before submitting a fresh admission.

The proposed trust boundary includes the release custodian, signing key and
controller administrators. Compromise or error within that boundary can admit
an unintended release, and the mirror token has Contents authority within its
selected repositories. Tag rules protect existing refs while permitting first
creation. The Release API still lacks an atomic release creation condition on
an existing tag object. SEC-04 stays `PARTIAL` with legacy credential
attribution unverified. SEC-06 stays `PARTIAL` under its existing private log
qualification.
