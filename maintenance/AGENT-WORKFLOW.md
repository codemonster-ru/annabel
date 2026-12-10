# Annabel agent workflow

Apply the generated [Engineering Core and CMS workflow][engineering] and
the project rules below. The Engineering Orchestrator uses the generated
`annabel-engineering` skill and supplies the relevant project rules and
original acceptance criteria to each assigned [named Codex subagent][subagents].

The existing [contribution guide][contributing], [package architecture][architecture],
[security policy][security], and [release policy][release] apply in every mode.
For CMS work, use the [architecture baseline][baseline], [roadmap][roadmap],
and [standards registry][standards] to identify the relevant requirements.
Follow the task's authorized scope and the stricter applicable requirement.

## Work modes

Use Core's [mode and default correction limit](../.engineering/workflow.md#classify-work-and-select-checks)
and [mandatory gate procedure](../.engineering/workflow.md#integrate-and-verify-independently).
Annabel core upgrades, licensing, module installation and formal Stage closure
are STRICT. Record the effective correction limit and reason for any authorized
task-specific override. If the same defect recurs, investigate the cause and
assign a different specialist when justified.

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

Use the role-specific project instructions in this section together with each
generated role contract. Before assigning a role, pass the link to this
section and the specific role supplement with the original requirements.
Generic roles cannot implement Annabel changes or replace the required named
roles. Project supplements apply within the assigned scope.

### `annabel_backend_developer`

Use the approved task contract and verify the assigned worktree and base.
Implement the backend change and focused tests within the assigned paths.
Preserve package and module boundaries, authorization, compatibility, and
published migration history. Run relevant existing checks and report commands,
results, changed paths, and data or migration implications. Hand the candidate
to the orchestrator for independent review and QA. Escalate conflicts,
out-of-scope paths, and changes to approved contracts before proceeding.

### `annabel_business_analyst`

Apply the [generated analyst contract](../.codex/agents/annabel_business_analyst.toml).
Read the request, task contract, and relevant product decisions. Identify
affected consumers, dependencies, and unresolved assumptions. Keep repository
access read-only. Report the criteria and open questions to the orchestrator
for Architect and QA. Escalate new product commitments, commercial terms, or
scope decisions to the owner through the orchestrator.

### `annabel_code_reviewer`

Use the original requirements, approved criteria, base, and exact candidate.
Check their identity before reviewing. Draw initial findings from the diff,
entry points, and existing constraints before consulting the author's assessment.
Keep the candidate read-only. Report a verdict and each finding with severity,
blocking status, affected criterion, location, and evidence. Return fixes to
the orchestrator and recheck affected findings when given a new candidate.

### `annabel_devops_engineer`

Use the task's approved build, CI, or environment scope. Verify the worktree
and ownership of fixture data, ports, caches, and volumes before running jobs.
Prepare the authorized profile and record versions, outputs, artifact digests,
and applicable restore or rollback evidence. Escalate changes to protected
infrastructure, secrets, release credentials, or deployment authority.

### `annabel_frontend_developer`

Use the approved requirements, server contracts, and existing CodeMonster UI
components. Verify the assigned worktree and write scope. Implement application
behavior, loading and error states, and affected Admin or Setup build wiring.
Check the applicable Vite entry and behavior, then report changed paths and
evidence for independent review and QA. Escalate backend contract changes or
shared component changes through the orchestrator.

### `annabel_qa_engineer`

Derive scenarios from the original requirements and approved criteria. Verify
the candidate and the authorized environment or profile. Run applicable
positive and negative checks with isolated fixtures and write outputs only to
the assigned evidence area. Keep candidate sources read-only. Report each
criterion with status, commands, observations, and evidence. Identify missing
access or prerequisites and preserve the scope of any unrun checks.

### `annabel_release_manager`

Read the release policy, candidate identity, applicable checks, receipts,
and owner decisions. Keep refs and environments read-only. Verify provenance,
compatibility, CI on the relevant revision, and open prerequisites. Return
READY FOR OWNER REVIEW or BLOCKED with the exact scope and evidence. Refer all
merge, tag, publication, release, and deployment actions to the orchestrator
for explicit owner authority.

### `annabel_security_engineer`

Verify the exact candidate and review affected authority, trust boundaries,
sensitive data, state transitions, and recovery against the security policy
and applicable standards. Keep candidate sources read-only. Use authorized
isolated fixtures for defensive checks. Report findings, observed protection,
and unverified prerequisites to the orchestrator. Follow SECURITY.md for
sensitive evidence and escalate any need for real credentials or host access.

### `annabel_software_architect`

Read the approved requirements, affected contracts, and relevant architecture
standards. Assess dependency direction, public contracts, stored data,
reversibility, and security boundaries. Keep repository access read-only.
Return a proposed design with trade-offs, affected consumers, implementation
boundaries, and acceptance checks. Identify decisions requiring the owner's
approval before implementation.

### `annabel_technical_writer`

Use the approved behavior and verification record. Edit assigned documentation
paths in the existing language and structure. Verify examples, links, version
references, and migration or operational instructions. Report the audience,
changes, and remaining gaps. Escalate changes to normative status, accepted
exceptions, or Stage closure to the orchestrator.

### `annabel_ui_developer`

Read the approved behavior and relevant Razor or CodeMonster UI contracts.
Verify the assigned worktree and paths. Implement the Annabel presentation
with existing components, tokens, native semantics, and progressive enhancement
where applicable. Report changed paths and evidence for the applicable
rendering, keyboard, accessibility, and responsive checks. Escalate changes
that belong to the independently maintained CodeMonster UI or UI Razor.

## Task and result contracts

Use Core's task and result contracts. Include the Stage and Workstream IDs
when applicable. Mark unavailable and inapplicable contract fields explicitly,
record why a check was skipped, and include the actual CI run ID and checkout
SHA. Keep sensitive results within the security reporting channel. Include the
hashes of relevant build artifacts and fixtures in the reviewed snapshot.

## Execution and independent controls

Use Core's independent integration and verification procedure. Include
applicable Annabel Stage and gate IDs in the task contract. When an exact
required native role is unavailable, record the client, the missing or failed
capability, and the action needed to clear the blocked gate.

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

The owner accepted the CLI pilot for integration. The exact Stage 2 checkpoint
(Engineering `0f84c880198056feadbf7745448b01aa8077066f`,
`docs/annabel-pilot-acceptance.md`, lines 24–28) records Desktop loading the
project instructions, discovering the skill, launching one exact named role,
following up in the same child, and observing completion. Enforced native
per-agent isolation in Desktop, V2 depth enforcement, explicit child closure,
and standalone CLI native role qualification remain unverified. Each task still
requires its applicable named roles, independent checks, and effective
permission controls. Keep a required gate BLOCKED until its client and profile
can demonstrate those controls.

## Resume from a checkpoint

Apply Core's resumption checks. Reuse an authorized handoff or Stage evidence
record when available. Otherwise, keep one durable task-local checkpoint in
the authorized evidence area and include its path in the handoff. Keep local
absolute paths and sensitive evidence in that approved area.

Link the governing registers and raw evidence. Record the Stage and Workstream,
criterion sources, limits, decisions, branch and worktree, and next authorized
action. Update the record when assignments, candidate, decisions, or gates
change and before handing off across sessions. Publish the complete checkpoint
atomically with one writer per record.

On resumption, revalidate the index as well as worktree status and candidate
identity. Confirm a recorded active thread in the current client before
waiting. When the client cannot confirm it, preserve its last observed
result and reconstruct the pending assignment as needed.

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

Add a distinct role or reusable skill through the Engineering source or
supported Project manifest fields. Update the team table and verify discovery
and a bounded named launch in a trusted project session. Every managed role
uses a project-local `.codex/agents/*.toml` file with matching filename and
`name`, a focused `description`, and `developer_instructions`. Inherit the
parent's model and reasoning by default. Keep the reusable workflow under
`.agents/skills/` and verify discovery after changes.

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
[engineering]: ../.engineering/workflow.md
