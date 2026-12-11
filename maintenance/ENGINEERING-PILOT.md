# CodeMonster Engineering pilot in Annabel

## Scope and baseline

The pilot starts from Annabel commit
`cfbda4d9e4245aca9f50d30d3ffa7046e0d371cb`. The [Project manifest][manifest]
selects CMS and records the existing role and skill names. The [generated
lock][lock] records the exact Engineering source commit, version, digest, and
generated paths. The [generated workflow][engineering] contains Core and CMS
requirements. The [Annabel workflow][project] remains the authority for
project-specific rules and local scopes.

The pilot covers engineering configuration and its evidence. The owner
authorized a configuration pull request. Merging it, changing product code or
the product roadmap, publishing packages, and closing a product Stage remain
outside the pilot scope.

## Migration map

The evidence column identifies the check for each preserved rule. Native
behavior and acceptance still require the corresponding observed results.

| Baseline rule | New source | Layer | Preservation check |
| --- | --- | --- | --- |
| Root orchestration, original scope, exact roles and candidate | Generated `AGENTS.md`, Engineering workflow, Project manifest | Core / Project | Read generated documents and compare effective startup instructions with the project document list. Exercise a fresh trusted session. |
| FAST, STANDARD, STRICT and default limits 2, 3, 5 | Engineering workflow and [Annabel mode rules][modes] | Core / CMS / Project | Compare triggers and limits. Verify correction counting, impact escalation, scoped override, and missing-role behavior on fixtures. |
| Named team, responsibilities and read/write boundaries | Generated role TOMLs and [Project team and role supplements][team] | Core / CMS / Project | Verify exact filename/name pairs and compare every supplement with its baseline role. Confirm exact role discovery, task scope and candidate write boundaries in the effective runtime. |
| Engineering skill and one-level orchestration | Generated `annabel-engineering` skill and Engineering workflow | Core / Project | Verify skill discovery from the generated path. Compare role map to the manifest and verify the actual parent-child relationships. |
| Task and result contracts | Engineering workflow and [Annabel task rules][contracts] | Core / Project | Check task ID, mode, owner authority, worktree, revision, Stage, Workstream, gates, environment and evidence against fixture results. |
| Independent execution, original requirements, correction and re-verification | Engineering workflow and [Annabel independent controls][controls] | Core / Project | Exercise separate named author, Reviewer and QA with the same candidate. Verify stale evidence is invalidated when its inputs change. |
| Finding severity and blocking effects | [Annabel finding rules][findings] | Project | Compare severity and disposition to baseline. Keep the original result, exception scope and owner decision visible. |
| Standing authority and decisions reserved to the owner | [Annabel engineering authority][authority] | Project | Byte-compare the authority section against the baseline. Verify existing external links continue to resolve to the stable anchor. |
| Capacity, depth limits, role completion and worktree ownership | Generated Codex config, Engineering workflow, [Annabel thread rules][threads] | Core / Project | Compare effective configuration values. Observe slot use, follow-up, terminal state or explicit close, no nested work, and isolated write scopes. V2's workflow rule requires separate evidence when technical enforcement is mandatory. |
| Fixture isolation and ecosystem serialization | [Annabel thread rules][threads] and the existing [ecosystem preparation script][ecosystem] | Project | Compare named scratch location and safeguards. Verify fixture paths and existing script are preserved. |
| Trusted client setup and historical CLI qualification | [Annabel client qualification][client] | Project | Verify prior qualification language remains intact. Perform the new smoke on the generated bundle and keep prior evidence scoped to its exact profile. |
| Checkpoint and resumption | Engineering workflow and [Annabel checkpoint rules][resume] | Core / Project | Restore a fixture from its checkpoint, compare candidate/profile and permissions, preserve prior evidence and rerun affected gates. Keep historical records byte-identical. |
| Stage, Workstream, qualification, admission and lifecycle | CMS workflow, [Annabel evidence rules][evidence], [CMS baseline][cms], [roadmap][roadmap], [standards registry][standards] | CMS / Project | Compare applicable authorities and source paths against baseline. Verify protected records are byte-identical. No result or exception is reassigned to the pilot. |
| Contribution, security and package architecture | [CONTRIBUTING][contributing], [SECURITY][security], [package architecture][architecture] | Project | Byte-compare documents and confirm applicable checks and ownership boundaries remain in force. |
| Git, package splits, release checks and publication authority | Engineering workflow, [release policy][release], [split workflow][split], [mirror registry][mirrors] | Core / Project | Compare workflow and script trees to baseline, verify the PR branch and all event triggers, and confirm no package tag, workflow dispatch or merge is part of the pilot. |
| Criteria, severity, owner decisions and official readiness | [Annabel findings][findings], [Annabel authority][authority], [Stage 10 checkpoint][stage-checkpoint] | Project | Read the official records at the baseline and byte-compare the candidate copies. Preserve accepted scope, open items and exception dispositions. |
| Role additions and workflow skill updates | Engineering source and [Annabel role and skill change procedure][roles] | Core / Project | Confirm generated files are produced by an identical re-render and future changes use supported source or manifest fields. |
| Existing mode examples | [Annabel examples][examples] | Project | Confirm the original examples remain illustrative and only the owner can authorize their product scope. |

The contribution guide links to the stable [Annabel workflow][project]. The
Stage 10 [checkpoint][stage-checkpoint] and [acceptance matrix][stage-matrix]
retain their links to the stable [engineering authority][authority] anchor.
The native skill name remains `annabel-engineering`. Existing role names are
mapped as follows.

| Baseline native ID | Engineering role | Layer | Preservation check |
| --- | --- | --- | --- |
| `annabel_backend_developer` | `backend-developer` | CMS / Project | Compare PHP, persistence, authorization, compatibility and published migration constraints in the supplement. |
| `annabel_business_analyst` | `business-analyst` | Core / Project | Compare read-only behavior, observable criteria and escalation of product commitments, commercial terms and scope. |
| `annabel_code_reviewer` | `code-reviewer` | Core / Project | Compare exact base and candidate, read-only work, pre-author findings and review disposition. |
| `annabel_devops_engineer` | `devops-engineer` | Core / Project | Compare owned fixture data, ports, caches, volumes, reproducibility, rollback and protected infrastructure. |
| `annabel_frontend_developer` | `frontend-developer` | CMS / Project | Compare Admin and Setup, existing components, Vite wiring, approved server contracts and loading or error states. |
| `annabel_qa_engineer` | `qa-engineer` | Core / Project | Compare read-only candidate, positive/negative fixture checks and criterion-specific evidence. |
| `annabel_release_manager` | `release-manager` | Core / Project | Compare read-only refs and environments, exact artifact, separate authority and readiness verdict. |
| `annabel_security_engineer` | `security-engineer` | Core / Project | Compare read-only candidate, authorized defensive fixtures, `SECURITY.md` and escalation of real credentials or host access. |
| `annabel_software_architect` | `software-architect` | Core / Project | Compare read-only review, contracts, dependency direction, reversibility and owner decisions. |
| `annabel_technical_writer` | `technical-writer` | Core / Project | Compare scoped docs, verified examples, exceptions and escalation of formal Stage closure. |
| `annabel_ui_developer` | `ui-integration-developer` | CMS / Project | Compare CodeMonster UI and UI Razor boundaries, tokens, progressive enhancement, rendering, keyboard and responsive checks. |

## Protected product records and triggers

The [Stage 10 checkpoint][stage-checkpoint] and [product roadmap][roadmap]
govern the scope and status of product acceptance. Stage 10 is closed in its
approved isolated area and Feature Freeze remains in force. The W9 failed
rows and their exact owner exception remain distinct. Deferred commercial
checks and external deployment retain their original unverified status.
Stage 11's closure is scoped to the owner's accepted preparation and isolated
verification. The pilot neither reopens nor extends these records.

Annabel's [Tests][tests-workflow] and [Commit subjects][subjects] workflows
remain part of repository CI. [Split Packages][split] responds to authorized
main pushes, tags and manual dispatch, not the configuration PR. The release
policy and package mirror registry are retained. Historical evidence and
checkpoint paths, the product docs, and the CI definitions and scripts stay
outside the configuration diff.

## Qualification order and measurements

1. In a fresh trusted session attached to the candidate, bind evidence to its
   commit, generated role path and lock digest. Observe root instructions,
   skill discovery, exact role registration, native child launch, result
   return, follow-up on the same thread, and termination. Startup evidence
   must distinguish the generated role from a global role or the old bundle.
2. After native qualification, use disposable fixtures for FAST,
   STANDARD and STRICT. Verify correct mode selection, separate authorship and
   verification, parallel checks where available, a rejected verdict and
   correction cycle, and candidate-specific evidence.
3. Exercise the missing-role, checkpoint, write-boundary, nested-delegation,
   stale-evidence and rollback criteria. Track actual child starts, elapsed
   time, re-checks, overlap and duplicated operations for each scenario.
4. Obtain independent architecture, code and QA decisions on the exact
   candidate, compare all preserved paths, and record protected provenance
   and CI against their actual tested SHAs. Present the results for owner
   acceptance.

An unavailable native gate is BLOCKED. Later scenarios retain NOT TESTED
until exercised. Existing Annabel product acceptance is reported separately.

[manifest]: ../.engineering/project.json
[lock]: ../.engineering/lock.json
[engineering]: ../.engineering/workflow.md
[project]: AGENT-WORKFLOW.md
[modes]: AGENT-WORKFLOW.md#work-modes
[team]: AGENT-WORKFLOW.md#team
[contracts]: AGENT-WORKFLOW.md#task-and-result-contracts
[controls]: AGENT-WORKFLOW.md#execution-and-independent-controls
[findings]: AGENT-WORKFLOW.md#findings
[authority]: AGENT-WORKFLOW.md#engineering-authority
[threads]: AGENT-WORKFLOW.md#thread-and-worktree-ownership
[client]: AGENT-WORKFLOW.md#client-qualification
[resume]: AGENT-WORKFLOW.md#resume-from-a-checkpoint
[evidence]: AGENT-WORKFLOW.md#stage-and-release-evidence
[roles]: AGENT-WORKFLOW.md#add-a-role-or-skill
[examples]: AGENT-WORKFLOW.md#examples
[ecosystem]: ../tools/prepare-ecosystem.php
[cms]: ../docs/cms/architecture-baseline.md
[roadmap]: ../docs/cms/development-roadmap.md
[standards]: ../docs/cms/standards-registry.md
[stage-checkpoint]: ../docs/cms/stage-10-checkpoint.ru.md
[stage-matrix]: ../docs/cms/stage-10-acceptance-matrix.ru.md
[contributing]: ../CONTRIBUTING.md
[security]: ../SECURITY.md
[architecture]: ARCHITECTURE.md
[release]: RELEASE.md
[split]: https://github.com/codemonster-ru/annabel/blob/cfbda4d9e4245aca9f50d30d3ffa7046e0d371cb/.github/workflows/split.yml
[tests-workflow]: ../.github/workflows/tests.yml
[subjects]: ../.github/workflows/commit-subjects.yml
[mirrors]: ../.github/scripts/package-mirrors.tsv
