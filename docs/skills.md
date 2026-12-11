---
builtin: true
description: Read when creating, configuring or debugging skills, including SKILL.md frontmatter, discovery order, /skill commands and on-demand-only skills.
---

# Skills

Skills are Markdown packages (`SKILL.md` plus optional supporting files) that teach the agent specialised workflows. Hatfield discovers them from bundled, project, user and extension locations, lists the discoverable ones to the model, and loads a full skill on demand.

Settings and discovery paths: [settings-agents.md](settings-agents.md). Attaching skills to agents: [agents.md](agents.md).

## Manage skills in setup

The **Skills** tab in `hatfield setup` lists skills with their source path. Press **F2** to switch to the owning scope before editing or deleting a skill. Deleting a skill removes its whole directory, including its supporting files.

Hatfield ships `code-review` and `subagents` as built-in skills. It copies them to `~/.hatfield/skills/` and updates a copy only while that copy is unmodified. Your edits are kept, and a built-in copy you delete is not recreated.

## How skills work

1. At startup Hatfield scans the skill locations and reads each skill's `name` and `description`.
2. Discoverable skills appear in a `<skills_instructions>` block with an `<available_skills>` list in the context. The block tells the model to `read` a skill's `SKILL.md` when a task matches its description.
3. The model can load a skill itself, or you can load one with `/skill:<name>`.
4. Agent definitions can attach skills with `skills: [name]`. The agent receives the full body even when the skill is hidden from the general catalog.

Hatfield discovers skills once per process. After you create or edit a skill, restart Hatfield or run `/reload`.

## Create a skill

Create a folder with a `SKILL.md` file in `<project>/.hatfield/skills/` for one project, or in `~/.hatfield/skills/` for all projects:

```text
.hatfield/skills/release-notes/
  SKILL.md
  template.md        # optional supporting file
```

```markdown
---
name: release-notes
description: Draft release notes from merged PRs. Use when the user asks for a changelog or release summary.
---

# Release notes

Steps...
```

`description` decides whether the model sees the skill. An empty description keeps it out of `<available_skills>`, but `/skill:release-notes` still works.

Relative paths in a skill resolve against its folder. Hatfield tells the model that folder when it loads the skill, so refer to `template.md` by its relative path.

After creating the file, restart Hatfield or run `/reload`. Check the skill with `/skill:release-notes`, or type `/skill:` to see it in completion.

## Discoverable versus on-demand-only

| Kind | Frontmatter | Model catalog | Autonomous selection | Explicit load |
|---|---|---|---|---|
| Discoverable (default) | omit `disable-model-invocation` | listed when description is non-empty | yes | `/skill:<name>`, CLI `--skills`, agent `skills` |
| On-demand-only | `disable-model-invocation: true` | omitted entirely | no | `/skill:<name>`, CLI `--skills`, agent `skills` |

Use **discoverable** skills for broadly useful workflows the parent model should pick itself (testing, Castor, packaging).

Use **on-demand-only** for large, narrow, or agent-specific skills that would spam the general catalog. For example, a Datadog logs specialist skill that only a `datadog-logs` agent should always load:

```markdown
---
name: datadog-logs
description: Query and interpret Datadog logs for this product.
disable-model-invocation: true
---

# Datadog logs

Specialist instructions for Datadog log investigation…
```

```markdown
---
name: datadog-logs
description: Investigate production issues via Datadog logs
skills:
  - datadog-logs
tools:
  - read
  - bash
---

# Datadog logs agent

You investigate production log issues…
```

The agent definition still receives the full skill body through `skills:`. Users can also type `/skill:datadog-logs` in any session. The parent model does not see the skill in `<available_skills>` and will not select it on its own.

Bundled, project, user and extension-registered skills follow the same rules. When two skills have the same name, the first one discovered wins. Names compare case-insensitively, so `Foo` and `foo` collide.

Explicit loads by name (`/skill:<name>`, CLI `--skills`, agent `skills`) use the same case-insensitive comparison, so `skills: [Castor]` loads the `castor` skill. Naming one skill twice loads it once. If a skill's `SKILL.md` cannot be read when it is loaded, the skill is skipped with a warning log and no skill block is added.

## Skill commands

The bundled [code-review](code-review.md) skill also has a `/code-review [request]` adapter that forwards a free-form request to main with the skill body loaded.

Hatfield also bundles a `subagents` skill (`/skill:subagents`) with the rules for the `subagent`, `agent_resume` and `agent_retrieve` tools and for agent-definition frontmatter.

Every discovered skill, including on-demand-only skills, registers as `/skill:<name>`:

```text
/skill:castor
/skill:datadog-logs
```

The TUI replaces the command with a `<skill name="…" location="…">` block before the message is sent. Command matching is case-insensitive. Skill commands take no arguments: text after the name is dropped silently, so send the task in your next message. Unknown skill commands are rejected.

## SKILL.md frontmatter

| Field | Required | Description |
|---|---|---|
| `name` | No | Skill name. Defaults to the folder name. Must be a non-blank string. Hatfield does not check its characters, so use lowercase letters, digits and hyphens |
| `description` | Recommended | Catalog description. Must be a string. An empty description hides the skill from the model catalog |
| `disable-model-invocation` | No | `true` hides the skill from the model catalog but keeps `/skill:` and agent `skills` loading |

`disable-model-invocation` accepts a boolean, `1` or `0`, or the strings `true`/`false`, `yes`/`no` and `on`/`off`, in any case. A missing key or blank value means `false`. A `SKILL.md` with any other value, or with an invalid `name` or `description`, is skipped with a warning log. Other skills still load. Unknown keys are ignored.

Malformed YAML frontmatter is not a skip. Hatfield uses the folder name, an empty description and model invocation enabled. The skill then stays out of the catalog because its description is empty, but `/skill:<folder>` still loads it.

## Discovery order (high → low)

1. CLI `--skills-path` entries (always scanned)
2. Auto-discovery when not `--no-skills`:
   - `<cwd>/.hatfield/skills`
   - `~/.hatfield/skills` (includes the built-in skills)
   - `<cwd>/.agents/skills`
   - `~/.agents/skills`
   - Extension `registerSkill()` directories (lowest)

Each location is scanned recursively for `SKILL.md`, to a depth of 20 levels. A directory containing `SKILL.md` is a skill root, and its subdirectories are not scanned for more skills.

`--no-skills` skips the auto-discovery steps. The built-in skills are still copied to `~/.hatfield/skills/`.
