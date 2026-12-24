---
builtin: true
description: Read when configuring SafeGuard, deciding whether a tool call is allowed, blocked or sent for approval, explaining an approval prompt to the user, or avoiding unattended approval waits.
---

# Tool approvals

Approval pauses a specific tool call before execution. Allow runs that stored
call; block or replacement produces a result without running it. Approval does
not require another model decision turn. Model questions use [ask_human](human-input.md).

## SafeGuard

The built-in SafeGuard extension (enabled by default; see [extensions](extensions.md#safeguard))
classifies these tools:

- `bash`, by command text.
- `write` and `edit`, by target path.
- `read`, by path against protected patterns.

Other tools, including MCP and extension tools, are not classified by SafeGuard.
Their availability is governed by the tool catalog, not by these rules.

SafeGuard's policy is fixed: each classified call is allowed, blocked or sent for
approval. There is no SafeGuard mode setting. `sudo` is a hard block; it is refused
without a prompt.

Configure under `extensions.settings.safe_guard`:

| Key | Meaning | Default |
|---|---|---|
| `tool_names.bash` / `write` / `edit` / `read` | Aliases matched by policy | Built-in names |
| `allow_command_patterns` | Command prefixes exempted from dangerous/destructive checks; see [allowlist entries](#allowlist-entries) | `[]` |
| `allow_write_outside_cwd` | Allowed absolute outside-workspace paths | `[]` |
| `protected_read_patterns` | Additional protected-read patterns | `[]` |
| `dangerous_command_patterns` | Additional dangerous-command substrings | `[]` |
| `auto_deny_in_noninteractive` | Block approval-required calls without an answer channel | `true` |

Protected secret-path defaults cannot be removed by YAML; patterns are additive.
Keep exemptions narrow. Tool availability and approval policy are separate, and
neither creates a sandbox.

### Allowlist entries

An `allow_command_patterns` entry is a literal prefix matched only at the start
of a command (leading whitespace is allowed); case and the amount of whitespace
do not matter. It does not match in the middle of a command, such as in an
argument or a comment, so with `git status` allowed, `rm -rf build # git status`
still asks. Once it matches at the start, it exempts that command with all its
arguments, not the rest of the command line; it also matches a longer word that
starts with the entry, so `rm -rf build` covers `rm -rf build-old` as well.
Commands are separated by `;`, `&`, `&&`, `|`, `||`, newlines, parentheses and
command, process or function (`${ …; }`) substitution. With `git status`
allowed, `git status && rm -rf build` still asks because of the `rm`.

- Anything before the command other than whitespace prevents a match, so a
  command with a leading variable assignment such as `FOO=1 git status` needs
  its own entry.
- To cover a chain, add one entry per command, or one entry that contains the
  separators, such as `cd app && rm -rf build` (starting at the start of a
  command).
- Separators inside quotes count too, which can cause an additional prompt.
- `sudo` anywhere in the command line is refused, even when an entry matches it.

### Approval prompts

A prompt reads `Allow <category>?` and offers **✅ Allow** or **❌ Deny**. Cancelling
the question blocks the call as cancelled by the user. Each prompt decides one call.

| Category in the prompt | Examples that trigger it |
|---|---|
| destructive command | `rm`, `rmdir`, `git clean`, `git reset --hard`, `git checkout -- .` |
| dangerous git operation | `git push --force`, `git rebase`, `git branch -d`, `git tag -d`, `git reflog expire` |
| sensitive information access | `env` or `printenv`, including when piped |
| custom dangerous operation | A match for `dangerous_command_patterns` |
| write outside working directory | A `write` or `edit` target outside the project directory, unless listed in `allow_write_outside_cwd` |
| protected file read | A `read` of a protected path, such as `auth.json`, `.ssh/id_*`, `.aws/credentials`, `.kube/config` or `*.pem` |

A denied or cancelled call returns a refusal to the model and does not run.
A `sudo` call is refused directly and is never offered for approval.

The path rules (write outside working directory, protected file read) apply to the
`read`, `write` and `edit` tools, which the default `cli` [tool surface](tools.md#tool-surfaces)
does not offer; there the model reads and writes files through bash, which only the
command rules check.

## Interactive versus unattended

Interactive sessions can show approval questions. Without a real answer channel,
keep `auto_deny_in_noninteractive: true` so automation fails closed rather than
waiting forever. Scheduled work denies approval-required calls.

`HATFIELD_APPROVAL_CHANNEL` is a capability signal: any nonempty value tells policy
that an answer channel exists. Merely setting it does not create one. The TUI
configures its controller channel, inherited by consumers.

Children inherit `agents.extensions.always_on`, which includes SafeGuard by
default. Parent optional extensions are not automatically inherited; see
[agent settings](settings-agents.md).

Extension authors register their own tool and approval hooks as described in
[registering extension tools](../.hatfield/extensions/extension-api/docs/extension-api-tools.md).

Related: [settings](settings.md), [human input](human-input.md), [tools](tools.md).
