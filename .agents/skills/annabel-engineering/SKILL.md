---
name: annabel-engineering
description: Coordinate Annabel implementation, independent acceptance, or task resumption using project-specific agents and Quality Gates. Use for Annabel repository engineering tasks that need mode selection, delegation, or checkpoint recovery.
---

# Annabel engineering

Read the [agent workflow](../../../maintenance/AGENT-WORKFLOW.md) and the existing
regulations it cites for the affected subsystem. If resuming, validate the
checkpoint against Git and the current authority before dispatching work.

Choose FAST, STANDARD, or STRICT. In STANDARD and STRICT, spawn the named
implementers and applicable independent agents in separate threads. Pass each
agent its contract and the minimum relevant inputs. Keep delegation at one
level. Collect results and confirm capacity has been released before scheduling
the next group. A missing mandatory named role leaves its gate BLOCKED.

Record the candidate, gate evidence, and next authorized action at handoffs.
Return blocking findings to the implementer and rerun affected checks after the
candidate changes. Apply the mode's correction limit and send owner decisions
through the escalation points in the workflow.
