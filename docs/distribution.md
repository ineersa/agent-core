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
| `hatfield.darwin-arm64` | Fused PHP-micro native (macOS arm64, manual) |
| `runtime-linux-amd64.json` | SPC download provenance (Linux x86_64) |
| `runtime-linux-arm64.json` | SPC download provenance (Linux aarch64) |
| `runtime-darwin-arm64.json` | SPC download provenance (macOS arm64, manual) |
| `SHA256SUMS` | SHA-256 for every published payload (five, or seven with macOS) |

Native releases are single-file per target. Amp SQLite workers relaunch the same
fused binary through `--internal-sqlite-worker`. Foreground and background Bash
use the installed runtime to launch their process groups and do not need a
separate PHP CLI.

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
castor distribution:clean
castor distribution:runtime-fingerprint
castor distribution:build-static --require-cached-runtime
castor distribution:build --static --verify --release-version=1.2.3 --commit=$(git rev-parse HEAD)
```

`distribution:info` prints the dist directory, host target, static pins and the
state of each release artifact. `distribution:build` writes a smoked PHAR.
`distribution:build-static` builds the host target only; cross-compilation is not
supported. Each build rewrites `SHA256SUMS` to list every release artifact present in
the dist directory, including a native binary left by an earlier build.
`distribution:verify` requires the PHAR, the host native artifact and `SHA256SUMS`
unless the `--allow-missing-*` flags say otherwise. `distribution:build` and
`distribution:build-static` hold the same worktree-wide lock, so a second build of the
same checkout fails at once until the first ends. With `--static`, `distribution:build` also builds the
host native binary, and with `--verify` it runs `distribution:verify` before the lock
is released: fully with `--static`, otherwise with `--skip-topology --allow-missing-native`.
`distribution:clean` removes dist artifacts and static build caches; `--all` also removes
the static-php-cli clone. `--require-cached-runtime` makes `distribution:build-static` fail
instead of rebuilding a restored compiled runtime that does not verify.

Packaged topology checks cover controller readiness, actual broker/worker and
Messenger child paths, a queue roundtrip, and owned-process shutdown. Native
topology also runs without a separate PHP executable on PATH. These checks do
not run model-driven Bash tool journeys or prove packaged tool cancellation;
source tool tests remain separate coverage.

Run `castor package:local` to build a fresh PHAR and a host-native binary from
the current checkout, then install it as `~/.local/bin/hatfield`. Use
`castor package:local --install-dir=/path/to/bin` to install elsewhere. The task
uses the same supported hosts, [static build toolchain](static-packaging.md),
and smoke checks as `distribution:build-static`. After those checks pass, it
publishes an immutable artifact in `.hatfield-versions/` next to the command
(`.hatfield-versions/<sha256>.phar` for PHP archives, `.hatfield-versions/<sha256>`
for native binaries) and atomically switches the `hatfield` symlink. Existing versioned sessions keep
their original code; new sessions use the new version. The task does not stop
or restart sessions. See the first-install migration requirement below.

| Variable | Meaning |
|---|---|
| `HATFIELD_DIST_DIR` | Dist directory (default `var/tmp/dist`) |
| `HATFIELD_BUILD_VERSION` / `HATFIELD_BUILD_COMMIT` | Embedded identity |
| `HATFIELD_BINARY_PATH` | Executable override for Hatfield subprocesses and packaged-artifact tests |
| `HATFIELD_NATIVE_BINARY_PATH` | Native artifact for native topology and artifact-boot tests |

## Release workflow

On a `v*` tag push, `.github/workflows/release.yml` builds the PHAR and both
Linux binaries, verifies all five payloads including the two provenance files,
publishes the release and updates the extension package mirrors. No macOS runner
is required. Manual dispatch on the default branch warms the Linux runtime caches
without publishing an app release. Other branches do nothing.

To add the Apple Silicon binary later, dispatch the workflow **on the published
tag** (starting with `v0.5.3`), not on `main`:

```bash
gh workflow run release.yml --ref v0.5.3
```

This runs only the macOS job. It checks the five published payloads against
`SHA256SUMS`, builds from the released PHAR, verifies the native binary and adds
`hatfield.darwin-arm64` and `runtime-darwin-arm64.json` to that same release.
It updates `SHA256SUMS` to cover all seven payloads without republishing Linux
binaries or splitting packages again.

The workflow checks for clean system PHP startup before Composer, without
provisioning optional `zstd` for system PHP. Native runtimes must include `zstd`.

Native jobs share a GitHub concurrency group per target to avoid concurrent runtime
publication for that target. The group allows one running and one pending job;
with three overlapping runs, a newer job can replace the pending one. A replaced
job is cancelled; if it belonged to a tag run, that release is not published.

## Changelog

Every release adds a section for its version to the root `CHANGELOG.md` before its
tag is pushed: breaking changes first, with what users and extension authors must do,
then upgrade notes, additions and fixes. Extension API changes are listed there too;
the package README points to it. A release that breaks settings, configuration or
the Extension API raises the minor version while the major version is 0, as
`0.2.0` (tag `v0.2.0`) did.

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

The native binary includes PHP. Use `--static` on Linux (x86_64/ARM64) or on Apple
Silicon macOS if that release includes `hatfield.darwin-arm64`:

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
- Publishes PHP archives as `.hatfield-versions/<sha256>.phar` and native
  executables as `.hatfield-versions/<sha256>` inside `--install-dir` (default
  `~/.local/bin`) through the candidate's `install:publish` command, then atomically
  switches `hatfield` to that immutable file. The physical `.phar` suffix avoids
  Amp's temporary executable copies while preserving archive bytes and GZ
  compression. Bash and local Castor use this same publisher, coordinated with
  collection by a Symfony publication lock.
- Failures must not replace a previous good install.
- Re-running for the same or newer version is the supported upgrade/reinstall path
  (download → verify → smoke → atomic install).
- After successful publication, the Bash installer and `castor package:local` run `cache:installed:cleanup`.
  A cleanup failure prints its original error and a warning; the install remains
  successful. No cleanup runs on ordinary session startup.

This installer requires a release that supports `install:publish`. If an older
candidate lacks that command, installation stops before changing the destination,
shows the candidate's original error, and asks you to use the installer from that
release's Git tag. There is no legacy overwrite fallback or assumed minimum
version number.

### Coexistence and cleanup

The stable `hatfield` command is a symlink to an immutable versioned file
(`.hatfield-versions/<sha256>.phar` for PHP archives and
`.hatfield-versions/<sha256>` for native binaries), so a running session keeps
the version it started with. Existing extensionless versions remain runnable and
are retained while current, previous or locked. The lock, publication-record and
cleanup rules are described in [build and observability](../architecture/build-and-observability.md).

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
