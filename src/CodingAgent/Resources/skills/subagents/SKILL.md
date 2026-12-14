---
name: subagents
description: "Use for child-agent delegation or agent-definition configuration."
---

# Subagents

- Follow the `subagent`, `agent_resume`, and `agent_retrieve` tool contracts; do not duplicate launches when relevant child context exists.
- Each `subagent` call launches one child; each `agent_resume` call continues one child. Submit independent tool calls together for concurrent execution. Neither accepts a tasks array.
- Name an existing child in `agent_resume`, `agent_retrieve`, `agent_steer` and `agent_cancel` by the `agent_id` (such as `otter-4821`) from its launch, background or completion result. It is scoped to the current parent session; it is not the agent definition name.
- Implement directly or optionally delegate a large implementation or substantial bounded assignment to a fresh `general-purpose` subagent. Use specialists for their defined roles.
- A fresh child does not inherit the conversation. Give it the exact task, checkout, finalized requirements and constraints, changes to preserve, and focused validation to run. Keep one writer per checkout.
- For automated code review, main loads the `code-review` skill, reviews alongside one fresh background `auditor` and verifies all findings itself. Respect manual/skipped review. At most two cycles per change; stop and escalate remaining issues after the second.
- Before changing agent frontmatter, MCP selectors, child tools, extensions, skills, or timeouts, read [frontmatter](references/frontmatter.md).
- Do not assume children inherit optional extensions or parent skills; configure required ones explicitly.
- Use the runtime catalog for discovered agent names. Remove an agent by removing its definition, not with an unsupported `disabled` field.
