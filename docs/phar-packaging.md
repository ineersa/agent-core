# PHAR packaging

Platform-neutral `hatfield.phar` for hosts with PHP ≥ 8.5 and required extensions.

Related: [distribution.md](distribution.md) · [static-packaging.md](static-packaging.md)

## System PHP requirements

Keep synchronized across `composer.json` `ext-*`, `bin/console` PHAR guard,
`installer/bash-installer`, and this doc:

- `php` ≥ 8.5
- `ext-pdo_sqlite`, `ext-mbstring`, `ext-xml`, `ext-intl`, `ext-curl`, `ext-openssl`,
  `ext-pcntl`, `ext-posix`, `ext-tokenizer`, `ext-ctype`, `ext-fileinfo`, `ext-filter`, `ext-iconv`, `ext-phar`,
  `ext-sqlite3`

`ext-sqlite3` is required by the session-owned sqlite-queue broker Amp driver. `tools/static/pin.json` may still list a deliberate SFX **superset** for native builds — not identical to this system-PHAR list.

`ext-zstd` is optional: without it, ChatGPT requests use uncompressed JSON.

## Castor tasks

```bash
castor phar:build
castor phar:ensure
castor phar:clean
castor phar:info
castor docs:validate
```

| Variable | Meaning |
|---|---|
| `HATFIELD_PHAR_PATH` | Override PHAR output path |
| `HATFIELD_PHAR_STAGING_DIR` | Absolute, symlink-free parent for a unique temporary staging directory; the parent and existing entries are preserved. Default: the system temporary directory |
| `HATFIELD_PHAR_BOX_BIN` | Override Box binary |
| `HATFIELD_BUILD_VERSION` / `HATFIELD_BUILD_COMMIT` | Embedded build identity |
| `HATFIELD_BINARY_PATH` | Runtime/test executable override |

## Build pipeline

Implemented in `.castor/helpers.php`:

1. Fresh staging of `bin/`, `src/`, `config/`, `migrations/`, public Extension API package, and **selected** built-in docs.
2. Selected docs are Markdown files marked `builtin: true` under:
   - `docs/*.md`
   - `.hatfield/extensions/extension-api/docs/*.md`
3. Docs are copied as regular files at those canonical paths (no `internal-docs/`, no full unmarked `docs/` tree).
4. Embed build identity; staging Composer `--no-dev`; Box compile; smoke.

### Staging directory

Each build stages in its own `source-<hex>/` directory and removes it when it ends, also after a failure. By default that directory is inside the private directory of the QA run, or outside a run inside a `qa-pid-<pid>-<hex>/` directory that the Castor process removes when it exits. Both are in the system temporary directory (`TMPDIR`, or `/tmp`), which must be writable and outside the checkout; there is no fallback to the checkout. The finished PHAR and its freshness marker are written to the PHAR output path, not to staging.

One build needs up to about 240 MiB of temporary space: about 80 MiB of staging, and about 160 MiB that Box and PHP use in the system temporary directory while they write the archive. With the default location, a build stops before staging when less than 320 MiB is free.

A build killed outside a QA run, for example with Ctrl+C, can leave its `qa-pid-<pid>-<hex>/` directory behind. Nothing reclaims it: remove it once that process is gone, or let it go when the system temporary directory is emptied.

Freshness (`phar:ensure`) fingerprints the complete packaged input set including each selected doc file. Changing a marked doc invalidates the PHAR; unmarked repository docs do not need to be staged.

## Runtime model

Writable state lives under the runtime CWD (`.hatfield/`) and the user's `~/.hatfield/`, never inside the archive.
`AppResourceLocator` resolves bundled defaults/themes/docs from the app root (`phar://…` when running the archive).
Installed PHAR versions use the physical `.hatfield-versions/<sha256>.phar` name so Amp worker launches do not copy the archive; published bytes keep their GZ compression.

## Tests

```bash
castor test --filter=PharSmokeTest
castor test --filter=HatfieldDocsToolTest
```

PHAR smoke asserts exact selected docs as regular files and absence of `internal-docs/` and unmarked docs.
