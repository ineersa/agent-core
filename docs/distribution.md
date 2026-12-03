# Distribution and release

Release-level packaging: canonical PHAR, fused static binaries, checksums, installer, package mirrors.
Architecture overview: [build and packaging](../architecture/build-and-observability.md).

For end-user setup, upgrades, and troubleshooting, see [installation and upgrades](installation.md).

Internals: [phar-packaging.md](phar-packaging.md) · [static-packaging.md](static-packaging.md)

## Artifacts

| Artifact | Purpose |
|---|---|
| `hatfield.phar` | Portable PHAR (system PHP ≥ 8.5) |
| `hatfield.linux-amd64` | Fused PHP-micro native (Linux x86_64) |
| `hatfield.linux-arm64` | Fused PHP-micro native (Linux aarch64) |
| `hatfield.darwin-arm64` | Fused PHP-micro native (macOS arm64) |
| `runtime-linux-amd64.json` | SPC download provenance (Linux x86_64) |
| `runtime-linux-arm64.json` | SPC download provenance (Linux aarch64) |
| `runtime-darwin-arm64.json` | SPC download provenance (macOS arm64) |
| `SHA256SUMS` | SHA-256 for all seven payload assets above |

Native releases are single-file per target. Amp SQLite workers relaunch the same
fused binary through `--internal-sqlite-worker`. Foreground and background Bash
use the installed runtime to launch their process groups and do not need a
separate PHP CLI. Running `code_mode` scripts from a fused binary requires
`php` on PATH.

Intel macOS is PHAR-only: install system PHP ≥ 8.5 with the required extensions
and omit `--static`. Releases do not include an Intel macOS native binary.

**Windows / non-POSIX:** the Bash installer and native matrix are **Linux/macOS only**. There is no
Windows native binary and no Windows installer path. The PHAR is platform-neutral in packaging, but
runtime requires **POSIX-capable PHP with `pcntl` and `posix`** (plus the other PHAR extensions in
[phar-packaging.md](phar-packaging.md)). Stock Windows PHP builds lack those extensions, so Windows
is unsupported for normal product runs even with a downloaded PHAR.

## Local orchestration

```bash
castor distribution:info
castor distribution:build
castor distribution:build-static
castor distribution:checksums
castor distribution:verify
castor distribution:verify --skip-topology --allow-missing-native
scripts/build-distribution.sh --version=1.2.3 --commit=$(git rev-parse HEAD)
```

`distribution:info` prints the dist directory, host target, static pins and the
state of each release artifact. `distribution:build` writes a smoked PHAR and its
`SHA256SUMS` entry. `distribution:build-static` builds the host target only;
cross-compilation is not supported. `distribution:verify` requires the PHAR, the
host native artifact and `SHA256SUMS` unless the `--allow-missing-*` flags say
otherwise. The wrapper script runs the same tasks under a worktree-local lock and
builds only the PHAR unless you pass `--static`.

Packaged topology checks cover controller readiness, actual broker/worker and
Messenger child paths, a queue roundtrip, and owned-process shutdown. Native
topology also runs without a separate PHP executable on PATH. These checks do
not run model-driven Bash or code-mode tool journeys or prove packaged tool
cancellation; source tool tests and PHAR runtime-materialization checks remain
separate coverage.

Run `castor package:local` to build a fresh PHAR and a host-native binary from
the current checkout, then install it as `~/.local/bin/hatfield`. Use
`castor package:local --install-dir=/path/to/bin` to install elsewhere. The task
uses the same supported hosts, [static build toolchain](static-packaging.md),
and smoke checks as `distribution:build-static`. After those checks pass, it
publishes an immutable artifact in `.hatfield-versions/` next to the command and
atomically switches the `hatfield` symlink. Existing versioned sessions keep
their original code; new sessions use the new version. The task does not stop
or restart sessions. See the first-install migration requirement below.

| Variable | Meaning |
|---|---|
| `HATFIELD_DIST_DIR` | Dist directory (default `var/tmp/dist`) |
| `HATFIELD_BUILD_VERSION` / `HATFIELD_BUILD_COMMIT` | Embedded identity |
| `HATFIELD_BINARY_PATH` | Executable override for Hatfield subprocesses and packaged-artifact tests |
| `HATFIELD_NATIVE_BINARY_PATH` | Native artifact for native topology and artifact-boot tests |

## Canonical PHAR handoff

1. Build/smoke `var/tmp/dist/hatfield.phar`.
2. Static jobs reuse that exact PHAR (no rebuild/overwrite of a handoff PHAR).
3. Local standalone static builds may `phar_ensure` + copy only when dist PHAR is absent.
4. Bundled resources include defaults, themes, migrations, Extension API package source,
   and selected `builtin: true` docs at canonical paths (no `internal-docs/`, no unmarked docs).

## Release workflow

`.github/workflows/release.yml` runs on `v*` tag pushes and on manual dispatch from
the default branch. A tag run builds the PHAR and the three native targets, publishes
the app release, then updates the extension package mirrors. A manual run builds the
PHAR and native targets only to prepare [cached native runtimes](static-packaging.md#compiled-runtime-cache);
it publishes no app release. Manual runs on other branches do nothing.

The workflow checks for all seven payload assets and verifies their checksums before
publishing. It checks for clean system PHP startup before Composer, without
provisioning optional `zstd` for system PHP. Native runtimes must include `zstd`.

Native jobs share a GitHub concurrency group per target to avoid concurrent runtime
publication for that target. The group allows one running and one pending job;
with three overlapping runs, a newer job can replace the pending one. A replaced
job is cancelled; if it belonged to a tag run, that release is not published.

## Installer

No repository checkout is required. The installer defaults to PHAR and installs
the `hatfield` command into `~/.local/bin`. Before installing the PHAR, provide
PHP 8.5 or later with the [required extensions](phar-packaging.md#system-php-requirements).

### Install the PHAR

```bash
curl --proto '=https' --tlsv1.2 -fsSL \
	https://raw.githubusercontent.com/ineersa/agent-core/main/installer/bash-installer \
	| bash -s --
```

### Install the native binary

The native binary includes PHP. Use `--static` on Linux (x86_64/ARM64) or Apple Silicon macOS:

```bash
curl --proto '=https' --tlsv1.2 -fsSL \
	https://raw.githubusercontent.com/ineersa/agent-core/main/installer/bash-installer \
	| bash -s -- --static
```

For either format, add the install directory to your shell's `PATH` if needed:

```bash
export PATH="$HOME/.local/bin:$PATH"
hatfield --version
```

### Select a release or install directory

Append `--version=vX.Y.Z` to either remote installer command to pin a release.
Use `--install-dir="$HOME/bin"` to change the destination. From a repository checkout,
the equivalent commands are:

```bash
# Latest PHAR into ~/.local/bin
bash installer/bash-installer --version=latest

# Pinned release tag, custom install dir (quote $HOME — bare ~ in --install-dir is not expanded by the flag parser)
bash installer/bash-installer --version=v1.2.3 --install-dir="$HOME/.local/bin"

# Fused native binary for Linux or Apple Silicon macOS
bash installer/bash-installer --static --version=latest
```

### Upgrade and verification

Run the installer again to upgrade or reinstall. It performs these steps:

- Resolves GitHub release assets for the requested version (`latest` or explicit tag).
- Downloads the asset plus `SHA256SUMS`, verifies the checksum, then **smokes** the
  candidate (`--version`) in an isolated temp HOME/cache/log tree.
- Publishes `.hatfield-versions/<sha256>` inside `--install-dir` (default
  `~/.local/bin`) through the candidate's `install:publish` command, then atomically
  switches `hatfield` to that immutable file. Bash and local Castor use this same
  publisher, coordinated with collection by a Symfony publication lock.
- Failures must not replace a previous good install.
- Re-running for the same or newer version is the supported upgrade/reinstall path
  (download → verify → smoke → atomic install).
- After successful publication, both installers run `cache:installed:cleanup`.
  A cleanup failure prints its original error and a warning; the install remains
  successful. No cleanup runs on ordinary session startup.

This installer requires a release that supports `install:publish`. If an older
candidate lacks that command, installation stops before changing the destination,
shows the candidate's original error, and asks you to use the installer from that
release's Git tag. There is no legacy overwrite fallback or assumed minimum
version number.

### Coexistence, cleanup and first-install migration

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

**Upgrading from v0.0.94:** Restart running sessions after installing the new
version. Until restarted, they hold locks at the old install-local location and
are protected only by current/previous retention. Existing install-local lock
files are not migrated or deleted.

**One-time migration:** sessions started before this locking/versioned-install
change must be restarted after the first installation. They have no lifetime
locks. First cleanup treats their cache identities as unheld; an old session
running from another path may lose its cache once. Pre-lock sessions are not
protected by this cleanup policy.

To repeat cleanup manually (for example after an installer warning):

```bash
hatfield cache:installed:cleanup --install-dir="$HOME/.local/bin"
# Preview exactly the same selection without deleting:
hatfield cache:installed:cleanup --install-dir="$HOME/.local/bin" --dry-run
```

Without `--install-dir`, the command only reclaims caches. It honors the same
`HATFIELD_CACHE_DIR`, `XDG_CACHE_HOME`, and `HOME` precedence as installed sessions.
Unlike ordinary startup, cleanup requires an existing, absolute cache root and
refuses a relative `HATFIELD_CACHE_DIR` before Kernel boot can create a directory.
An unresolved root can therefore produce a nonfatal cleanup warning on a first
install before any ordinary session has created its cache.
Installers clean the invoking user's selected cache root, not other users' or
explicitly different cache roots.

### Shared installs

Artifact reclamation requires a non-root effective user who owns both the install
directory and its `.hatfield-versions` directory, with **no group or other access**
to the versions directory. New per-user versions directories are created `0700`:
a per-user install is runnable only by its owner. An install intended for several
users must be an administrator install, where versions are retained. Root
publication uses shared permissions and never reclaims artifacts.

Existing directories are never chmod'ed automatically. A shared or non-owned
versions directory is skipped and reported while the user's caches are still
reclaimed. To opt an existing install into owner-only reclamation, its owner must
first stop any shared/lockless readers, then tighten the versions directory to
`0700` themselves. An ordinary user running an administrator-owned install is not denied
startup: any artifact-lock failure logs one structured degradation event with the
original error and proceeds without the artifact lock. Collection uses the same
lock mechanism and refuses artifact deletion on lock errors or conflicts.
Cache locking remains active. No permissions are widened. Version
files therefore accumulate in shared/admin installs and need administrator-managed
maintenance after all users have stopped using them.

The Bash installer recursively removes only its own successful `mktemp -d`
workspace, after checking an absolute non-symlink directory with its expected
`hatfield-install.XXXXXX` basename. Output from a failed `mktemp` never arms the
cleanup target. It never recursively deletes installation
directories or caches; all such maintenance goes through the command.

### Uninstall

Exit all Hatfield sessions first. Remove the `hatfield` symlink and its sibling
`.hatfield-versions` directory from the chosen install directory. Older
`hatfield-*.bak` files from pre-versioned local installs are not managed by the
collector; remove those manually if no longer needed. To remove compiled caches,
remove the selected installed cache root (`$XDG_CACHE_HOME/hatfield` or
`$HOME/.cache/hatfield` by default). Project/user settings and session history are
separate and are not removed by uninstalling the command.

### Installer troubleshooting

| Symptom | Likely cause / action |
|---|---|
| `OS '…' not supported` / Windows | Installer is Linux/macOS only; product runtime needs POSIX PHP (`pcntl`/`posix`) — Windows is unsupported |
| Architecture not supported | Native targets are Linux `amd64`/`arm64` and macOS `arm64` |
| Intel macOS native binaries not supported | Omit `--static`; install PHP ≥ 8.5 with required extensions for the PHAR |
| PHP required (PHAR path) | Install PHP ≥ 8.5 with required extensions, or pass `--static` on supported OS/arch |
| Checksum mismatch | Corrupt download or wrong `SHA256SUMS`; retry; do not force-install |
| Candidate smoke failed | Binary/PHAR will not be installed; inspect smoke error; fix PHP/extensions or pick another asset |
| Missing release asset | Confirm the tag published that platform artifact |

## Extension package mirrors

Release splitting mirrors the public Extension API and two project extensions into read-only GitHub/Packagist-facing repositories (`hatfield-extension-api`, `hatfield-ext-task-workflow`, `hatfield-ext-observational-memory`). Package READMEs travel with those mirrors. Core `hatfield_docs` does **not** auto-discover installed extension docs.

## Related

- Process executable resolution: `src/CodingAgent/Runtime/Process/AGENTS.md`
- Docs catalog validation: `castor docs:validate`
