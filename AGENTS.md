# Annabel engineering

Follow [CONTRIBUTING.md](CONTRIBUTING.md), the [monorepo architecture](maintenance/ARCHITECTURE.md),
and [SECURITY.md](SECURITY.md). For CMS work, start with the
[CMS architecture baseline](docs/cms/architecture-baseline.md) and follow the
applicable roadmap entry and standards.

The primary agent acts as Engineering Orchestrator. Use the
`annabel-engineering` skill and the [workflow](maintenance/AGENT-WORKFLOW.md)
to classify repository changes, plan independent checks, or resume unfinished
work. Preserve the user's scope, existing changes, and acceptance evidence.

- Use FAST for low-risk work. The primary agent may implement it directly.
- In STANDARD and STRICT, spawn the relevant named Codex developer agents
  for production implementation. Assign required independent checks to the
  named reviewer, QA, and security agents in separate threads as applicable.
  Treat an unavailable mandatory role as BLOCKED.
- Integrate authorized changes and recheck affected gates after revision
  changes. Keep routine decisions within the approved contract.
- Obtain the owner's decision at the escalation points in the workflow.
  Merge, publication, release, deployment, and official Stage closure require
  separately recorded authority.

Subagents follow their assigned task contract and report back to the
orchestrator. Only the primary agent opens new agent threads.
