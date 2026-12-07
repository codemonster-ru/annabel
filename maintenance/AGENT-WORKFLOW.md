# Annabel agent workflow

The primary Codex agent is the Engineering Orchestrator. It owns task
decomposition, assignments, integration, and the evidence package for
acceptance. The project roles run as named [Codex subagents][subagents].
The `annabel-engineering` skill guides the orchestrator through this workflow.

The existing [contribution guide][contributing], [package architecture][architecture],
[security policy][security], and [release policy][release] apply in every mode.
For CMS work, use the [architecture baseline][baseline], [roadmap][roadmap],
and [standards registry][standards] to identify the relevant requirements.
Follow the task's authorized scope and the stricter applicable requirement.

## Work modes

| Mode | When it applies | Execution and checks | Correction limit |
| --- | --- | --- | --- |
| FAST | A small, low-risk change with a clear scope. | The orchestrator may implement it. Assign specialists only for concrete tasks. Run the required targeted checks. | 2 |
| STANDARD | Ordinary functional work within approved contracts. | Named implementers own production changes. Independent Code Reviewer and QA Engineer verify the candidate. Add other roles as needed. | 3 |
| STRICT | Architecture, security, public contracts, migrations, core upgrades, licensing, module installation, critical subsystems, or formal Stage closure. | Named implementers own production changes. Independent Code Reviewer and QA Engineer, Security Engineer for affected security controls, and every other applicable specialist cover the approved gate matrix. | 5 |

Set the mode and effective correction limit in the task contract. The initial
limits are defaults that can be configured per task within its authority.
Record the reason for an override and keep the count when resuming. Count
each round that returns an integrated candidate for correction and requires
reverification. If the same defect recurs, investigate the underlying cause
before the next correction and assign a different specialist when justified.
At the limit, escalate unresolved blockers with their evidence and the next
decision needed. Acceptance still requires every mandatory gate.

## Team

| Role | Native name | Input, responsibility, and handoff |
| --- | --- | --- |
| Engineering Orchestrator | Primary agent | Classify the request, issue contracts, schedule, integrate, and collect independent verdicts. Send the evidence package and reserved decisions to the owner. |
| Business Analyst | `annabel_business_analyst` | Read the request and product decisions. Give Architect and QA observable criteria and open questions. Escalate new product or commercial commitments. |
| Software Architect | `annabel_software_architect` | Evaluate dependencies, contracts, data, and recovery. Give implementers a scoped design and QA applicable checks. Escalate departures from approved architecture or contracts. |
| Backend Developer | `annabel_backend_developer` | Implement assigned PHP, persistence, or backend behavior and focused tests. Hand off data, compatibility, and migration implications with the candidate. |
| Frontend Developer | `annabel_frontend_developer` | Implement assigned Admin or Setup behavior and build integration using existing UI components. Hand off affected entry points and observable checks. |
| UI Developer | `annabel_ui_developer` | Implement assigned Annabel presentation, component usage, and accessible behavior. Escalate changes to upstream CodeMonster UI or UI Razor as separate work. |
| Code Reviewer | `annabel_code_reviewer` | Independently assess the pinned candidate and report findings and a verdict. Send required corrections to the author through the orchestrator. |
| QA Engineer | `annabel_qa_engineer` | Derive acceptance scenarios from the requirements, exercise the candidate, and report criterion-level evidence and gaps. |
| Security Engineer | `annabel_security_engineer` | Independently assess affected authority, data, trust, and recovery with defensive checks. Route sensitive evidence under the security policy. |
| DevOps Engineer | `annabel_devops_engineer` | Prepare authorized CI, reproducible builds, and isolated environments. Hand off profile details, artifact identity, and applicable recovery evidence. |
| Release Manager | `annabel_release_manager` | Reconcile exact artifact, CI, compatibility, and owner decisions. Return READY FOR OWNER REVIEW or BLOCKED and identify release prerequisites. |
| Technical Writer | `annabel_technical_writer` | Document verified behavior in the assigned files. Report checked examples and gaps. Record normative decisions only after the owner has made them. |

Analysts, architects, reviewers, and release assessors examine source and
evidence in read-only scope. Implementers, Technical Writer, and DevOps write
only in assigned paths. QA and Security preserve the candidate and write test
outputs to the authorized evidence area. Each subagent returns a result to
the orchestrator, who owns further assignments and scope changes.

## Task and result contracts

Use structured messages in the native agent threads. A task contract includes
these fields, with unavailable or inapplicable values stated explicitly.

| Field | Contents |
| --- | --- |
| Task | Stable ID, mode, Stage and Workstream if applicable, and correction limit. |
| Authority | Owner decisions, allowed operations, escalation conditions, and reference to the original request. |
| Inputs | Original requirements, approved criteria and gate IDs, relevant standards, dependencies, and execution profile. |
| Assignment | Exact native role, bounded objective, read and write paths, worktree, required outputs, and completion conditions. |
| Revision | Base commit and candidate identity for a later assignment against a candidate. |

Each result identifies the task, role and native thread, revision and execution
profile observed, changed files, status by criterion, commands and observations,
evidence references, findings, and open prerequisites. Use existing acceptance
record statuses or, where they are unspecified, PASS, PARTIAL, FAIL, NOT TESTED,
or BLOCKED. Explain skipped steps and distinguish missing evidence from an
observed failure. Keep sensitive results within the security reporting channel.

Pin a candidate to a commit and verify clean inputs, or record the base commit
and a SHA-256 manifest of the reviewed source snapshot. Include staged and
unstaged changes, relevant untracked files, deletions, and file modes in the
snapshot, plus the hashes of build artifacts and fixtures where required.
For CI, record both the run ID and the checkout SHA actually tested. A check
transfers to a later revision only when its relevant inputs are proven identical
and the applicable gate permits it. Rerun affected checks after integration,
correction, or a change to the checked profile.

## Execution and independent controls

1. Establish authority, base, mode, criteria, and applicable Stage and gate IDs.
   Resolve only decisions reserved for the owner before the affected work.
2. Assign scoped work. Give QA the original requirements to derive scenarios
   independently. Record dependencies and file ownership before edits.
3. Collect and integrate authorized outputs. Check the actual diff against
   scope, then freeze the candidate for independent verification.
4. Give each required named verifier the original requirements, approved
   criteria, exact candidate, and relevant profile in a separate thread.
   Use fresh context or withhold the author's assessment until the verifier has
   made its initial findings. Keep the candidate stable during the checks.
5. Return blocking findings to an authorized implementer. After correction,
   issue the new candidate to affected independent verifiers and preserve the
   earlier results against their original revision. The author and orchestrator
   cannot supply the independent verdict on a candidate they implemented.
6. Deliver a report with gate status, all findings, evidence, and any owner
   decision. A mandatory role unavailable by exact native name makes its check
   BLOCKED. Record the client, the failed or missing capability, and the needed
   action. A generic agent or a role-played answer cannot fill that check.

### Findings

Retain the severity and identity from an applicable standard or existing
[security][security-register] or [technical debt][debt-register] register.
Use these impact levels for other findings. Record severity and blocking
status separately.

| Severity | Impact | Acceptance effect |
| --- | --- | --- |
| CRITICAL | Severe security, data integrity, safety, or availability failure. | Blocks acceptance. |
| HIGH | Material regression, broken supported contract, or failed security or recovery control. | Blocks acceptance. |
| MEDIUM | Bounded correctness, coverage, or maintainability problem. | Blocks when it prevents a mandatory criterion, violates an approved contract, or leaves material correctness unverified. State which requirement is affected. |
| LOW | Minor defect with limited impact. | Advisory by default. A demonstrated mandatory criterion violation always blocks. |
| INFO | Evidence, follow-up, or preference with no failed requirement. | Advisory. |

Each finding names the affected file or behavior, evidence, impact, and the
condition for resolution. Report advisory findings with their disposition.
Stylistic preferences without a binding requirement stay advisory. Record
owner exceptions with their exact scope, original result, and decision.

## Engineering authority

The owner grants standing authority for routine Annabel work within the
approved roadmap, architecture, public contracts, and engineering procedures.
Follow narrower task instructions where they apply. Use the standing authority
for in-scope operations without requesting another approval.

- Create working branches and Git worktrees. Assign named specialists,
  implement changes and fixes, and create commits.
- Push working branches, open pull requests, run and await CI, and carry out
  independent review and required re-verification.
- Merge verified pull requests into `main` after all mandatory Quality Gates
  pass. The authority includes ordinary CI and Split Packages runs directly
  triggered by the authorized integration.
- Synchronize local repositories, safely clean up completed branches and
  worktrees, and update checkpoints and evidence.
- Admit, install, and update first-party CodeMonster themes and modules in
  local development and test environments. Apply the existing safeguards,
  artifact integrity checks, required independent reviews, and tests.

Before merging, verify the current pull request head and base and confirm that
the mandatory gate evidence applies to the integration. Use the normal merge
path with branch protection, required checks, and system safety controls in force.
Inspect the expected effects of the merge and any workflows it triggers.
Obtain separate owner authority before a merge that would publish a release,
change permissions, or cause any other effect outside the authorized scope.

After merging, verify the resulting `main` and the status of directly triggered
CI and Split Packages before synchronizing the local repository. Confirm the
scope of cleanup and preserve recoverable commits and relevant evidence before
deleting completed refs or removing worktrees. Protect existing user changes,
security controls, tests, and raw evidence.

Escalate unresolved blockers and scope or authority expansions. Obtain a
separate owner decision before changing product requirements, approved
architecture, or public contracts, granting exceptions to mandatory
requirements, or weakening security controls. Third-party extensions,
production, commercial distributions, and official Stage 10 qualification
require separate owner authority. The owner also decides official acceptance,
admission outside the standing local first-party authorization, Stage closure,
creation of package tags, commercial and public releases, production
deployment, and irreversible actions outside the agreed scope.

## Thread and worktree ownership

- [Project configuration][config-schema] budgets three child threads. V1
  counts child threads. V2 counts the primary and three child threads. The
  backend can also depend on the session's model, so confirm the effective
  limit on the client in use.
- Only the orchestrator delegates. Include this boundary in each assignment.
  V1 enforces `max_depth = 1`. V2 ignores this key. In V2, treat one level as
  a workflow rule, check the observed parent-child relationships, and stop
  any nested work. A task that requires enforced depth stays BLOCKED until
  the client or an approved runtime control demonstrates that enforcement.
- Schedule only the roles needed for the current phase. Collect each result
  and record its thread and evidence. Close completed threads when the
  client exposes this operation. Some backends reclaim completed slots
  automatically. Record observed release or reuse, and keep explicit closure
  unverified when unavailable. If completed work still consumes capacity,
  checkpoint the task and resume in a fresh supported session. Keep a thread
  available for a bounded follow-up only while capacity permits.
- Before writes, confirm the worktree root, HEAD, branch, status, and allowed
  paths for every author. Assign one active writer per worktree. Parallel
  writers require separately verified writable worktrees with disjoint
  ownership or an explicit integration order. Use serial writes when the
  client cannot bind agents to separate writable trees. Integrate and verify
  changes on a separate integration branch or worktree after checking the diff.
- Keep user changes in their original checkout unless the user approves an
  explicit transfer. Isolate fixture databases, ports, mounts, and generated
  outputs. Serialize `composer test:ecosystem` when sharing the fixed
  `/tmp/annabel-skeleton-acceptance` scratch tree, and verify it is disposable
  before the [preparation script][ecosystem] cleans it.
- Role prompts and path contracts govern behavior. For enforced read-only
  verification, use a read-only session or a protected source snapshot with
  separately writable test and evidence paths. Subagents inherit the
  parent's sandbox and approval policy. Confirm write scopes and credential
  boundaries in the effective runtime before relying on them.

## Client qualification

Start a fresh trusted project session after installing or changing the
configuration. The Annabel CLI pilot qualified Codex 0.173.0-alpha.4.1
with a scoped read-only verifier and a one-file author profile. The
standalone CLI 0.153.2 named-profile probes did not meet the pilot's read
and write boundary. Verify the effective client and sandbox before
assigning work with mandatory isolation requirements.

Record the client and root session ID. When child UUIDs are unavailable,
record the native child references and scope them to that root session.

The owner accepted the CLI pilot for integration. Track Desktop GUI
compatibility as a follow-up operational check and record its observed
status. Each task still requires its applicable named roles, independent
checks, and effective permission controls. Keep a required gate BLOCKED
until its client and profile can demonstrate those controls.

## Resume from a checkpoint

The orchestrator owns the checkpoint. Reuse an authorized task handoff or
Stage evidence record when it already holds this information. Otherwise use
one task-local checkpoint in a durable, authorized engineering evidence area
and put its path in the handoff. Link to the governing registers and raw
evidence. Keep local absolute paths and sensitive evidence in that approved
area.

Record the task ID, Stage and Workstream, requirement source and exact
criteria, mode, correction count and limit, assigned roles and observed
thread states, current phase, decisions and their scope, base and candidate
identity, branch and worktree paths, allowed operations and paths, completed
checks with their evidence and profiles, findings and blockers, and the next
authorized action. Update the record when assignments, candidate, decisions,
or gates change and before handing off across sessions. Publish a complete
record atomically when keeping it as a file, with one writer per checkpoint.

In the new session, read the checkpoint and governing instructions first.
Resolve paths against the actual repository, compare HEAD, branch, index,
status and the snapshot or artifact digest, and check that approvals,
standards and evidence still apply. Mark changed inputs stale and replan
affected checks. Confirm a recorded active thread in the current client
before waiting for it. If the client cannot confirm it, preserve its last
observed result and reconstruct the pending assignment as needed. Resume
with the next action whose preconditions and authority still hold.

## Stage and release evidence

Map every applicable gate to the existing Stage, Workstream, or acceptance
criterion and cite its authority. Run the existing [contribution checks][contributing]
and any profile-specific checks that the gate requires. For a release
candidate include [release checks][release], dependency and archive identity,
and the actual environment exercised. Report rehearsal as a rehearsal.
Official verification uses the approved candidate, procedure, and profile.

For module and extension work, use the existing [operator admission][admission]
and [lifecycle procedure][lifecycle]. A receipt must come from the applicable
authorized operation. Preserve historical evidence and distinguish CI,
local verification, rehearsal, official qualification, and the owner's
closure decision. Follow the [Stage 10 checkpoint][stage-checkpoint] and the
roadmap for current status and any required authorization to resume work.

## Add a role or skill

Add a role only for a distinct responsibility that the current roles cannot
cover. Use a project-local `.codex/agents/*.toml` file with a unique matching
filename and `name`, a focused `description`, and `developer_instructions`.
Update the team table and verify discovery and a bounded named launch in a
trusted project session. Inherit the parent's model and reasoning by default.
Use a project skill under `.agents/skills/` for a distinct reusable procedure
and document when it applies. Verify skill discovery and keep shared rules
at their existing source.

## Examples

- **FAST.** Fix a broken documentation link and verify the link and diff.
- **STANDARD.** Correct an empty Admin list within its current server contract.
  Assign the change to Frontend Developer and give Code Reviewer and QA
  Engineer the original empty-state and keyboard acceptance criteria.
- **STRICT.** Change an ANN-007 writer fence only after the applicable design
  decision. Assign implementation and independently verify permissions,
  denial, data continuity, and recovery in the authorized profile.

[subagents]: https://learn.chatgpt.com/docs/agent-configuration/subagents
[config-schema]: https://learn.chatgpt.com/docs/config-schema.json
[contributing]: ../CONTRIBUTING.md
[architecture]: ARCHITECTURE.md
[security]: ../SECURITY.md
[release]: RELEASE.md
[baseline]: ../docs/cms/architecture-baseline.md
[roadmap]: ../docs/cms/development-roadmap.md
[standards]: ../docs/cms/standards-registry.md
[security-register]: ../docs/cms/security-register.md
[debt-register]: ../docs/cms/technical-debt-register.md
[admission]: ../docs/cms/module-admission.md
[lifecycle]: ../docs/cms/extension-lifecycle-standard.md
[stage-checkpoint]: ../docs/cms/stage-10-checkpoint.ru.md
[ecosystem]: ../tools/prepare-ecosystem.php
