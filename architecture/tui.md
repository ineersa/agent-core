# TUI composition

[Architecture](README.md) · [Projection](context-and-projection.md) · [Terminal usage](../docs/terminal-usage.md)

`InteractiveMode` builds a fresh `Tui`, `ChatScreen` and per-session service scope
(`TuiSessionCompositionFactory`) for each session. `ChatScreen` mounts the widget tree
and owns editor/overlay placement and status entries; session services own commands,
questions, history, polling and projection. Most chrome widgets are project classes
extending Symfony TUI's `AbstractWidget` / `ContainerWidget`; the editor is Symfony's
`EditorWidget` behind the `PromptEditor` facade, and the working indicator is Symfony's
`LoaderWidget`.

## Screen layout

```mermaid
flowchart TB
    Top["Top margin"] --> Header["HeaderWidget + separator"]
    Header --> Loaded["LoadedResourcesWidget<br/>includes extension warning rows"]
    Loaded --> Transcript["TranscriptMountedWidget"]
    Transcript --> Pending["PendingMessagesWidget<br/>queued user messages"]
    Pending --> Working["LoaderWidget<br/>working message"]
    Working --> Status["StatusPanelWidget<br/>keyed persistent and transient status"]
    Status --> Above["Before-editor overlay slot<br/>question overlay"]
    Above --> Compact["CompactHeaderWidget + separator"]
    Compact --> Editor["PromptEditor / EditorWidget"]
    Editor --> Below["After-editor overlay slot<br/>completion menu, pickers, extension overlays"]
    Below --> Background["BackgroundWorkWidget rows"]
    Background --> Footer["Separator + FooterBarWidget"]
```

Widgets render in mount order. Overlay slots exist only while an overlay is mounted:
`insertOverlayBeforeEditor()` and `insertOverlayAfterEditor()` remove the tail, add the
overlay and re-add the tail. Completion menus keep editor focus; question overlays and
pickers take focus.

## Input and rendering

Listeners register through `TuiListenerRegistrar` and route `InputEvent`s by
priority (higher first), respecting focus:

| Priority | Role |
|---|---|
| 105 | Completion overlay teardown on interrupt, bracketed paste, copy or forward delete |
| 100 | Global interrupt: Ctrl+C cancel / double-press quit, Ctrl+D quit |
| 98 | Ctrl+O preview expansion and Ctrl+G compact transcript |
| 96 | Ctrl+V clipboard image paste and image-path bracketed paste |
| 95 | Ctrl+P model cycling, Shift+Tab reasoning cycling |
| 91 | Ctrl+B backgrounds the running call (`BackgroundBashInputListener`) |
| 90 | Completion routing and Ctrl+\ subagent live view toggle |
| 50 | Extension slot handlers and default-tier listeners (Ctrl+R loaded resources) |

`InputPriority` names these values; the Ctrl+B listener registers at
`COMPLETION_SUBAGENT + 1`.

```mermaid
flowchart TD
    Submit["Submitted editor text, trimmed"] --> Ready{"Session ready?"}
    Ready -->|"No, not /reload, /new, /temporary, /exit, /resume, /repair or an alias"| Restore["Restore text, show restoring notice"]
    Ready -->|Yes| Parse[CommandParser]
    Parse -->|"Empty or // prefix"| Prompt[Normal prompt]
    Parse -->|"!! prefix"| Unsupported["Unsupported-notice message"]
    Parse -->|"! prefix"| Shell["DispatchShellCommand<br/>empty command rejected"]
    Parse -->|"/word"| PathCheck{"Existing file or directory path?"}
    PathCheck -->|Yes| Prompt
    PathCheck -->|No| Slash["SlashCommandRegistry<br/>metadata from SlashCommandCatalog"]
    Parse -->|Other| Prompt
```

`//text` is sent as an ordinary prompt; the parser does not strip the slashes.
`SlashCommandCatalog` is process-scoped (metadata, aliases, default handlers,
extension and prompt-template commands); each session binds its own handlers in a
fresh `SlashCommandRegistry`. The catalog registers the built-in commands from
static `BuiltInSlashCommands` data when it is constructed, without building any
service, so their names and aliases are taken before extensions register commands
on `ConsoleEvents::COMMAND` and an extension cannot take them. The built-in
listener registrars only bind per-session handlers. After CLI skill and template
options are applied, `InteractiveMode` runs the dynamic `SlashCommandCatalogRegistrar`
services once, in order: `/code-review`, prompt templates, then `skill:` commands;
each skips names that are already taken. While a subagent live view is active,
`SubagentLiveInputPolicy` allows only `/agents-main`, `/main` and `/agents-live`.

`ImagePasteInputListener` reuses Symfony's `BracketedPasteTrait` buffering on the
focused editor. A sole absolute path to a readable, supported image file is validated,
copied to a private temporary file and inserted as an attachment placeholder; the
source is never owned or deleted. Other pastes are replayed to the editor as native
bracketed paste.

Pickers mount a Symfony `SelectListWidget` and header `TextWidget` in a
`ContainerWidget`. `PickerOverlay` mounts, focuses and closes them; it does not
implement selection rendering. `tui.theme` selects a YAML theme from
`tui.theme_paths` (bundled `config/themes/`, project `.hatfield/themes`,
`~/.hatfield/themes`).

Hatfield uses Symfony's renderer and `ScreenWriter` with committed/live regions on
physical terminals. `InteractiveMode` constructs the chat `SessionTui` with
`committedRegions: true`, selecting split rendering from the first frame even
without committed transcript rows. Setup keeps the default legacy mode; there is
no runtime toggle or setting. `TranscriptVisualProjector` determines node stability and
`TranscriptMountedWidget` flags only a contiguous stable prefix with `finalize()`.
Assistant text and visible thinking commit all but the last top-level CommonMark
block through append-only frozen chunk widgets and one mutable live-tail widget.
The role glyph is presentation, never Markdown source: joined to the source it
turns a leading heading, list, fence or quote into literal text. `GutterMarkdownWidget`
renders the source two columns narrower and draws the glyph in that gutter on the
first row; every other row is indented past it, so wrapped and following rows align
under the text. The glyph belongs to the first frozen chunk; later chunks and the
live tail keep only the indent.
Boundary parsing uses only the unstable raw source tail (without streaming
indicator), with the rendering environment. Only newline-complete source
lines participate: an unfinished ordered marker like `2` must not appear to close
a list before `. ` arrives. A block commits once its successor has at least one
complete line. The relative end line advances the existing source boundary without
reparsing frozen chunks.
Existing chunks keep their source and cached rendering as new chunks are appended.
Chunk-owned bottom padding renders block separators through the same styling path
as canonical markdown, including dim/italic thinking and commentary blank rows.
The last paragraph, open fence,
growing list or table remains live until another block follows. Hidden thinking is
unchanged. A stopped assistant text/thinking segment becomes stable once another
transcript node follows it, or once `message_completed` is set. A last stopped
segment still waits because it may reopen. This releases following answer chunks
after thinking stops, without weakening prefix contiguity. Tool calls wait for terminal results;
pending questions and approvals hold back all subsequent nodes. Loading placeholders
stay live. Completed nodes commit the header and loaded resources above them too.
The current live block can still be clipped when taller than the terminal.

Each chunk parses its own source slice. Reference-style links whose definitions
are in another chunk or the tail remain literal until canonical whole-document
completion. Late definitions never reflow already-committed chunks during streaming.

Canonical completion of the still-live chunked message is a lazy edit, without
an explicit forced render. Already-final segments retain rendered-row comparison:
identical canonical rows do nothing; changed rows force one replay.
If shortening brings the committed row count below
already-scrolled rows, the writer replays automatically. Removal of a partially
committed message explicitly reports changed committed rows to force one replay,
even if a replacement cancellation marker keeps the row count equal or larger.
Scrollback then matches the remaining transcript. Active streaming assistant blocks are removed
on cancellation; stopped segments are retained and marked completed.

Compact transcript mode is a visual projection of the ordinary nodes. Adjacent tool exchanges and thinking share one mounted activity widget, keyed by the first member. Invisible blocks do not close it; a visible boundary closes it, and only a closed group with stable members can commit. Its visible boundary counts as following each member for stability. Thinking inside a group does not commit in parts; a following assistant text node still commits finished Markdown blocks progressively. A successful run ending in tools leaves a done but live group. The output-cap notice (`System` block with meta `source=output_cap` and `kind=output_capped`) is a group member when its `tool_call_id` belongs to a call in the same run and is not rendered: a group of several calls counts it once per call in its summary, with capped kinds listed first so that the marker survives truncation, and a group of a single call marks `(capped)` on that call's header line. A notice outside the run of its call, like any other notification, stays a visible boundary. A running group lists its running calls, a call still streaming its arguments marked `preparing…` (in the header line when the call is the group's only one), a `Thinking…` line when a thinking member streams, and the same by-kind summary it shows when done. A streamed chunk of a shown block rebuilds only its node, or the open tail group that holds it, when its kind, membership and tool pairing stay the same; other compact deltas reuse ordinary pairing and visibility before diffing the grouped visual nodes, without changing the contiguous-prefix rule. Ctrl+G switches the session between grouped and ordinary nodes and forces a replay.

Normal frames repaint only the live tail; committed transcript lines reach native
scrollback once. Changes to already-final nodes compare rendered rows and request
an immediate forced replay only when those rows change. Removal, reorder and
retention pruning use the same path. `requestRender(true)` also replays on resize,
preview expansion, loaded-resource expansion, history selection, clear, session
switch, live-view entry/exit and extension requests. Late resource summaries or
extension warnings replay when they change already-committed chrome.

Both overlay mount slots flag their outer widget `transient()`, including completion
menus and composites that render their own children. These rows cover the transcript
instead of pushing it into scrollback. Session stop removes every mounted overlay
and processes one frame before restoring the terminal. Fixed-footprint widgets
remain unchanged. Virtual terminals retain Symfony's unsplit rendering behavior.

`InteractiveMode` passes Symfony's terminal to the session unmodified. The
library writer completes every frame write before returning: it writes what a
nonblocking stdout left unwritten once the output is writable again, which
covers libuv making stdin and stdout's shared tty description nonblocking. A
stalled terminal reader therefore holds the UI, just as with blocking terminal
output, and rendering and redraw policy remain Symfony's responsibility.
`tests/Tui/Terminal/UpstreamTerminalWriteTest.php` proves the short-write
completion against the vendored library version. Nothing detects a dead
terminal any more: when Hatfield outlives its terminal (`nohup`, `setsid`,
ignored signals) and the terminal dies, the session keeps running headless
instead of being logged and stopped, and it uses a full core while its stdin
stays unreadable. This loss is accepted because Hatfield handles only SIGTERM
and SIGINT, so closing the terminal's pty ends the process with SIGHUP unless
the signal is ignored. PHP CLI ignores SIGPIPE, so a stdout pipe whose reader
exits (`hatfield | tee log`) is not covered: the library drops the failed
write and the session keeps running headless, without the spin because stdin
stays readable. The stdin spin is fixed by symfony/symfony#68868, which the
vendored fork does not include.

Tool elapsed labels derive from the canonical `started_at` and terminal
`duration_ms`. Active labels update in whole seconds; terminal labels freeze from
recorded timing. Deferred children retain their own lifecycle timing.

## Session boundary

The TUI sends commands and consumes runtime DTOs through `AgentSessionClient`.
It must not repair or rebuild AgentCore state through local stores. During attach,
execution input stays blocked until the verified bootstrap mount and suffix catch-up
reach `session.ready`. Editor changes made during attach set a dirty flag, and
historical editor prefill does not overwrite them. Automatic recovery of an
already-ready session preserves its current draft.

```mermaid
stateDiagram-v2
    [*] --> Compose: InteractiveMode.run()
    Compose --> Running: ChatScreen mount, services, listeners, tui.run()
    Running --> Reload: /reload intent
    Running --> Switch: TuiSessionSwitchService records target, stops Tui
    Running --> [*]: quit
    Switch --> Compose: clear screen, fresh session-scoped services
    Reload --> [*]: client shutdown, reload exit code
```

Parent and selected-child polling have distinct ownership
(`RuntimeEventPoller`, `SubagentLiveChildViewPoller`). While the live view shows a
child, `visibleQuestionOwnerRunId()` targets that child for question display,
Escape and question submission. Leaving the view resets the child projector and releases its transcript.
Session switching stops the old UI loop and constructs fresh session-scoped services.
`/reload` instead shuts the client down and returns a dedicated exit code so the outer
bootstrap rebuilds the kernel.

`InteractiveMode` installs SIGTERM/SIGINT handlers (`pcntl_async_signals`) that only
record the signal. A tick then stops the Tui, and `run()` logs `signal_exit` and calls
`$client->shutdown()` before it returns, so the controller stops without `exit()`.

## Extension UI

Public `TuiExtensionContextInterface` provides status/transient status, warning
rows, tick hooks, after-editor overlays, focus, text formatting and retained
prompt-row lookup. `BridgeTuiExtensionContext` adapts these contracts; packages do not
import internal `PickerOverlay` or replace the host renderer. Transient notices clear
on the next nonempty submission once the session is ready; persistent status rows
retain their lifetime.

Dependency edges follow [depfile.yaml](../depfile.yaml): TUI can use owning
CodingAgent services directly where allowed. Runtime contracts describe the session
protocol, not wrappers invented to hide permitted CodingAgent dependencies.

Sources: [ChatScreen](../src/Tui/Screen/ChatScreen.php),
[InteractiveMode](../src/Tui/Application/InteractiveMode.php),
[session switch](../src/Tui/Application/TuiSessionSwitchService.php),
[input priorities](../src/Tui/Layout/InputPriority.php),
[command parser](../src/Tui/Command/CommandParser.php),
[submission router](../src/Tui/Command/SubmissionRouter.php),
[submit listener](../src/Tui/Listener/SubmitListener.php),
[image-paste listener](../src/Tui/Listener/ImagePasteInputListener.php),
[picker overlay](../src/Tui/Picker/PickerOverlay.php),
[session state](../src/Tui/Runtime/TuiSessionState.php),
[extension bridge](../src/Tui/Runtime/BridgeTuiExtensionContext.php),
[public TUI API](../.hatfield/extensions/extension-api/docs/extension-api-tui.md).
