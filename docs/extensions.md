---
builtin: true
description: Read when installing, enabling, configuring, auto-updating, verifying or troubleshooting a Hatfield extension, or when asked what the bundled SafeGuard, Scheduling, Hatfield 360, task workflow or observational memory extensions add and which settings they read.
---

# Extensions

Extensions add tools, slash commands, tool hooks, skills, prompt text and terminal
pieces to Hatfield. Each extension is a PHP class in a Composer package. Hatfield
loads a package only when Composer has installed it and its class is listed in
`extensions.enabled`. Copying a PHP file into an extension folder does not load it.

To write an extension, read the [Public Extension API](../.hatfield/extensions/extension-api/docs/extension-api.md).

## Install

Hatfield loads packages from two Composer roots:

| Scope | Root | Settings file |
|---|---|---|
| Project | `<project>/.hatfield/extensions/` | `<project>/.hatfield/settings.yaml` |
| User | `~/.hatfield/extensions/` | `~/.hatfield/settings.yaml` |

Each root with a `vendor/autoload.php` is loaded. When project and user packages
define the same class name, the project package wins.

Install through setup:

1. Run `hatfield setup` (or `hatfield setup --project` for project scope) and open the **Extensions** tab.
2. Select a package and choose **Install**. Setup runs `composer require <package>:*` in the scope's root and creates the root's `composer.json` if it is missing.
3. Enable the class (see [Enable](#enable)). Installing alone does not enable it.

Setup lists the built-in extensions and the catalog packages
`ineersa/hatfield-ext-task-workflow` and `ineersa/hatfield-ext-observational-memory`.
Setup install requires `composer` on `PATH`; without it the install fails with
`Composer executable was not found on PATH.`

Other packages are not listed in setup. Install them yourself in the root:

```bash
cd ~/.hatfield/extensions
composer require acme/hatfield-ext-hello:*
```

Add a Composer `repositories` entry to the root's `composer.json` first if the
package is not on Packagist. Restart Hatfield after any install or update.

## Enable

List the extension class in `extensions.enabled`:

```yaml
extensions:
  enabled:
    - Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension
    - Acme\HelloExtension\HelloExtension
```

- A value in `extensions.enabled` **replaces** the inherited list. The default list
  contains only SafeGuard, so a list without SafeGuard turns SafeGuard off. Keep it in
  the list unless you intend to disable its checks.
- In project `.hatfield/settings.yaml`, `extensions.project_extensions` appends classes
  to the resolved list without copying it. This also works when the project replaces
  `extensions.enabled`. User settings reject this key.
- In setup's Configure form, **Enabled for parent** writes the same list. **Add to
  project** writes `extensions.project_extensions`. Toggle between user and project
  scope with **F2**.

Child agents use a separate list. Their extensions are `agents.extensions.always_on`
(SafeGuard by default) plus each agent's frontmatter `extensions:` list. Children never
inherit `extensions.enabled`. Setup's **Enabled for agents** toggle edits `always_on`.
See [agents](agents.md) and [agent settings](settings-agents.md).

After changing enablement, run `/reload` when idle, or restart Hatfield. `/reload`
restarts the process, so it loads the new settings and extension classes. `/new`
starts a session in the same process and does not reload either.

## Configure

Extension settings live under `extensions.settings.<key>`. The key is the root name
of the extension's configuration tree. Maps merge between user and project settings;
lists replace the inherited value.

```yaml
extensions:
  settings:
    task_workflow:
      repository: ineersa/agent-core
```

| Extension | Settings key | Settings |
|---|---|---|
| SafeGuard | `safe_guard` | [Tool approvals](approvals.md) |
| Scheduling | none | none |
| Hatfield 360 | `hatfield_360` | none |
| Task workflow | `task_workflow` | [below](#task-workflow-catalog-not-enabled-by-default) |
| Observational memory | `observational_memory` | [below](#observational-memory-catalog-not-enabled-by-default) |

Setup's Configure form shows fields only for built-in and catalog packages. Configure
other packages in YAML.

## Auto-update

`extensions.auto_update` defaults to `true`:

```yaml
extensions:
  auto_update: false
```

An interactive `hatfield` or `hatfield agent` session checks the installed extension
packages in both roots before it loads extensions, then installs available updates
automatically. Only packages marked `"type": "hatfield-extension"` or declaring
`extra.hatfield.extension` are checked, including packages that are not enabled.
Updates stay within each package's existing constraints, and explicit pins are kept.

- Composer must be on `PATH`. Composer scripts and plugins are disabled during the check and the install.
- Setting `auto_update: false` skips the check. You can also turn it off in **Settings → Preferences → Extensions** in `hatfield setup`.
- Hatfield skips the check for non-interactive runs (`--no-interaction`), for `--controller`, and inside a session-owned worker process.
- A check that fails warns and starts with the installed versions.
- An installation that fails stops startup. Composer may have changed the installation partly, and Hatfield does not roll it back. Inspect the named installation, repair it, then start Hatfield again.
- New setup installs require `*`. When an update is available, a direct `^0.0.<patch>` extension requirement may be rewritten to `*`.

## Uninstall

In setup's Extensions tab, select an installed non-built-in package and choose
**Uninstall**. Setup removes the package's direct Composer requirement and its
enablement entries in the selected scope, and its `extensions.settings.<key>` block
in that scope. The other scope and stored extension data are not changed. Setup
refuses to remove a package without a trusted catalog identity, when the scope is
ambiguous, or when settings cannot be read safely. Restart Hatfield afterwards.

Built-in extensions cannot be uninstalled. Turn them off in **Configure** instead.

## Verify that it loaded

- The startup loaded-resources summary in the interactive terminal has an **Extensions** section with one row per enabled class. A class that failed to load is shown as disabled with its error message.
- Failures are also logged. Logs are in `.hatfield/logs/` under the project directory (`logging.path`), one file per day. The default level is `warning`, so load failures are recorded.
- Extension tools and commands appear in the tool catalog and the slash-command list after a successful load.
  On the default `cli` [tool surface](tools.md#tool-surfaces) the model reaches extension
  tools from bash: `hatfield tools` lists them and runs one. A call that a tool hook
  would send for approval is denied there, so such a tool runs only on `direct`.

## Troubleshoot load failures

| Message | Cause and fix |
|---|---|
| `Extension class "<class>" not found — skipping.` | The class cannot be autoloaded. Check that its package is installed in an enabled root, that the root has `vendor/autoload.php`, and that the class name matches the package's PSR-4 `autoload` entry. |
| `Extension class "<class>" does not implement HatfieldExtensionInterface — skipping.` | The listed class must implement `Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface`. |
| `Extension "<class>" failed to load: <message>` | The constructor, logger setup, `register()` or event subscriber attachment threw. Other extensions still load, but registrations made before the error stay active. Fix the cause and restart. |
| `Composer executable was not found on PATH.` | Install Composer, make it available on `PATH`, then retry the install or update. |

## Bundled extensions

SafeGuard, Scheduling and Hatfield 360 ship with Hatfield and need no Composer install.
Task workflow and observational memory are catalog packages: install them through setup,
and they are not enabled by default.

### SafeGuard

Built in and enabled by default (`Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension`).
It checks `bash`, `write`, `edit` and `read` calls. Each call is allowed, blocked or sent for approval. It adds no tools or
commands. The default `cli` tool surface offers no `write`, `edit` or `read`, so there only its bash rules apply. Settings, categories and approval answers are in [Tool approvals](approvals.md).

### Scheduling

Built in and disabled by default (`Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension`).
It has no settings.

Enable it in one of two ways, then restart Hatfield or run `/reload`:

- In setup's Extensions tab, select **Scheduling (built in)**, enable it for the parent, and save.
- Add `Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension` to `extensions.enabled`.

It adds:

- `schedule`, a main-only tool. `action` is `create`, `list` or `cancel`. `create` requires `tool` (`bash`) and `every` (human-readable, ISO 8601 or compact, such as `5 minutes`, `PT5M` or `5m`), and accepts `arguments` and `for_seconds`. `cancel` requires `id`.
- `/schedule`, a terminal picker for inspecting commands, local next-run times and expiry. Use ↑/↓ for details and Enter to request cancellation. The row below the editor summarizes active schedules.

Usage examples are in [Background and recurring work](background-processes.md#recurring-work-schedule).

### Hatfield 360

Built in and disabled by default (`Ineersa\HatfieldExt\Hatfield360\Hatfield360Extension`).
It has no settings. Enable it like Scheduling, using the **Hatfield 360 (built in)** label.

Hatfield 360 reports the selected conversation's state to the Hatfield 360 desktop
app. The Hatfield 360 launcher supplies its connection details through the
environment. Start Hatfield from a Hatfield 360 launch, and do not set those
variables in YAML or in a shell profile.

It adds:

- `/h360-notify <title> | <body>` sends an extra notification to the app. The title and body are limited to 200 and 2,000 characters. The first `|` separates them. The command reports that the notification was not sent when no session is observed.
- `list_peers` and `message_peer`, when the launcher supplies the mail connection. These are main-only.
- `start_worker`, `read_worker`, `stop_worker`, `resume_worker` and `close_worker`, only in a session that the app reports as a lead. These are main-only.

`read_worker` accepts `include_tool_output` (default false) for transcript tool
output, beside `view`, `cursor` and `limit`. The app protocol still uses its own
`includeToolOutput` field; callers use the snake_case tool argument.

Incoming peer mail and app notices stay queued while a question or approval
is pending. They do not dismiss the prompt or count as an answer.

Hatfield also sends the app a completion notice once a response has been complete for
five seconds with no active subagents or pending input. Delivery is best effort;
events missed while the app is disconnected are not replayed.

### Task workflow (catalog, not enabled by default)

Package `ineersa/hatfield-ext-task-workflow`. Install it in setup, enable it, and set
`repository`. Without `repository` the extension registers only its skills: no tools and no commands.

Prerequisites: `git` and `gh` on `PATH`, with GitHub access to the repository.

```yaml
extensions:
  settings:
    task_workflow:
      repository: OWNER/REPO
      base_branch: main
```

| Key | Default | Meaning |
|---|---|---|
| `repository` | none, required | `[HOST/]OWNER/REPO` of the GitHub repository that holds the tasks |
| `remote` | `origin` | Git remote used for task branches |
| `base_branch` | `main` | Branch that task work starts from and merges into |
| `worktree_root` | `../worktrees` | Task worktrees, resolved against the primary checkout |
| `workflow_field` | `Workflow` | GitHub Projects single-select field that holds the task status |
| `merge_method` | `merge` | `merge`, `squash` or `rebase` |
| `hooks.setup`, `hooks.validate`, `hooks.cleanup` | none | Each hook you set needs `script` (inside the primary checkout) and `timeout_seconds` (at least 1) |

It adds these tools: `task_list`, `create_task`, `read_task`, `update_task` and `move_task`.
`update_task` returns issue metadata without repeating the issue body. Use
`read_task` for the full specification. In bash, `hatfield tools update_task
--task 7 --body:stdin < issue.md` reads the replacement body from a file.

Tool arguments use snake_case on both CLI and direct/ACP surfaces. Migrate
`perPage` to `per_page` on `task_list`; on `move_task`, use `accepted_head`,
`pr_title` and `pr_body` instead of `acceptedHead`, `prTitle` and `prBody`.
Likewise `read_worker` uses `include_tool_output`, not `includeToolOutput`.
Old argument spellings are rejected, not aliases. This does not rename PHP
properties, result fields, arbitrary payload keys, public Extension API fields,
third-party extension schemas or external MCP arguments.

```bash
hatfield tools task_list --per_page 10
```

It adds these commands: `/tasks [page]`, `/tasks-todo`, `/tasks-in-progress`,
`/tasks-code-review`, `/tasks-done` and `/tasks-init`. `/tasks-init` checks the
GitHub capabilities that the workflow needs and initializes the `Workflow` definitions.

It copies the `task-workflow`, `tasks` and `tasks-init` skills into the primary
checkout's `.hatfield/skills/`.

Hook scripts run as `bash --noprofile --norc <script>`. The environment has
`HATFIELD_TASK_REPOSITORY`, `HATFIELD_TASK_NUMBER`, `HATFIELD_TASK_URL`,
`HATFIELD_TASK_BRANCH`, `HATFIELD_TASK_BASE_BRANCH`, `HATFIELD_TASK_WORKTREE`,
`HATFIELD_TASK_WORKTREE_EXISTS`, `HATFIELD_TASK_SETUP_ATTEMPTED`,
`HATFIELD_TASK_REASON` (`start`, `review`, `done` or `cancel`),
`HATFIELD_TASK_RESOURCE_ID`, `HATFIELD_TASK_DATA_DIR` and `HATFIELD_PROJECT_ROOT`.
The working directory is the task worktree for `start` and `review`, and the primary
checkout otherwise. A script must resolve inside the primary checkout.

### Observational memory (catalog, not enabled by default)

Package `ineersa/hatfield-ext-observational-memory`. Install it in setup, enable it,
and set the Librarian endpoint:

```yaml
extensions:
  settings:
    observational_memory:
      librarian:
        url: https://librarian.example.test/mcp
```

Prerequisites: the `ext-curl` PHP extension and a running Librarian service. Librarian
owns storage, observation and retrieval; Hatfield only sends boundary identifiers
and reads projections.

| Key | Default | Meaning |
|---|---|---|
| `librarian.url` | none, required | Full `http` or `https` MCP endpoint, without credentials, query or fragment |
| `librarian.timeout_seconds` | `30` | Between 1 and 300 |
| `librarian.token` | none | Bearer token, or `env:NAME` to read it from an environment variable. Omit it for an anonymous local server. |

The keys `storage`, `model`, `observer`, `reflector` and `pools` are obsolete. They
are ignored with a warning; delete them. Other unknown keys in the block are errors.

It adds `memory_search` (`query`, optional `after` and `before` dates, `limit` default
20 and maximum 50) and `recall` (a memory `id` from search, `/om-view` or a previous
recall), plus the `/om-view` command.

It is not active in linked Git worktrees, and subagent runs do not use it.
