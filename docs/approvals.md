---
builtin: true
description: Read when understanding how tool-call approvals work, how extensions block or ask for approval before a tool runs, or how HATFIELD_APPROVAL_CHANNEL and unattended runs behave.
---

# Tool approvals

Hatfield runs tool calls without asking unless an extension blocks a call or asks
for approval. It is not a sandbox: commands such as `sudo`, `rm` and forced pushes,
reading secret files, and writing outside the project are not stopped or asked about
by default.

Approval pauses a specific tool call before execution. Allow runs that stored
call; block or replacement produces a result without running it. Approval does
not require another model decision turn. Model questions use [ask_human](human-input.md).

## Approval by extensions

An extension can register a tool-call hook through the public Extension API to
inspect each call and return one of four decisions:

- **Allow** — run the tool call as normal.
- **Block** — refuse the call without running it and return the refusal to the model.
- **Replace result** — return a supplied result instead of running the tool.
- **Require approval** — pause the call and ask the user to choose an option (for
  example, allow or deny). Approving runs the original call; denying or cancelling
  the question returns a refusal to the model and does not run the tool.

Each approval prompt decides one call. Tool availability and approval hooks are
separate, and neither creates a sandbox.

Extension authors register tool-call and approval-answer hooks as described in
[registering extension tools](../.hatfield/extensions/extension-api/docs/extension-api-tools.md).

## Interactive versus unattended

Interactive TUI and ACP sessions can present approval questions. Scheduled work,
noninteractive child runs, and standalone extension tool invocations deny
approval-required calls rather than waiting for an answer that cannot arrive.

`HATFIELD_APPROVAL_CHANNEL` is a capability signal: any nonempty value tells a
tool-call hook that an interactive answer channel exists. Merely setting it does
not create one. The TUI and ACP controller channels set it and pass it to their
consumers.

Children inherit `agents.extensions.always_on` (empty by default). Parent optional
extensions are not automatically inherited; see [agent settings](settings-agents.md).

Related: [extensions](extensions.md), [settings](settings.md), [human input](human-input.md), [tools](tools.md).
