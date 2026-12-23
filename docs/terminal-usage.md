---
builtin: true
description: Read when learning the interactive terminal, including keys, slash commands, model selection, cancellation and exit.
---

# Terminal usage

Hatfield's interactive terminal contains a conversation transcript, status information,
a prompt editor, and a footer. The transcript shows your prompts, streamed responses,
and tool calls with their results. Questions and approvals appear in the session.
Colours come from the active theme; see [themes](themes.md).

For installation and provider setup, see [installation and upgrades](installation.md).

## Read activity times

`Working... · 2m14s` measures the current request across model calls, tools and
waits for input. It is separate from session age in the footer. When work ends,
the transcript keeps the outcome and local finish time, for example
`Worked for 2m14s · done 20:22:15`. Times use the host’s time zone, even if
PHP defaults to UTC. A follow-up starts a fresh timer.

Bash headers show the command start time alongside its duration. A background
launch is not a completion: the job has its own timer below the editor.
See [background work](background-processes.md) for inspection controls.

## Start and enter a prompt

Start in the repository you want the agent to work on:

```bash
cd /path/to/your/project
hatfield agent
```

Flags such as `--model`, `--resume` and `--temporary` are listed in the [command-line reference](cli.md).

Before the session opens, Hatfield checks installed extensions and installs available
updates. Set `extensions.auto_update: false` or pass `--no-interaction` to skip this.
See [extension updates](extensions.md#auto-update).

Type a request in the editor and press Enter to submit it. For example:

> Explain this project's entry point. Do not change files.

Use `/hotkeys` to display the active editor bindings, including the multiline newline
binding (Shift+Enter or Ctrl+J by default). Tab opens or accepts completion suggestions. When the editor is empty,
Up and Down navigate submitted prompt history. Open completion menus use those keys
to navigate suggestions instead.

Enter accepts a highlighted completion and submits it. Escape dismisses completion
or the current overlay before normal run cancellation applies.

## Paste text and images

Ctrl+V attaches an image from the system clipboard when the platform clipboard
reader is available. Bracketed paste containing only an absolute path to a readable
supported image also becomes an `[Image #N]` attachment. This supports terminals
that save clipboard images to files and paste their paths. Hatfield stages its own
copy; it does not delete the source image. Existing image size/dimension limits
still apply. Other pasted content remains text.

An existing absolute file/directory path submitted as a message is a normal
prompt, not a slash command. Missing paths can still parse as slash commands.
Ordinary prose containing a path does not automatically attach that file.

## Run shell commands and mention files

Start an editor line with `!` to run a shell command in the session, for example
`!git status`. Its output appears in the transcript but is not added to the model's
context, so ask in a normal prompt when the model needs the result. `!!` is not
supported and is rejected.

Type `@` to complete project file names from an index of the current project.
Hatfield checks for changes every minute inside Git worktrees. Outside Git,
[indexing and suggestions are opt-in](settings.md#file-mentions). To rebuild the index immediately,
for example after creating files, run `hatfield completion:file-index:refresh`.

## Read tool activity

Tool calls and their results appear in the transcript. Press Ctrl+O to expand or
collapse tool-result and diff previews and automatic messages for the current
session. Automatic messages use a non-human glyph and a one-line preview. Expand
them to read their full text and source details. Human messages always appear in
full. Automatic messages do not appear in the pending steering queue. This does
not change your saved settings.

Press Ctrl+G to switch this session between the ordinary transcript and a compact transcript that groups tool activity and thinking. The choice applies to this session only.

When the startup loaded-resources block is shown, Ctrl+R expands or collapses its
source paths.

The agent can read and edit files and execute commands with your local permissions.
Inspect changes before committing them. Approval policy can block a call or ask you
to authorize it, but tool access is not a sandbox. See [approvals](approvals.md).

Press Ctrl+B during a `bash`, `subagent` or `agent_resume` call to background it.
If more than one call can be backgrounded, a picker lists them; Enter or Ctrl+B confirms and Esc cancels.
Open `/bg` to inspect or cancel background work without a model call, or ask the agent
to use `bg_status` for background Bash jobs. See
[background processes](background-processes.md) for ownership and cleanup.

## Session commands

| Command | Aliases | Purpose |
|---|---|---|
| `/help [command]` | `/h`, `/?` | Display available commands, or details for one command. |
| `/hotkeys` | `/hk` | Display keyboard shortcuts. |
| `/new` | | Start a new session. |
| `/temporary` | | Start a temporary session: deleted when you leave it, never listed or resumable. |
| `/resume [session id]` | `/r` | Select a saved session and continue it. |
| `/rename [session id] [new name]` | | Change a session's display name. |
| `/reload` | | Reload settings and restart the session. Extension PHP code is not reloaded. |
| `/history` | | Navigate conversation history, not file restore. |
| `/model [provider/model]` | `/m` | Select an enabled model. |
| `/model-favourites [provider/model]` | `/model-favourite` | Open the favourites picker, or toggle one model in `ai.favorite_models`. |
| `/settings-show [group-or-path]` | | Inspect effective settings with their sources. |
| `/compact [instructions]` | `/cmp` | Compact model-visible conversation context. |
| `/usage` | | Show session usage plus ChatGPT and z.ai quota status. |
| `/copy` | `/cp` | Copy the last model output to the clipboard. |
| `/export [path]` | `/exp` | Save the session to a file. Without a path it writes `hatfield-session-<id>.html` in the current directory. A path ending in `.jsonl` writes the raw session events; any other path gets an HTML export. Relative paths resolve against the current directory. |
| `/clear` | `/cls` | Clear the visible transcript. Model context and the saved session are unchanged. |
| `/bg` | | Inspect and stop background processes in the visible session. |
| `/mcp` | | Open the live MCP server manager. Enter opens details; Esc goes back or cancels pending authentication. |
| `/mcp reconnect [server]` | | Request reconnection for one server, or all servers if omitted. |
| `/mcp auth <server>` / `/mcp logout <server>` | | Open OAuth authentication or clear local credentials for an eligible HTTP server. Neither operation starts while a run is active. |
| `/agents-live` | | Select a child agent's live view. |
| `/agents-main` | `/main` | Return from a child view to the parent. |
| `/repair` | | Repair the active session: stale cancellations, an incomplete `events.jsonl` tail, and missing tool results. See [sessions](session-storage.md). |
| `/code-review [request]` | | Run skill-orchestrated [code review](code-review.md) when its skill is discovered. |
| `/exit` | `/quit`, `/q` | Exit the TUI. |

Discovered skills add `/skill:<name>` commands, and discovered prompt templates add
`/<name>` commands. Enabled extensions can add more, such as `/schedule` from the
built-in Scheduling extension or `/om-view` from observational memory. `/help` reflects the
commands available in your installation. For reusable instructions, see
[skills](skills.md) and [prompt templates](prompt-templates.md).

## Choose a model

`/model` lists selectable models from your effective configuration. Provider definitions
ship disabled, so configure them with the Providers tab in `hatfield setup` before model use.
Ctrl+P cycles through your favourite models (`ai.favorite_models`, managed with
`/model-favourites`); it does nothing when no favourites are set. Shift+Tab cycles
reasoning levels when the current model supports them. In the `/model` picker,
Ctrl+F toggles a favourite.

Changing the model or reasoning level this way also saves it as your default for
future sessions. See [model settings](settings-models.md#selection-keys).

Available reasoning levels depend on the model. See [model settings](settings-models.md)
and [the provider catalog](ai-catalog.md). Changing a selection does not install a
local model server or supply credentials.

## Answer questions and approvals

Answer the question shown in the current session. Model questions and policy approvals
are separate flows, described in [human input](human-input.md) and [approvals](approvals.md).
Cancelling a question is not approval.

In a child live view, answers and Escape apply to that child, not the parent.
Use `/agents-main` or Ctrl+\ to return to the parent. See [agents](agents.md)
for child navigation and tool access.

## Cancel work or exit

- Escape requests cancellation of active work when no completion menu or question
  overlay handles the key. The status can remain cancelling until the runtime confirms it.
- While idle, Escape clears the editor. In a child live view it does not cancel the parent.
- A single Ctrl+C clears editor text. With an empty editor, it displays an exit hint.
  It is not the active-run cancellation shortcut.
- Two Ctrl+C presses within 1.5 seconds exit the TUI.
- Ctrl+D exits the TUI. It is not a substitute for Escape when you want to cancel work
  and remain in the session.

Cancellation does not roll back edits or external effects already performed.
An in-flight MCP call may not stop immediately because the integration cannot enforce
arbitrary call-level cancellation. See [MCP](mcp.md).

## Continue saved work

Use `/resume` to reopen a session and rebuild its transcript. `/history` changes the
conversation position, not files on disk.
See [sessions](session-storage.md) for storage locations, backups, recovery limits,
and explicit repair safety. For long conversations, see [compaction](compaction.md).
