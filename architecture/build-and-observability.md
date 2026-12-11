# Build and observability

[Architecture map](README.md) · [Logging](logging.md)

## One canonical PHAR, several release assets

```mermaid
flowchart TD
    Source[bin, src, config, migrations] --> Stage[Fresh PHAR staging directory]
    API["Extension API package source, docs/ excluded"] --> Stage
    Reporter["hatfield-360 reporter src"] --> Stage
    Docs["docs/*.md and extension-api/docs/*.md<br/>with builtin: true"] --> Catalog[BuiltinDocsCatalog]
    Catalog -->|"Selected files at canonical paths"| Stage
    Identity["Generated build identity<br/>version and commit"] --> Stage
    Stage --> Composer["Composer install --no-dev,<br/>materialize path-package symlink"]
    Composer --> Box[Box compile]
    Box --> PHAR[Canonical hatfield.phar]
    PHAR --> PharSmoke["phar_smoke: list, about,<br/>agent --help, --version, cache isolation"]
    PharSmoke --> Dist["distribution:build<br/>copy to dist, --version and list smoke"]
    Dist --> Handoff[Canonical PHAR handoff]
    Handoff --> Native["distribution:build-static<br/>PHP-micro fusion per target"]
    Native --> NativeSmoke["--version and list smoke,<br/>native process-topology smoke"]
    Dist --> Assets[Release assets]
    NativeSmoke --> Assets
    Assets --> Checksums[SHA256SUMS]
    Checksums --> Verify["distribution:verify<br/>smokes, bundled resources, checksums"]
    Checksums --> Installer["bash installer: download, verify,<br/>smoke candidate, atomic mv"]
    RepoOnly[README assets, architecture, unmarked docs] -.->|Excluded from staging| Excluded[Repository only]
```

`BuiltinDocsCatalog` has exactly two approved roots, top-level `docs/*.md` and
`.hatfield/extensions/extension-api/docs/*.md`; selection requires strict
`builtin: true` frontmatter and IDs must be unique across roots. The GIF and VHS
tape under `docs/assets/` are not catalog-selected Markdown. A failed compile or
PHAR smoke deletes the artifact, and only a successful smoke writes the freshness
marker.

Native builds reuse the canonical PHAR rather than rebuilding it or introducing a
second documentation catalog: release static jobs consume the PHAR job's artifact
as-is. `distribution:verify` additionally proves the PHAR contains bundled defaults,
themes, migrations and byte-identical selected docs, and rejects unmarked Markdown
under either docs root.

Canonical PHAR handoff, in order:

1. Build/smoke `var/tmp/dist/hatfield.phar`.
2. Static jobs reuse that exact PHAR (no rebuild/overwrite of a handoff PHAR).
3. Local standalone static builds may `phar_ensure` + copy only when dist PHAR is absent.
4. Bundled resources include defaults, themes, migrations, Extension API package source,
   and selected `builtin: true` docs at canonical paths (no `internal-docs/`, no unmarked docs).

### Packaged process-topology smoke

```mermaid
flowchart LR
    Fixture["Disposable HOME, settings,<br/>empty fixture session"] --> Provider["Local TCP fixture provider<br/>smoke/smoke model"]
    Provider --> Launch[Launch packaged controller]
    Launch --> Topology["After runtime.ready, assert<br/>Messenger consumer descendants"]
    Topology --> Broker["Queue broker proof:<br/>send, receive, acknowledge"]
    Broker --> Calls{"Variant"}
    Calls -->|Default| Code[Scripted code-mode tool calls]
    Calls -->|"Bash without PHP on PATH"| Bash["Scripted bash calls,<br/>foreground and background"]
    Code --> Gone[Assert captured owned PIDs exit]
    Bash --> Gone
```

`distribution_smoke_packaged_process_topology()` runs the default variant against the
PHAR during `distribution:verify`. Static binaries run both variants; the bash variant
restricts `PATH` so packaged Bash execution cannot fall back to a host PHP.
`distribution:verify --skip-topology` skips only the native runs.

## QA ownership

```mermaid
flowchart TB
    Change[Implementation change] --> Focused[Focused Castor checks]
    Focused --> Gate["castor check<br/>shared repository lock, absolute wall budget"]
    Gate --> Migrate[Test database migration and tmux preflight]
    Migrate --> Lanes[Parallel lane subprocesses]
    Lanes --> Tests["test: ParaTest unit and integration"]
    Lanes --> Replay["test:controller-replay, test:tui"]
    Lanes --> Static["deptrac, phpstan, lsp:check,<br/>dead-code, cs-check"]
    Lanes --> Meta["docs:validate, catalog:version-check"]
    Tests --> Reports["var/reports/check-step.log<br/>and per-lane reports"]
    Replay --> Reports
    Static --> Reports
    Meta --> Reports
    Reports --> Final["Lane artifact integrity,<br/>process and tmux leak assertion,<br/>wall check, quality result"]
```

All lanes run without live model providers. The testing skill and `tests/AGENTS.md`
own exact prerequisites and budgets. Docs validation checks the selected catalog and
package-safe links; it is not proof that Mermaid diagrams render or that
architectural claims match source.

## Correlated logs, not transcript dumps

```mermaid
flowchart LR
    Controller[Controller lifecycle] --> Logs[Structured application logs]
    Core[Run transitions and commits] --> Logs
    Worker[Tool and model worker outcomes] --> Logs
    Tracer["RunTracer spans<br/>agent_loop.trace.start / finish"] --> Logs
    Logs --> Fields[run_id, session_id, component, event_type]
    Fields --> Local[Configured local log files]
    Local --> DD[Optional Datadog Agent file collection]
    Sampler["Opt-in session resource sampler"] -->|DogStatsD UDP| DD
```

Do not log raw prompts, tool output, credentials, or entire sessions by default.
Operational logs help correlate a failure; `events.jsonl` remains conversation
history, not an observability export. Tracing is log-based; there is no APM
exporter. See [Logging](logging.md) for levels, fields and the sampler.

Sources: [castor check](../.castor/tasks.php), [PHAR compile](../.castor/helpers.php),
[distribution tasks](../.castor/distribution.php),
[docs catalog](../src/CodingAgent/Docs/BuiltinDocsCatalog.php),
[installer](../installer/bash-installer), [release workflow](../.github/workflows/release.yml),
[distribution](../docs/distribution.md), [PHAR packaging](../docs/phar-packaging.md),
[Datadog development setup](../docs/datadog.md), [testing procedure](../.agents/skills/testing/SKILL.md).

## Installed-version coexistence and cleanup

The stable command is a relative symlink, `hatfield -> .hatfield-versions/<sha256>`.
`.hatfield-versions/publication.json` records `{from, previous, to}`. The actual
stable link determines whether publication reached its final switch: before it,
`previous` stays protected; afterwards, `from` stays protected. Same-version
reinstall preserves the record. PHAR resolution and ordinary subprocess launches
use the physical immutable path, not the stable command (an explicit
`HATFIELD_BINARY_PATH` override still selects the caller's executable). This prevents late class
loads from reading a different archive after an upgrade. Atomic replacement of
the archive itself is **not** sufficient: PHAR reads members lazily by pathname.

Each upgraded process holds Symfony shared locks for its installed cache identity
and for its immutable artifact, even when the install is mounted read-only. Cache identities remain
`<cache-root>/<environment>/<content-sha256>-<canonical-path-sha256>`.
Artifact lifetime locks live in `~/.hatfield/installed-version-locks` under the
home selected by the settings resolver (`HOME` when set, otherwise the account
home). Cache overrides and the working directory do not affect this location.
Cache locks include the environment and live outside removable identities.
Sandboxed/read-only installs are supported when `~/.hatfield` and the selected
cache root remain writable; publishing and collection still need a writable
install directory. New lifetime-lock directories are owner-private (`0700`);
existing directories are never chmod'ed automatically.
The publication mutex remains in `.hatfield-versions/.locks` under the install
directory alongside the existing publication record in `.hatfield-versions`. All
locks use Symfony's `removeOnRelease` mode: shared holders retain their lock file;
exclusive release removes it. Waiters validate device/inode identity before
accepting a lock, so unlinking cannot split ownership between old and new files.
Reclaimed backlog identities therefore leave no lock file behind.

Cleanup removes every cache identity for which it can immediately acquire an
exclusive lock, including the existing backlog. There is no age/count retention
or timer. A version used again recreates its cache after acquiring its shared
lock. Older version files are also removed when unheld, except the current and
immediately previous targets. Unknown install files and symlinked deletion paths
are never removed. Cleanup only operates within the resolved cache root and the
install directory's `.hatfield-versions` directory. A directory containing a
symlink is retained whole and reported; the symlink target is never touched.
Exact allowlists exclude identity-shaped regular files, unknown names and nested
surprises. A root's final component cannot be a symlink; ordinary ancestor aliases
(such as a symlinked home mount) are resolved once and subsequent operations use
the physical path. Deletion roots cannot be `/`, HOME, the working project
directory or shallow top-level directories. Publication alone allows the install
directory to be the current working directory. Every removal and skip emits
a structured identity/reason event and is printed by the command.

Known interrupted staging files match `part-<40 lowercase hex>.tmp`
and can be reclaimed only under the publication lock. The bounded publication
record and `next` pointer remain metadata. A missing, unreadable, invalid or
mismatched record disables **all** version/staging reclamation for that run while
cache cleanup continues. An absent or unrecognized stable target also disables
artifact reclamation. If the home lock store is unavailable (including a
symlinked lock directory or a home resolving to the same directory as `/tmp`),
the collector command fails after independent cache cleanup, without removing
versions or staging files. Runtime startup continues and logs the lock error under `logging.path`; it prints a
single stderr diagnostic only if logging also fails. The publisher never
replaces partial artifact bytes and
executes `--version` from the destination filesystem before switching the stable
link, so a destination execution failure does not replace the working command.
Unlike collection, publication can recover missing, unreadable or corrupt
predecessor metadata: it logs the original error, keeps the actual stable target
as `from`, treats the unknown previous target as null, and writes a fresh record.
Unsafe metadata file types still require intervention rather than overwriting
unknown entries.

**Limits:** current/previous retention covers a process starting before it can
acquire its lock across one install, not a start spanning two installs. Launching
an older artifact directly by its own path is unsupported; use `hatfield`. A
session launched with a different `HOME` from the collector locks elsewhere and
is protected only by current/previous retention.
