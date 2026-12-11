---
builtin: true
description: Read when creating or debugging reusable Markdown prompt templates, including /name commands, discovery order, frontmatter and argument placeholders.
---

# Prompt templates

Save reusable user prompts as Markdown. `review.md` becomes `/review`; arguments
expand into its body, which is sent to the model and shown in the transcript.

## Create a template

Put this in `.hatfield/prompts/review.md`:

```markdown
---
description: Review staged changes
---
Review `git diff --cached`. Focus on $1. Additional instructions: ${@:2}
```

Invoke `/review "error handling" "check authorization"`. Quotes group argument
whitespace and are removed. Empty quoted arguments are skipped; unclosed quotes
consume the remaining input. Backslash is not an escape character.
Template names are not case-sensitive: `/Review` expands `review.md`.

Prompt templates have no tab in `hatfield setup`. Edit the Markdown file directly.
Templates are read once per Hatfield process, so restart Hatfield or run `/reload`
after a change. Type `/` to see the name and description in command completion.

## Discovery and precedence

Templates load in this order. **The first template with a given name wins**:

1. `~/.hatfield/prompts/*.md`
2. `<cwd>/.hatfield/prompts/*.md`
3. Top-level settings `prompts:` files/directories
4. Repeatable CLI `--prompt-template` files/directories

Because the user folder loads first, `~/.hatfield/prompts/review.md` shadows
`<cwd>/.hatfield/prompts/review.md`. Rename one of them to use both.

Directories are nonrecursive. Names are lowercased filename stems. Real slash
commands take precedence over templates, so avoid names such as `help` or `model`.
Unlike agent definitions, later prompt layers do not override earlier duplicates.

```yaml
prompts:
  - .hatfield/team-prompts
  - ~/shared/prompts/review.md
```

Settings lists replace across layers: project `prompts:` replaces user `prompts:`,
not the auto-discovery directories. Missing auto-discovery directories are ignored;
missing explicit paths log a diagnostic without failing startup.

```bash
hatfield agent --prompt-template /path/to/prompts
hatfield agent --no-prompt-templates --prompt-template /path/to/review.md
```

`--no-prompt-templates` suppresses auto-discovery and settings paths, not explicit
CLI paths. It has no short alias.

## Placeholders

| Syntax | Expansion |
|---|---|
| `$1`, `$2`, … | Positional argument; missing or `$0` becomes empty |
| `$@`, `$ARGUMENTS` | All arguments joined by single spaces; case-sensitive |
| `${@:N}` | Arguments from position N, 1-based |
| `${@:N:L}` | L arguments from N; zero length is empty |

Substitution order is positional, slices, `$ARGUMENTS`, then `$@`. Avoid passing
placeholder-like text as argument values: a later pass can reinterpret it.
`$ARGUMENTS_EXTRA` replaces the recognized prefix and retains `_EXTRA`.
An expanded `/other` is not recursively invoked as another template.

Templates expand in messages you type, including steer and follow-up messages sent
while a run is active, and in the `--prompt` text of a new session. They do not
expand in automatic messages or in answers to human-input questions.

## Frontmatter and limits

Only `description` affects terminal help and completion. Without it, the first nonempty body
line is used, cut to 60 characters and followed by `...` when longer. Unknown keys
do nothing. The optional string `argument-hint` supplies the input hint when
[ACP](acp.md) advertises the template; it does not change expansion. Malformed YAML logs a warning and ignores the
metadata; the body is still the content after the frontmatter block.

Templates are flat text substitution: no conditionals, model/reasoning override,
recursive expansion or extension resource-manifest loader. No templates ship by
default. For specialized reusable workflows use [skills](skills.md); for a child
role use [agents](agents.md).
