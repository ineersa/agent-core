---
builtin: true
description: Read when installing, upgrading or pinning Hatfield, configuring its first provider, or troubleshooting an installation.
---

# Installation and upgrades

Native binaries support Linux on x86_64/ARM64 and Apple Silicon macOS (ARM64).
Intel macOS is supported through the PHAR with system PHP, not a native binary.
Windows is unsupported.
No repository checkout is required. Choose either the native binary, which includes
PHP, or the PHAR, which uses your system PHP.

## Install the native binary

On Linux or Apple Silicon macOS, run the installer with `--static`.
For Intel macOS, use [the PHAR](#install-the-phar) instead:

```bash
curl --proto '=https' --tlsv1.2 -fsSL \
	https://raw.githubusercontent.com/ineersa/agent-core/main/installer/bash-installer \
	| bash -s -- --static
```

## Install the PHAR

Before installing, provide PHP 8.5 or later with these extensions:

- `pdo_sqlite`, `sqlite3`, `mbstring`, `xml`, `intl`, `curl`, `openssl`
- `pcntl`, `posix`, `tokenizer`, `ctype`, `fileinfo`, `filter`, `iconv`, `phar`

Optional: `zstd` enables ChatGPT request compression. The PHAR works without it.

The PHAR still needs a POSIX-capable host. Downloading it does not make stock
Windows PHP a supported runtime.

The installer selects PHAR when `--static` is absent:

```bash
curl --proto '=https' --tlsv1.2 -fsSL \
	https://raw.githubusercontent.com/ineersa/agent-core/main/installer/bash-installer \
	| bash -s --
```

## Check the installation

Both formats install the `hatfield` command into `~/.local/bin` by default.
If that directory is absent from your shell's `PATH`, add it to your shell startup
configuration. For the current shell:

```bash
export PATH="$HOME/.local/bin:$PATH"
hatfield --version
```

The version command prints the installed release identity. The installer verifies
the asset against the release's `SHA256SUMS` and tests the candidate with `--version`
before replacing an existing installation. A failed verification must not replace
the previous executable.

## Configure a provider

Provider definitions ship disabled. Open the setup screen explicitly:

```bash
hatfield setup
```

Use the Providers tab to enable a provider and configure its credentials. Settings and Extensions are available in the same app. It edits user settings by default; run `hatfield setup --project` from a project to edit that project instead. Then start a session in your project:

```bash
cd /path/to/your/project
hatfield agent
```

Use `/model` to choose an enabled model. See [terminal usage](terminal-usage.md)
for the editor and session commands. For custom or local endpoints, see
[model settings](settings-models.md). Keep secrets in user settings or environment
variables, not committed project settings.

## Upgrade or pin a release

Run the same installer command again to upgrade to the latest release. Keep
`--static` if you use the native format.

To select a specific release, append `--version=vX.Y.Z` after `bash -s --`.
For example, replace `vX.Y.Z` below with a published release tag:

```bash
curl --proto '=https' --tlsv1.2 -fsSL \
	https://raw.githubusercontent.com/ineersa/agent-core/main/installer/bash-installer \
	| bash -s -- --version=vX.Y.Z
```

For a pinned native release, use `bash -s -- --static --version=vX.Y.Z` instead.
To change the destination, append `--install-dir="$HOME/bin"` and put that directory
on `PATH`. Quote `$HOME`; a bare `~` inside `--install-dir=...` does not expand.

Provider catalog updates are separate from executable upgrades. See
[the provider catalog](ai-catalog.md) for `hatfield providers:update`.

## Uninstall and clean up

Quit all Hatfield sessions first. Then remove the `hatfield` link from the install
directory (default `~/.local/bin`) and the `.hatfield-versions` directory next to it.

Installed builds keep caches in `$XDG_CACHE_HOME/hatfield`, or in `~/.cache/hatfield`
when `XDG_CACHE_HOME` is unset. Remove that directory to reclaim the space. Your
settings, sessions and auth tokens in `~/.hatfield/` and in each project's `.hatfield/`
directory are not removed. Delete them yourself if you no longer need them.

To remove unused installed versions and caches without uninstalling, preview first:

```bash
hatfield cache:installed:cleanup --install-dir="$HOME/.local/bin" --dry-run
```

Run the same command without `--dry-run` to apply it.

### Extension updates at interactive startup

Extensions are separate Composer installations. Before an interactive `hatfield`
or `hatfield agent` session loads extensions, Hatfield checks installed extension
packages in both `~/.hatfield/extensions` and the selected project's
`.hatfield/extensions`. Identical physical roots (including symlink aliases) are
checked once. Project-local packages continue to take precedence over user-wide
packages; updating a user-wide package does not override a project-local copy.

Composer must be on `PATH` when installed extensions need checking. Hatfield
resolves updates only for installed packages marked `hatfield-extension` or
declaring `extra.hatfield.extension`, allowing their dependencies to update within
the installation's existing Composer constraints. This includes optional
extensions not currently enabled. No application-level Composer installation or
settings are changed. Explicit pins are preserved. When an update is available,
Hatfield may replace any matching direct `^0.0.<patch>` extension requirement
with `*`, whether generated by the installer or written by the user.

Available updates install automatically without asking for approval. Hatfield
installs the resolved versions from the planned lockfile without resolving again,
and preserves whether development dependencies were installed. Set
`extensions.auto_update: false` (see [settings](settings.md)) to skip checking
and updating.

Composer scripts and plugins are disabled during both checking and installation.
Checking does not change the installation.

A resolution failure or stale plan warns with the underlying error and starts
with the installed versions. An installation failure stops startup: Composer
may have made partial changes, so inspect and repair the named installation
before retrying. Hatfield does not roll back a partial install automatically.

Startup waits up to 60 seconds for active Hatfield automatic installations before
loading extensions, even when automatic updates are off. A lock timeout stops
startup. Running sessions are not blocked by updates, but they can mix old and new
extension code, so restart them after an update.

`agent --controller` commands, workers, child runs and `--no-interaction`
invocations do not check for updates. Same-process `/reload` does not check again
because PHP cannot replace already-declared extension classes. The Extensions tab
in `hatfield setup` installs and configures packages, but does not implicitly
upgrade them.

## Troubleshoot installation

| Symptom | Action |
|---|---|
| `hatfield: command not found` | Check the install directory and your shell's `PATH`. |
| Unsupported OS or architecture | Native binaries require Linux x86_64/ARM64 or Apple Silicon macOS. Intel macOS requires the PHAR. |
| Intel macOS native binaries not supported | Omit `--static` and install PHP 8.5 or later with the required extensions. |
| PHP missing or too old | Install PHP 8.5 or later, or choose `--static` on a supported native platform. |
| Missing PHP extensions | Install the extensions listed above for the PHP executable on `PATH`, or choose `--static` on a supported native platform. |
| Checksum mismatch | Check the download and release checksum. Do not bypass verification. |
| Candidate smoke failed | Read the reported startup error. Correct PHP requirements or select a compatible release asset. |
| Missing release asset | Check that the requested release published your platform's artifact. |
| No usable model | Open the Providers tab in `hatfield setup`, then check `/model` and your credentials. |

See [settings](settings.md) for configuration precedence and [sessions](session-storage.md)
for stored conversations and recovery limitations.
