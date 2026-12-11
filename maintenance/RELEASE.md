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
  Releases. Mirror branches stay at their previously authorized revisions.
  Verify the matching mirror tag, Release and registry version afterward.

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

## Publisher setup and transition

Keep the repository variable `ANNABEL_PUBLISH_ENABLED` unset until the new
workflow has been accepted, the environment is verified and the legacy writer
is retired.

1. Before transition, record the mirror heads, tags and registry versions.
   Stop new legacy publishing operations and check pending, queued and active
   Split runs. Identify the old mirror credential with its issuer. Check
   dependencies and agree the revocation and recovery plan with the owner.
2. At the authorized cutover, finish or stop legacy writer runs and remove
   repository-level `MONOREPO_SPLIT_TOKEN`. Revoke the old credential at its
   issuer after confirming the consequences. Removing a stored secret alone
   cannot revoke a credential already available to a queued or running job.
   Confirm that old reruns and tag jobs have lost their publishing path.
3. In **Settings → Environments**, configure `annabel-publisher` with required
   reviewer `KolesnikovKirill`. Select **Branch** `main` in **Deployment
   branches and tags**. Disable administrator bypass and allow the approved
   same-account confirmation. Verify these settings before storing a secret.
4. Put the new scoped mirror credential in `ANNABEL_PUBLISH_TOKEN` **only** in
   `annabel-publisher`. The credential must have write access to the authorized
   mirrors. Keep it out of repository and organization secret scopes used by
   this repository. Leave the old credential revoked.
5. Verify the distribution change on the merged commit and compare mirror
   heads, tags and registry refs with the baseline. Complete independent
   qualification on isolated targets. After separate owner authorization for
   activation, set `ANNABEL_PUBLISH_ENABLED` to `true` in **Settings →
   Secrets and variables → Actions → Variables**.

If recovery is needed, unset the activation variable and stop outstanding
publishing runs. Keep Split validation active and the legacy credential
revoked. Resume distribution through an approved Publisher run after the
cause and current refs are checked.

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
