<?php

declare(strict_types=1);

/**
 * Distribution packaging tasks: static/native binaries, checksums, verify.
 *
 * Local phar:* tasks remain authoritative for the canonical PHAR.
 * These tasks compose them into release artifacts under var/tmp/dist/.
 */

use Castor\Attribute\AsOption;
use Castor\Attribute\AsTask;
use CastorTasks\CastorCheckLockStore;
use CastorTasks\OwnedTemporaryDirectory;
use Ineersa\CodingAgent\Docs\BuiltinDocsCatalog;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueEnv;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\Hatfield\ExtensionApi\Path\PathResolver;
use Ineersa\SqliteQueue\Client;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/static-runtime.php';

/** Default distribution output directory (worktree-local). */
const HATFIELD_DIST_DIR_DEFAULT = 'var/tmp/dist';

/** Canonical release artifact basenames. */
const HATFIELD_DIST_ARTIFACTS = [
    'hatfield.phar',
    'hatfield.linux-amd64',
    'hatfield.linux-arm64',
    'hatfield.darwin-arm64',
    'runtime-linux-amd64.json',
    'runtime-linux-arm64.json',
    'runtime-darwin-arm64.json',
    'SHA256SUMS',
];

/**
 * Supported static targets: name => [os, arch, host_os, host_arch].
 *
 * @return array<string, array{os: string, arch: string, host_os: string, host_arch: string}>
 */
function distribution_targets(): array
{
    return [
        'linux-amd64' => ['os' => 'linux', 'arch' => 'x86_64', 'host_os' => 'Linux', 'host_arch' => 'x86_64'],
        'linux-arm64' => ['os' => 'linux', 'arch' => 'aarch64', 'host_os' => 'Linux', 'host_arch' => 'aarch64'],
        'darwin-arm64' => ['os' => 'macos', 'arch' => 'aarch64', 'host_os' => 'Darwin', 'host_arch' => 'arm64'],
    ];
}

function distribution_root(): string
{
    return false !== ($_rp = realpath(__DIR__.'/..')) ? $_rp : __DIR__.'/..';
}

function distribution_dir(?string $override = null): string
{
    if (null !== $override && '' !== $override) {
        return str_starts_with($override, '/') ? $override : distribution_root().'/'.$override;
    }
    $env = getenv('HATFIELD_DIST_DIR');
    if (false !== $env && '' !== $env) {
        return str_starts_with($env, '/') ? $env : distribution_root().'/'.$env;
    }

    return distribution_root().'/'.HATFIELD_DIST_DIR_DEFAULT;
}

function distribution_artifact_name(string $target): string
{
    if ('phar' === $target) {
        return 'hatfield.phar';
    }

    return 'hatfield.'.$target;
}

/**
 * @return array{
 *     runtime_revision: int,
 *     static_php_cli_commit: string,
 *     static_php_cli_repository: string,
 *     php_version: string,
 *     php_source_sha256: string,
 *     phpmicro_repository: string,
 *     phpmicro_commit: string,
 *     phpmicro_patch: string,
 *     phpmicro_patch_sha256: string,
 *     extensions: list<string>,
 *     micro_fake_cli: bool
 * }
 */
function distribution_static_pin(): array
{
    $path = distribution_root().'/tools/static/pin.json';
    if (!is_file($path)) {
        throw new RuntimeException('Missing static toolchain pin: '.$path);
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        throw new RuntimeException('Invalid tools/static/pin.json');
    }
    $revision = $data['runtime_revision'] ?? null;
    if (!is_int($revision) || $revision < 1) {
        throw new RuntimeException('tools/static/pin.json runtime_revision must be a positive integer.');
    }
    $commit = $data['static_php_cli_commit'] ?? null;
    $repo = $data['static_php_cli_repository'] ?? null;
    $phpVersion = $data['php_version'] ?? null;
    $phpSha = $data['php_source_sha256'] ?? null;
    $phpmicroRepo = $data['phpmicro_repository'] ?? null;
    $phpmicroCommit = $data['phpmicro_commit'] ?? null;
    $phpmicroPatch = $data['phpmicro_patch'] ?? null;
    $phpmicroPatchSha = $data['phpmicro_patch_sha256'] ?? null;
    $extensions = $data['extensions'] ?? null;
    if (
        !is_string($commit) || '' === $commit
        || !is_string($repo) || '' === $repo
        || !is_string($phpVersion) || '' === $phpVersion
        || !is_string($phpSha) || 1 !== preg_match('/^[a-f0-9]{64}$/', $phpSha)
        || !is_string($phpmicroRepo) || '' === $phpmicroRepo
        || !is_string($phpmicroCommit) || '' === $phpmicroCommit
        || !is_string($phpmicroPatch) || '' === $phpmicroPatch
        || !is_string($phpmicroPatchSha) || 1 !== preg_match('/^[a-f0-9]{64}$/', $phpmicroPatchSha)
        || !is_array($extensions)
    ) {
        throw new RuntimeException('tools/static/pin.json missing required keys (static_php_cli_*, php_version, php_source_sha256, phpmicro_*, phpmicro_patch*, extensions)');
    }
    if (1 !== preg_match('/^\d+\.\d+\.\d+$/', $phpVersion)) {
        throw new RuntimeException('tools/static/pin.json php_version must be an exact patch version (e.g. 8.5.8), got: '.$phpVersion);
    }

    return [
        'runtime_revision' => $revision,
        'static_php_cli_commit' => $commit,
        'static_php_cli_repository' => $repo,
        'php_version' => $phpVersion,
        'php_source_sha256' => $phpSha,
        'phpmicro_repository' => $phpmicroRepo,
        'phpmicro_commit' => $phpmicroCommit,
        'phpmicro_patch' => $phpmicroPatch,
        'phpmicro_patch_sha256' => $phpmicroPatchSha,
        'extensions' => array_values(array_map('strval', $extensions)),
        'micro_fake_cli' => (bool) ($data['micro_fake_cli'] ?? true),
    ];
}

function distribution_host_target(): string
{
    $os = php_uname('s');
    $arch = php_uname('m');
    $osKey = match (true) {
        str_contains($os, 'Linux') => 'linux',
        str_contains($os, 'Darwin') => 'darwin',
        default => throw new RuntimeException('Unsupported host OS for static build: '.$os),
    };
    $archKey = match ($arch) {
        'x86_64', 'amd64' => 'amd64',
        'aarch64', 'arm64' => 'arm64',
        default => throw new RuntimeException('Unsupported host architecture for static build: '.$arch),
    };

    return $osKey.'-'.$archKey;
}

function distribution_assert_host_can_build(string $target): void
{
    $targets = distribution_targets();
    if (!isset($targets[$target])) {
        throw new RuntimeException('Unknown static target: '.$target.'. Supported: '.implode(', ', array_keys($targets)));
    }
    $host = distribution_host_target();
    if ($host !== $target) {
        throw new RuntimeException("Host target {$host} cannot build {$target}. Cross-compilation is not supported; CI owns the matrix.");
    }
}

function distribution_ensure_git_checkout(string $cacheRoot, string $repository, string $commit, string $label): string
{
    if (!is_dir($cacheRoot) && !mkdir($cacheRoot, 0755, true) && !is_dir($cacheRoot)) {
        throw new RuntimeException('Unable to create cache dir: '.$cacheRoot);
    }
    $checkout = $cacheRoot.'/'.$commit;
    if (!is_dir($checkout.'/.git')) {
        if (is_dir($checkout)) {
            \CastorTasks\remove_path_checked($checkout);
        }
        echo "Cloning {$label} @{$commit}...\n";
        \CastorTasks\run_checked(
            'git clone --filter=blob:none '.escapeshellarg($repository).' '.escapeshellarg($checkout)
        );
        \CastorTasks\run_checked(
            'git -C '.escapeshellarg($checkout).' checkout '.escapeshellarg($commit)
        );
    } else {
        $head = trim(\CastorTasks\run_checked('git -C '.escapeshellarg($checkout).' rev-parse HEAD'));
        if ($head !== $commit) {
            \CastorTasks\run_checked('git -C '.escapeshellarg($checkout).' fetch --all');
            \CastorTasks\run_checked(
                'git -C '.escapeshellarg($checkout).' checkout '.escapeshellarg($commit)
            );
            $head = trim(\CastorTasks\run_checked('git -C '.escapeshellarg($checkout).' rev-parse HEAD'));
            if ($head !== $commit) {
                throw new RuntimeException("Unable to checkout {$label} at {$commit} (HEAD={$head})");
            }
        }
    }

    return $checkout;
}

function distribution_ensure_spc_checkout(): string
{
    $pin = distribution_static_pin();

    return distribution_ensure_git_checkout(
        distribution_root().'/var/tmp/static-php-cli',
        $pin['static_php_cli_repository'],
        $pin['static_php_cli_commit'],
        'static-php-cli',
    );
}

/**
 * Ensure pinned phpmicro checkout exists and return its absolute path.
 * Cached under var/tmp/static-php-cli/phpmicro/<commit> so the release cache key covers it.
 */
function distribution_ensure_phpmicro_checkout(): string
{
    $pin = distribution_static_pin();

    return distribution_ensure_git_checkout(
        distribution_root().'/var/tmp/static-php-cli/phpmicro',
        $pin['phpmicro_repository'],
        $pin['phpmicro_commit'],
        'phpmicro',
    );
}

/**
 * Ensure pinned phpmicro checkout, reset the Linux self-path source file, and apply the
 * tracked patch fail-closed. Cached tool checkout only — never touches the monorepo tree.
 *
 * Patch replaces realpath(getauxval(AT_EXECFN)) with realpath("/proc/self/exe") so relative
 * invocation of fused Linux micro binaries does not SIGSEGV when AT_EXECFN sits at a page boundary.
 */
function distribution_prepare_phpmicro_checkout(): string
{
    $pin = distribution_static_pin();
    $checkout = distribution_ensure_phpmicro_checkout();
    $root = distribution_root();
    $patchRel = $pin['phpmicro_patch'];
    $patchPath = $root.'/'.$patchRel;
    if (!is_file($patchPath)) {
        throw new RuntimeException('Missing pinned phpmicro patch: '.$patchPath);
    }
    $actualSha = hash_file('sha256', $patchPath);
    if (false === $actualSha || !hash_equals($pin['phpmicro_patch_sha256'], $actualSha)) {
        throw new RuntimeException('phpmicro patch SHA-256 mismatch for '.$patchPath.' (expected '.$pin['phpmicro_patch_sha256'].', got '.(false === $actualSha ? 'unreadable' : $actualSha).')');
    }

    // Idempotent: dirty/cached prior apply → restore exact pinned file then re-apply.
    \CastorTasks\run_checked(
        'git -C '.escapeshellarg($checkout).' checkout '.escapeshellarg($pin['phpmicro_commit'])
        .' -- '.escapeshellarg('php_micro_fileinfo.c')
    );
    \CastorTasks\run_checked(
        'git -C '.escapeshellarg($checkout).' apply --check '.escapeshellarg($patchPath)
    );
    \CastorTasks\run_checked(
        'git -C '.escapeshellarg($checkout).' apply '.escapeshellarg($patchPath)
    );
    foreach (['config.m4', 'php_micro.c', 'php_micro_fileinfo.c'] as $required) {
        if (!is_file($checkout.'/'.$required)) {
            throw new RuntimeException('Prepared phpmicro checkout is missing '.$required.' under '.$checkout);
        }
    }
    echo "phpmicro prepared @{$pin['phpmicro_commit']} + {$patchRel}\n";

    return $checkout;
}

/**
 * Copy the durable patched phpmicro checkout into a disposable directory for SPC.
 *
 * SPC --custom-local=php-micro:<dir> symlinks source/php-src/sapi/micro to that
 * directory. On hash mismatch the extractor removes the target and follows the
 * symlink, deleting the live git checkout. A throwaway copy keeps the durable
 * cache under var/tmp/static-php-cli/phpmicro/<commit> intact across rebuilds.
 */
function distribution_stage_phpmicro_for_spc(string $checkout, string $commit): string
{
    $stageRoot = distribution_root().'/var/tmp/static-php-cli/phpmicro-disposable';
    if (!is_dir($stageRoot) && !mkdir($stageRoot, 0755, true) && !is_dir($stageRoot)) {
        throw new RuntimeException('Unable to create phpmicro disposable staging dir: '.$stageRoot);
    }
    $stage = $stageRoot.'/'.$commit.'-'.bin2hex(random_bytes(4));
    if (is_dir($stage) || is_link($stage)) {
        \CastorTasks\remove_path_checked($stage);
    }
    // Use Symfony Filesystem/Finder (already imported by helpers.php) instead of a
    // hand-rolled RecursiveIterator copy. ignoreVCS skips the durable .git metadata.
    $filesystem = new Filesystem();
    $filesystem->mkdir($stage);
    $entries = (new Finder())
        ->in($checkout)
        ->ignoreDotFiles(false)
        ->ignoreVCS(true);
    $filesystem->mirror($checkout, $stage, $entries);

    foreach (['config.m4', 'php_micro.c', 'php_micro_fileinfo.c'] as $required) {
        if (!is_file($stage.'/'.$required)) {
            throw new RuntimeException('Disposable phpmicro stage is missing '.$required.' under '.$stage);
        }
    }

    echo "phpmicro disposable stage: {$stage}\n";

    return $stage;
}

/**
 * Locate the official PHP source archive downloaded by SPC and verify its SHA-256.
 * Prefer exact php-{version}.tar.xz under the workdir downloads tree.
 */
function distribution_assert_php_source_sha256(string $workDir, string $phpVersion, string $expectedSha256): void
{
    $expectedName = 'php-'.$phpVersion.'.tar.xz';
    $candidates = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($workDir, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        if ($file->getFilename() === $expectedName) {
            $candidates[] = $file->getPathname();
        }
    }
    if ([] === $candidates) {
        throw new RuntimeException("Official PHP source archive {$expectedName} not found under {$workDir} after SPC download.".' Refusing to continue without fail-closed hash verification.');
    }
    // Prefer downloads/ paths when multiple copies exist; never accept ambiguous mismatched hashes.
    usort($candidates, static function (string $a, string $b) use ($workDir): int {
        $aPref = str_contains($a, $workDir.'/downloads') ? 0 : 1;
        $bPref = str_contains($b, $workDir.'/downloads') ? 0 : 1;
        if ($aPref !== $bPref) {
            return $aPref <=> $bPref;
        }

        return strcmp($a, $b);
    });
    $path = $candidates[0];
    $actual = hash_file('sha256', $path);
    if (false === $actual) {
        throw new RuntimeException('Unable to hash PHP source archive: '.$path);
    }
    if (!hash_equals($expectedSha256, $actual)) {
        throw new RuntimeException("PHP source SHA-256 mismatch for {$path}: expected {$expectedSha256}, got {$actual}");
    }
    foreach (array_slice($candidates, 1) as $extra) {
        $extraHash = hash_file('sha256', $extra);
        if (false !== $extraHash && !hash_equals($expectedSha256, $extraHash)) {
            throw new RuntimeException("Ambiguous PHP source archives: {$path} matches pin but {$extra} has hash {$extraHash}");
        }
    }
    echo "  PHP source SHA-256 verified: {$path}\n";
}

/**
 * Build micro.sfx for the host using pinned SPC + pin.json extensions.
 *
 * @return array{spc: string, micro_sfx: string, work_dir: string}
 */
function distribution_build_micro_sfx(string $target, bool $requireCachedRuntime = false): array
{
    $pin = distribution_static_pin();
    $fingerprintInputs = distribution_runtime_fingerprint_inputs($target, $pin);
    $fingerprint = distribution_runtime_fingerprint_from_inputs($fingerprintInputs);
    $cacheRoot = distribution_root().'/var/tmp/static-runtime';
    $filesystem = new Filesystem();
    $filesystem->mkdir($cacheRoot);
    // Fingerprints share the SPC checkout and disposable phpmicro staging.
    $lock = (new LockFactory(new FlockStore($cacheRoot)))->createLock($target);
    $lock->acquire(true);
    try {
        $cache = $cacheRoot.'/'.$fingerprint;
        $spcBin = distribution_prepare_spc_binary();
        if (distribution_cached_runtime_is_valid($cache, $fingerprint)) {
            echo "Reusing verified native runtime {$fingerprint}\n";

            return ['spc' => $spcBin, 'micro_sfx' => $cache.'/micro.sfx', 'work_dir' => $cache];
        }

        if ($requireCachedRuntime) {
            throw new RuntimeException('Required restored native runtime is incomplete or failed verification: '.$fingerprint);
        }

        echo "Building native runtime {$fingerprint}\n";
        $workDir = distribution_root().'/var/tmp/static-build/'.$fingerprint;
        distribution_compile_runtime($workDir, $spcBin, $pin);
        distribution_cache_runtime($cache, $workDir.'/buildroot/bin', distribution_runtime_provenance($workDir.'/downloads/.cache.json', $fingerprintInputs));

        return ['spc' => $spcBin, 'micro_sfx' => $cache.'/micro.sfx', 'work_dir' => $cache];
    } finally {
        $lock->release();
    }
}

function distribution_prepare_spc_binary(): string
{
    $spcRoot = distribution_ensure_spc_checkout();

    // SPC is a Composer project — vendor/ must exist before bin/spc can boot.
    $spcBin = $spcRoot.'/bin/spc';
    if (!is_dir($spcRoot.'/vendor') && is_file($spcRoot.'/composer.json')) {
        $composer = \CastorTasks\hatfield_phar_composer_bin();
        echo "Installing static-php-cli Composer dependencies...\n";
        \CastorTasks\run_checked(
            escapeshellarg($composer).' install --no-dev --no-interaction --no-progress 2>&1',
            $spcRoot,
            \CastorTasks\composer_github_auth_env($composer, $spcRoot),
        );
    }
    if (!is_file($spcBin)) {
        throw new RuntimeException('static-php-cli binary not found at '.$spcBin);
    }
    if (!is_file($spcRoot.'/vendor/autoload.php')) {
        throw new RuntimeException('static-php-cli vendor/autoload.php missing after composer install in '.$spcRoot);
    }

    return $spcBin;
}

/** @param array{php_version: string, php_source_sha256: string, phpmicro_commit: string, phpmicro_patch: string, extensions: list<string>, micro_fake_cli: bool} $pin */
function distribution_compile_runtime(string $workDir, string $spcBin, array $pin): void
{
    (new Filesystem())->mkdir($workDir);
    // Host toolchain preflight — SPC doctor --auto-fix needs root/sudo; in
    // restricted environments that fails and later zlib/configure errors are opaque.
    $missingTools = [];
    foreach (['re2c', 'flex', 'gperf', 'make', 'cmake'] as $tool) {
        $which = trim((string) shell_exec('command -v '.escapeshellarg($tool).' 2>/dev/null'));
        if ('' === $which) {
            $missingTools[] = $tool;
        }
    }
    $cc = trim((string) shell_exec('command -v cc 2>/dev/null || command -v gcc 2>/dev/null || command -v clang 2>/dev/null'));
    if ('' === $cc) {
        $missingTools[] = 'cc/gcc/clang';
    }
    if ([] !== $missingTools) {
        throw new RuntimeException('Host static build requires build tools that are missing: '.implode(', ', $missingTools).'. Install them (e.g. re2c flex gperf build-essential cmake) or run on CI native runners. SPC doctor --auto-fix needs root/sudo and is not relied on here.');
    }

    echo "SPC doctor...\n";
    try {
        \CastorTasks\run_checked(escapeshellarg($spcBin).' doctor --auto-fix 2>&1', $workDir);
    } catch (Throwable $e) {
        // Intentional local degradation: doctor auto-fix often needs sudo; we already
        // preflighted required tools above. Surface diagnostic and continue.
        echo "SPC doctor warning (continuing after host preflight): {$e->getMessage()}\n";
    }

    $phpmicroPath = distribution_prepare_phpmicro_checkout();
    // SPC --custom-local for php-micro symlinks source/php-src/sapi/micro to the
    // provided directory. On hash mismatch its extractor removes that target and
    // follows the symlink, wiping the live git checkout. Hand SPC a disposable
    // copy so the durable cache under var/tmp/static-php-cli/phpmicro/<commit>
    // survives rebuilds.
    $phpmicroForSpc = distribution_stage_phpmicro_for_spc($phpmicroPath, $pin['phpmicro_commit']);
    $recipe = distribution_runtime_recipe($pin, $phpmicroForSpc);
    echo "SPC download php={$pin['php_version']} phpmicro={$pin['phpmicro_commit']} patch={$pin['phpmicro_patch']}...\n";
    \CastorTasks\run_checked(implode(' ', array_map('escapeshellarg', [$spcBin, ...$recipe['download']])).' 2>&1', $workDir);
    distribution_assert_php_source_sha256($workDir, $pin['php_version'], $pin['php_source_sha256']);

    // SPC patches phar.c only for make micro, then restores the backup. An interrupted
    // micro stage can leave phar.c.bak + a micro_get_filename() reference behind. The
    // next make cli then links that patched object and fails with an undefined symbol.
    // Restore before every build so release rebuilds do not depend on leftover tree state.
    distribution_restore_interrupted_spc_phar_patch($workDir);

    echo "SPC build micro...\n";
    \CastorTasks\run_checked(implode(' ', array_map('escapeshellarg', [$spcBin, ...$recipe['build']])).' 2>&1', $workDir);
}

/**
 * Undo a leftover SPC micro-only phar.c patch before CLI/micro rebuilds.
 *
 * SPC's SourcePatcher::patchMicroPhar() writes phar.c.bak and injects
 * micro_get_filename(); unpatchMicroPhar() restores it after make micro.
 * If that restore never ran, make cli fails linking the patched object.
 */
function distribution_restore_interrupted_spc_phar_patch(string $workDir): void
{
    $pharC = $workDir.'/source/php-src/ext/phar/phar.c';
    $backup = $pharC.'.bak';
    if (!is_file($backup)) {
        return;
    }
    if (!is_file($pharC)) {
        throw new RuntimeException('Interrupted SPC phar patch backup exists but phar.c is missing: '.$pharC);
    }

    $backupContents = (string) file_get_contents($backup);
    if ('' === $backupContents) {
        throw new RuntimeException('Interrupted SPC phar.c.bak is empty; refusing restore: '.$backup);
    }
    if (str_contains($backupContents, 'micro_get_filename')) {
        throw new RuntimeException('Interrupted SPC phar.c.bak still references micro_get_filename; refusing restore: '.$backup);
    }

    echo "Restoring interrupted SPC phar.c patch before CLI/micro rebuild...\n";
    \CastorTasks\copy_file_checked($backup, $pharC);
    \CastorTasks\remove_path_checked($backup);

    $restored = (string) file_get_contents($pharC);
    if (str_contains($restored, 'micro_get_filename')) {
        throw new RuntimeException('Interrupted SPC phar.c restore still references micro_get_filename: '.$pharC);
    }
}

function distribution_combine_micro(string $spcBin, string $microSfx, string $pharPath, string $outputPath, string $workDir): void
{
    if (is_file($outputPath) || is_link($outputPath)) {
        \CastorTasks\remove_path_checked($outputPath);
    }
    $parent = dirname($outputPath);
    if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
        throw new RuntimeException('Unable to create dist output dir: '.$parent);
    }

    \CastorTasks\run_checked(
        escapeshellarg($spcBin).' micro:combine '.escapeshellarg($pharPath)
        .' --with-micro='.escapeshellarg($microSfx)
        .' --output='.escapeshellarg($outputPath)
        .' 2>&1',
        $workDir
    );

    if (!is_file($outputPath) || 0 === filesize($outputPath)) {
        throw new RuntimeException('Static combine produced empty/missing artifact: '.$outputPath);
    }
    chmod($outputPath, 0755);
}

/**
 * Smoke an artifact. When $expectedVersion/$expectedCommit are provided, require
 * exact substrings in --version output (fail closed for release handoff identity).
 */
function distribution_smoke_artifact(
    string $artifactPath,
    bool $isPhar = false,
    ?string $expectedVersion = null,
    ?string $expectedCommit = null,
): void {
    if (!is_file($artifactPath) || filesize($artifactPath) < 1024) {
        throw new RuntimeException('Artifact missing or too small: '.$artifactPath);
    }

    $tmp = sys_get_temp_dir().'/hatfield-dist-smoke-'.bin2hex(random_bytes(6));
    if (!mkdir($tmp, 0755, true) && !is_dir($tmp)) {
        throw new RuntimeException('Unable to create smoke cwd');
    }
    try {
        $home = $tmp.'/home';
        mkdir($home.'/.hatfield', 0755, true);
        \CastorTasks\write_file_checked($home.'/.hatfield/settings.yaml', "ai:\n    default_model: null\n");
        $prefix = 'HOME='.escapeshellarg($home).' APP_ENV=prod';
        if ($isPhar) {
            $prefix .= ' ';
            $cmdBase = $prefix.escapeshellarg(\PHP_BINARY).' '.escapeshellarg($artifactPath);
        } else {
            // Relative invocation from isolated smoke CWD (v0.0.2 publish regression):
            // absolute artifact path masks musl realpath(AT_EXECFN) SIGSEGV on Linux micro.
            // Symlink keeps original dist bytes untouched; realpath of /proc/self/exe still
            // resolves to the fused file after the pinned phpmicro self-path patch.
            $absoluteArtifact = realpath($artifactPath);
            if (false === $absoluteArtifact || !is_file($absoluteArtifact)) {
                throw new RuntimeException('Unable to resolve absolute artifact path for relative smoke: '.$artifactPath);
            }
            $relativeName = 'hatfield';
            $linkPath = $tmp.'/'.$relativeName;
            if (!symlink($absoluteArtifact, $linkPath)) {
                throw new RuntimeException('Unable to create relative smoke symlink: '.$linkPath.' -> '.$absoluteArtifact);
            }
            $prefix .= ' ';
            $cmdBase = $prefix.escapeshellarg('./'.$relativeName);
        }

        $version = \CastorTasks\run_checked($cmdBase.' --version 2>&1', $tmp);
        if (!str_contains($version, 'Hatfield') || !str_contains($version, 'commit')) {
            throw new RuntimeException('--version smoke failed for '.$artifactPath.': '.$version);
        }
        if (null !== $expectedVersion && '' !== $expectedVersion && !str_contains($version, $expectedVersion)) {
            throw new RuntimeException("--version missing expected version {$expectedVersion} for {$artifactPath}: {$version}");
        }
        if (null !== $expectedCommit && '' !== $expectedCommit && !str_contains($version, $expectedCommit)) {
            throw new RuntimeException("--version missing expected commit {$expectedCommit} for {$artifactPath}: {$version}");
        }
        $list = \CastorTasks\run_checked($cmdBase.' list 2>&1', $tmp);
        if (!str_contains($list, 'agent')) {
            throw new RuntimeException('list smoke failed for '.$artifactPath);
        }
        echo "  dist smoke ok: {$artifactPath}\n";
    } finally {
        try {
            \CastorTasks\remove_path_checked($tmp);
        } catch (Throwable $e) {
            fwrite(\STDERR, 'dist smoke cleanup warning: '.$e->getMessage()."\n");
        }
    }
}

/**
 * Resolve the canonical PHAR used as micro:combine input.
 *
 * Release static jobs download the PHAR job's artifact into <dist>/hatfield.phar.
 * That file must be used as-is (smoke only) — never rebuilt/overwritten.
 * Local standalone static builds call phar_ensure+copy only when the dist PHAR is absent.
 *
 * @return array{path: string, source: 'handoff'|'built'}
 */
function distribution_resolve_canonical_phar_for_static(
    string $dist,
    ?string $expectedVersion = null,
    ?string $expectedCommit = null,
): array {
    $pharDest = $dist.'/hatfield.phar';
    if (is_file($pharDest) && filesize($pharDest) > 0) {
        // Exact release handoff: do not rebuild or overwrite.
        distribution_smoke_artifact(
            $pharDest,
            isPhar: true,
            expectedVersion: $expectedVersion,
            expectedCommit: $expectedCommit,
        );
        echo "Using existing dist PHAR handoff (no rebuild): {$pharDest}\n";

        return ['path' => $pharDest, 'source' => 'handoff'];
    }

    // Local standalone: build/ensure then place into dist.
    $pharPath = \CastorTasks\phar_ensure();
    if (!is_dir($dist) && !mkdir($dist, 0755, true) && !is_dir($dist)) {
        throw new RuntimeException('Unable to create dist dir: '.$dist);
    }
    if (is_file($pharDest) || is_link($pharDest)) {
        \CastorTasks\remove_path_checked($pharDest);
    }
    \CastorTasks\copy_file_checked($pharPath, $pharDest);
    chmod($pharDest, 0755);
    distribution_smoke_artifact(
        $pharDest,
        isPhar: true,
        expectedVersion: $expectedVersion,
        expectedCommit: $expectedCommit,
    );
    echo "Built/copied local PHAR into dist: {$pharDest}\n";

    return ['path' => $pharDest, 'source' => 'built'];
}

/**
 * Expected messenger transports for the isolated, extension-free smoke fixture.
 *
 * No extension-agent handlers are registered here, so HeadlessController omits
 * extension_agent. Registered-handler worker execution is covered separately.
 * The tool Fiber consumer also receives agent work; no standalone agent
 * consumer is launched.
 *
 * runtime.ready is emitted AFTER consumers are launched (HeadlessController::run),
 * so topology verification must wait until these transports appear.
 *
 * @return list<string>
 */
function distribution_expected_messenger_transports(): array
{
    return [
        'run_control',
        'llm',
        'tool',
        'scheduler_default',
        'mcp',
    ];
}

/**
 * Read a process cmdline via /proc (Linux) or portable ps (macOS).
 */
function distribution_read_process_cmdline(int $pid): string
{
    if ($pid <= 0) {
        return '';
    }
    $cmd = trim((string) @file_get_contents('/proc/'.$pid.'/cmdline'));
    if ('' !== $cmd) {
        return str_replace("\0", ' ', $cmd);
    }
    $ps = [];
    @exec('ps -p '.escapeshellarg((string) $pid).' -o args= 2>/dev/null', $ps);

    return trim(implode(' ', $ps));
}

/** Start identity protects title-rewritten workers against PID reuse. */
function distribution_process_start_identity(int $pid): string
{
    $stat = @file_get_contents('/proc/'.$pid.'/stat');
    if (false !== $stat && false !== ($end = strrpos($stat, ')'))) {
        $fields = explode(' ', trim(substr($stat, $end + 1)));

        return $fields[19] ?? '';
    }
    $output = [];
    exec('ps -p '.escapeshellarg((string) $pid).' -o lstart= 2>/dev/null', $output);

    return trim(implode("\n", $output));
}

/** Never signal root, foreign-UID, or live-session-tagged processes. */
function distribution_can_signal_owned_pid(int $pid): bool
{
    if (0 === posix_geteuid() || @fileowner('/proc/'.$pid) !== posix_geteuid()) {
        return false;
    }
    $env = @file_get_contents('/proc/'.$pid.'/environ');

    return false !== $env && !preg_match('/(?:^|\x00)HATFIELD_SESSION_ID=/', $env);
}
/**
 * True when pid is alive AND still matches the captured cmdline.
 *
 * PID reuse with a different cmdline is treated as gone (not a leak).
 * /proc preferred; portable `ps` fallback for macOS.
 */
function distribution_owned_pid_still_alive(int $pid, string $expectedCmdline, ?string $start = null): bool
{
    if ($pid <= 0) {
        return false;
    }
    $alive = is_dir('/proc/'.$pid);
    if (!$alive) {
        // Portable fallback when /proc is absent (macOS CI runners).
        $ps = [];
        @exec('ps -p '.escapeshellarg((string) $pid).' -o pid= 2>/dev/null', $ps);
        $alive = [] !== $ps && '' !== trim(implode('', $ps));
    }
    if (!$alive) {
        return false;
    }
    if (null !== $start && distribution_process_start_identity($pid) !== $start) {
        return false;
    }
    $current = distribution_read_process_cmdline($pid);
    if ('' === $current) {
        // PID exists but cmdline unreadable — treat as still alive (fail closed).
        return true;
    }
    if ($current === $expectedCmdline) {
        return true;
    }
    // Minor argv rewriting still counts as the same owned process.
    if ('' !== $expectedCmdline && (str_contains($current, $expectedCmdline) || str_contains($expectedCmdline, $current))) {
        return true;
    }

    // Alive but unrelated cmdline => PID reuse, not a leak.
    return false;
}

/**
 * Direct children of $ppid via pgrep -P.
 *
 * Exit 0 = rows, exit 1 = no children, anything else = hard error.
 *
 * @return list<int>
 */
function distribution_pgrep_children(int $ppid): array
{
    $output = [];
    $exit = 0;
    // Capture stderr: a broken pgrep must not be mistaken for "no children".
    exec('pgrep -P '.escapeshellarg((string) $ppid).' 2>&1', $output, $exit);
    if (0 === $exit) {
        $pids = [];
        foreach ($output as $line) {
            $child = (int) trim($line);
            if ($child > 0) {
                $pids[] = $child;
            }
        }

        return $pids;
    }
    if (1 === $exit) {
        return [];
    }

    throw new RuntimeException('Native topology smoke: pgrep -P failed (exit '.$exit.') for ppid '.$ppid.".\n".implode("\n", $output));
}

/**
 * Collect descendant process command lines for a controller pid.
 *
 * Walks pgrep -P through the full tree, including separate-PGID descendants.
 * Inconclusive inspection must fail. Session siblings are not owned children.
 *
 * Capture owned PIDs WHILE THE CONTROLLER IS ALIVE. After exit, orphans are
 * reparented so pgrep -P <dead-controller> returns nothing and can false-pass.
 *
 * @return list<array{pid: int, cmdline: string, start?: string}>
 */
function distribution_collect_descendant_cmdlines(int $rootPid): array
{
    if ($rootPid <= 0) {
        throw new RuntimeException('Native topology smoke: invalid controller pid');
    }

    $found = [];
    $queue = [$rootPid];
    $seen = [$rootPid => true];
    while ([] !== $queue) {
        $ppid = array_shift($queue);
        foreach (distribution_pgrep_children($ppid) as $child) {
            if ($child <= 0 || isset($seen[$child])) {
                continue;
            }
            $seen[$child] = true;
            $queue[] = $child;
            $cmd = distribution_read_process_cmdline($child);
            $found[] = ['pid' => $child, 'cmdline' => $cmd, 'start' => distribution_process_start_identity($child)];
        }
    }

    // Process groups do not change parentage. A session-wide scan would also
    // capture unrelated siblings when this controller inherits the QA session.

    return $found;
}

/**
 * After graceful controller stop, assert every pre-captured owned PID is gone
 * (or PID reused with a different cmdline).
 *
 * Fail-closed: still throws when survivors remain after wait. Before throw,
 * best-effort cleanup signals ONLY pre-captured owned PIDs/controller whose
 * current cmdline still matches the snapshot (PID-reuse protected). Never
 * broad pgrep/session/process-group kills; never root/unrelated/session workers.
 *
 * @param list<array{pid: int, cmdline: string, start?: string}> $ownedSnapshot
 */
function distribution_assert_owned_pids_gone(array $ownedSnapshot, int $controllerPid, string $controllerCmdline, float $waitSeconds = 5.0): void
{
    $deadline = microtime(true) + $waitSeconds;
    $survivors = [];
    do {
        $survivors = [];
        if ($controllerPid > 0 && distribution_owned_pid_still_alive($controllerPid, $controllerCmdline)) {
            $survivors[] = '#'.$controllerPid.' controller still alive: '.distribution_read_process_cmdline($controllerPid);
        }
        foreach ($ownedSnapshot as $row) {
            $pid = $row['pid'];
            $cmdline = $row['cmdline'];
            if ($pid <= 0) {
                continue;
            }
            if (distribution_owned_pid_still_alive($pid, $cmdline, $row['start'] ?? null)) {
                $survivors[] = '#'.$pid.' '.$cmdline.' (now: '.distribution_read_process_cmdline($pid).')';
            }
        }
        if ([] === $survivors) {
            return;
        }
        usleep(100_000);
    } while (microtime(true) < $deadline);

    // Pre-cleanup diagnostics are the failure contract; cleanup is best-effort only.
    $preCleanup = $survivors;
    distribution_signal_pre_captured_owned_survivors($ownedSnapshot, $controllerPid, $controllerCmdline);

    throw new RuntimeException("Native topology smoke: owned PIDs survived shutdown (pre-captured while controller alive; pgrep -P after exit is not used):\n".implode("\n", $preCleanup));
}

/**
 * TERM then brief wait then KILL only unchanged pre-captured owned PIDs.
 *
 * Re-checks distribution_owned_pid_still_alive before every signal so PID
 * reuse cannot hit an unrelated process. Scoped to the smoke-owned snapshot
 * only — never process groups, sessions, or discovery via pgrep.
 *
 * @param list<array{pid: int, cmdline: string, start?: string}> $ownedSnapshot
 */
function distribution_signal_pre_captured_owned_survivors(array $ownedSnapshot, int $controllerPid, string $controllerCmdline): void
{
    /** @var list<array{pid: int, cmdline: string, start?: string}> $targets */
    $targets = [];
    if ($controllerPid > 0) {
        $targets[] = ['pid' => $controllerPid, 'cmdline' => $controllerCmdline];
    }
    foreach ($ownedSnapshot as $row) {
        if (($row['pid'] ?? 0) > 0) {
            $targets[] = $row;
        }
    }

    foreach ($targets as $row) {
        $pid = $row['pid'];
        $cmdline = $row['cmdline'];
        if (!distribution_owned_pid_still_alive($pid, $cmdline, $row['start'] ?? null)) {
            continue;
        }
        if (distribution_can_signal_owned_pid($pid)) {
            @posix_kill($pid, \SIGTERM);
        }
    }

    usleep(200_000);

    foreach ($targets as $row) {
        $pid = $row['pid'];
        $cmdline = $row['cmdline'];
        if (!distribution_owned_pid_still_alive($pid, $cmdline, $row['start'] ?? null)) {
            continue;
        }
        if (distribution_can_signal_owned_pid($pid)) {
            @posix_kill($pid, \SIGKILL);
        }
    }
}

/** Executable identity survives Amp's process-title rewrite. */
function distribution_read_process_executable(int $pid): string
{
    if (is_dir('/proc')) {
        $path = @readlink('/proc/'.$pid.'/exe');
        if (false === $path) {
            throw new RuntimeException('Native topology smoke: cannot read executable for PID '.$pid);
        }

        return $path;
    }
    // Darwin ps comm follows argv[0]. lsof's first text vnode is the actual
    // executable, independent of Amp changing its process title to amp-process.
    $process = new Process(['/usr/sbin/lsof', '-a', '-p', (string) $pid, '-d', 'txt', '-F0n']);
    $process->mustRun();

    return distribution_lsof_executable($process->getOutput());
}

function distribution_lsof_executable(string $output): string
{
    foreach (explode("\0", $output) as $field) {
        $field = ltrim($field, "\n");
        if (str_starts_with($field, 'n/')) {
            $path = substr($field, 1);
            $resolved = realpath($path);

            return false !== $resolved ? $resolved : $path;
        }
    }

    throw new RuntimeException('Native topology smoke: executable text vnode is missing.');
}
/**
 * Assert every expected messenger transport relaunches through the native binary.
 *
 * @param list<array{pid: int, cmdline: string, start?: string}> $descendants
 */
function distribution_assert_native_messenger_topology(string $artifactPath, array $descendants): void
{
    distribution_assert_packaged_messenger_topology($artifactPath, $descendants, isPhar: false);
}

/**
 * Validate worker identity and command shapes for native and PHP + PHAR launches.
 *
 * @param list<array{pid: int, cmdline: string, start?: string}> $descendants
 */
function distribution_assert_packaged_messenger_topology(string $artifactPath, array $descendants, bool $isPhar): void
{
    $resolved = realpath($artifactPath);
    $resolvedArtifact = false !== $resolved ? $resolved : $artifactPath;
    $resolvedPhp = realpath(\PHP_BINARY);
    $expectedWorkerExecutable = $isPhar ? (false !== $resolvedPhp ? $resolvedPhp : \PHP_BINARY) : $resolvedArtifact;
    $artifactBase = basename($resolvedArtifact);
    $dump = [];
    foreach ($descendants as $row) {
        $dump[] = '#'.$row['pid'].' '.$row['cmdline'];
    }
    $dumpText = implode("\n", $dump);

    if ([] === $descendants) {
        throw new RuntimeException("Native topology smoke: process inspection returned zero descendants after runtime.ready.\n".'Artifact: '.$resolvedArtifact."\n".'This is a hard failure (never soft-pass). Ensure /proc and pgrep are available.');
    }

    $brokerLines = [];
    $helperLines = [];
    $workerPids = [];
    $workerLaunchers = [];
    $consumeLines = [];
    foreach ($descendants as $row) {
        if (str_contains($row['cmdline'], 'sqlite-queue:broker')) {
            $brokerLines[] = $row['cmdline'];
        }
        if ('amp-process' === trim($row['cmdline'])) {
            $workerExecutable = distribution_read_process_executable($row['pid']);
            if ($workerExecutable !== $expectedWorkerExecutable) {
                throw new RuntimeException('Native topology smoke: actual Amp worker executable mismatch: '.$workerExecutable);
            }
            $helperLines[] = $row['cmdline'];
            $workerPids[] = $row['pid'];
            echo '  packaged topology: actual Amp worker #'.$row['pid'].' exe='.$workerExecutable."\n";
        }
        if ($isPhar && str_contains($row['cmdline'], '--internal-sqlite-worker')
            && str_contains($row['cmdline'], $resolvedArtifact)
            && str_contains($row['cmdline'], 'phar://')
            && str_contains($row['cmdline'], '/vendor/fabpot/amphp-sqlite3/src/Internal/worker.php')) {
            $workerLaunchers[] = $row;
        }
        if (str_contains($row['cmdline'], 'messenger:consume')) {
            $consumeLines[] = $row['cmdline'];
        }
    }
    if ([] === $brokerLines) {
        throw new RuntimeException("Native topology smoke: no sqlite-queue:broker descendant observed after runtime.ready.\nDescendants:\n".$dumpText);
    }
    if ([] === $helperLines) {
        throw new RuntimeException("Native topology smoke: no Amp SQLite worker launched through the same Hatfield binary after runtime.ready.\nDescendants:\n".$dumpText);
    }
    if ($isPhar) {
        // Amp's POSIX shell waits for the title-rewritten worker. Correlate its
        // packaged argv with the actual worker, not merely an unrelated wrapper.
        $packagedWorkerObserved = false;
        foreach ($workerLaunchers as $launcher) {
            if ([] !== array_intersect($workerPids, distribution_pgrep_children($launcher['pid']))) {
                $packagedWorkerObserved = true;
                echo '  packaged topology: launcher #'.$launcher['pid']." uses PHP + PHAR --internal-sqlite-worker with the bundled SQLite worker\n";
                break;
            }
        }
        if (!$packagedWorkerObserved) {
            throw new RuntimeException("PHAR topology smoke: actual Amp worker has no packaged internal-worker launcher with a bundled PHAR SQLite worker.\nDescendants:\n".$dumpText);
        }
    }
    if ([] === $consumeLines) {
        throw new RuntimeException("Native topology smoke: no messenger:consume descendants observed.\nDescendants:\n".$dumpText);
    }

    $joined = implode("\n", $consumeLines);
    foreach (distribution_expected_messenger_transports() as $transport) {
        if (!str_contains($joined, $transport)) {
            throw new RuntimeException("Native topology smoke: expected messenger transport '{$transport}' not observed after runtime.ready.\nmessenger:consume lines:\n".$joined."\nAll descendants:\n".$dumpText);
        }
    }

    foreach ([...$brokerLines, ...$consumeLines] as $line) {
        $usesArtifact = str_contains($line, $resolvedArtifact) || str_contains($line, $artifactBase);
        $usesSource = str_contains($line, 'bin/console');
        $usesSystemPhpPrefix = (bool) preg_match('#(?:^|\s)(?:/usr/bin/php|/usr/local/bin/php|php)\s+#', $line)
            && !str_starts_with(trim($line), $resolvedArtifact)
            && !str_starts_with(trim($line), $artifactBase);

        if ($usesSource && !$usesArtifact) {
            throw new RuntimeException("Native topology smoke: controller child uses source bin/console instead of native artifact.\n".'line: '.$line);
        }
        if (!$isPhar && $usesSystemPhpPrefix) {
            throw new RuntimeException("Native topology smoke: controller child relaunched via system PHP instead of fused native binary.\n".'line: '.$line);
        }
        if ($isPhar && !str_starts_with(trim($line), $expectedWorkerExecutable.' '.$resolvedArtifact.' ')) {
            throw new RuntimeException("PHAR topology smoke: controller child does not use the packaged PHP + PHAR argv.\nline: ".$line);
        }
        if (!$usesArtifact) {
            throw new RuntimeException("Native topology smoke: controller child does not reference native artifact path.\n".'expected artifact: '.$resolvedArtifact."\n".'line: '.$line);
        }
    }
}

/**
 * Prove native binary can spawn headless controller and messenger children through itself.
 *
 * Hard requirements:
 * - wait for runtime.ready, then wait until expected messenger transports are present
 * - every messenger:consume cmdline must relaunch the same native path (not system PHP/source)
 * - inconclusive process inspection fails with diagnostics
 * - after shutdown, no owned descendants may survive
 */
function distribution_smoke_native_process_topology(string $artifactPath): void
{
    distribution_smoke_packaged_process_topology($artifactPath, isPhar: false);
}

/** Prove packaged broker/worker operation and full-tree shutdown without a model call. */
function distribution_smoke_packaged_process_topology(string $artifactPath, bool $isPhar): void
{
    if (!is_file($artifactPath)) {
        throw new RuntimeException('Native topology smoke: artifact missing: '.$artifactPath);
    }
    $resolvedArtifactPath = realpath($artifactPath);
    $artifactPath = false !== $resolvedArtifactPath ? $resolvedArtifactPath : $artifactPath;

    $tmp = sys_get_temp_dir().'/hatfield-packaged-topo-'.bin2hex(random_bytes(6));
    if (!mkdir($tmp, 0755, true) && !is_dir($tmp)) {
        throw new RuntimeException('Native topology smoke: unable to create temp dir');
    }
    mkdir($tmp.'/home/.hatfield', 0755, true);
    // Recover an empty fixture session at startup so its run and broker owner agree.
    mkdir($tmp.'/.hatfield/sessions/1', 0755, true);
    \CastorTasks\write_file_checked($tmp.'/.hatfield/sessions/1/events.jsonl', '');
    mkdir($tmp.'/scratch', 0700);
    $settings = $tmp.'/home/.hatfield/settings.yaml';
    if (realpath($tmp).'/home/.hatfield' !== realpath(dirname($settings)) || file_exists($settings) || is_link($settings)) {
        throw new RuntimeException('Packaged smoke settings path is not disposable.');
    }
    \CastorTasks\write_file_checked($settings, "ai:\n  default_model: null\n");

    // Relocate and rename the artifact so children cannot depend on its build path.
    // Native acceptance still copies only the one executable, with no interpreter.
    $installDir = $tmp.'/install';
    mkdir($installDir, 0755, true);
    $launchPath = $installDir.'/hatfield-renamed'.($isPhar ? '.phar' : '');
    \CastorTasks\copy_file_checked($artifactPath, $launchPath);
    chmod($launchPath, 0755);

    // macOS /var resolves to /private/var; launch with the same path the argv assertion expects.
    $launchPath = realpath($launchPath);
    if (false === $launchPath) {
        throw new RuntimeException('Packaged topology smoke: unable to resolve copied artifact path.');
    }

    $commandPath = $launchPath;
    if ($isPhar) {
        // Installed PHARs launch the stable symlink; Phar::running(false) must
        // still resolve the physical .phar path so Amp does not stage a copy.
        $installLink = $installDir.'/hatfield';
        if (!symlink($launchPath, $installLink)) {
            throw new RuntimeException('Packaged topology smoke: unable to create stable install symlink: '.$installLink);
        }
        $commandPath = $installLink;
    }

    $sessionId = '1';
    $queuePaths = SessionSqliteQueuePaths::forSession(
        $tmp.'/.hatfield/sessions',
        $sessionId,
    );
    $queueEnv = SessionSqliteQueueEnv::processEnv($queuePaths);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $env = [
        'HOME' => $tmp.'/home',
        'TMPDIR' => $tmp.'/scratch',
        'APP_ENV' => 'prod',
        'APP_DEBUG' => '0',
        'HATFIELD_CWD' => $tmp,
        'HATFIELD_BINARY_PATH' => $launchPath,
        'HATFIELD_SESSION_ID' => $sessionId,
        ...$queueEnv,
    ];
    $fullEnv = [];
    foreach (getenv() as $k => $v) {
        $fullEnv[$k] = $v;
    }
    // PHARs use the system interpreter. Native topology must relaunch the
    // renamed artifact without finding a separate PHP interpreter on PATH.
    $fullEnv['PATH'] = dirname(\PHP_BINARY).':/usr/bin:/bin';
    if (!$isPhar) {
        $bin = $tmp.'/bin';
        mkdir($bin, 0700);
        $finder = new ExecutableFinder();
        foreach (['bash', 'ps'] as $name) {
            $path = $finder->find($name);
            if (null === $path || !symlink($path, $bin.'/'.$name)) {
                throw new RuntimeException('Unable to prepare isolated native topology PATH: '.$name);
            }
        }
        $fullEnv['PATH'] = $bin;
    }
    foreach ($env as $k => $v) {
        $fullEnv[$k] = $v;
    }

    $cmd = [...($isPhar ? [\PHP_BINARY] : []), $commandPath, 'agent', '--controller', '--cwd='.$tmp];
    $proc = proc_open($cmd, $descriptors, $pipes, $tmp, $fullEnv);
    if (!is_resource($proc)) {
        \CastorTasks\remove_path_checked($tmp);
        throw new RuntimeException('Failed to start native controller for topology smoke');
    }

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + 25.0;
    $ready = false;
    $controllerPid = 0;
    $controllerCmdline = '';
    /** @var list<array{pid: int, cmdline: string, start?: string}> $ownedSnapshot */
    $ownedSnapshot = [];
    try {
        while (microtime(true) < $deadline) {
            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk) && '' !== $chunk) {
                $stdout .= $chunk;
            }
            $errChunk = stream_get_contents($pipes[2]);
            if (is_string($errChunk) && '' !== $errChunk) {
                $stderr .= $errChunk;
            }
            if (str_contains($stdout, 'runtime.ready') || str_contains($stdout, '"type":"runtime.ready"')) {
                $ready = true;
                break;
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                // Drain remaining pipes before diagnosing early exit.
                $chunk = stream_get_contents($pipes[1]);
                if (is_string($chunk) && '' !== $chunk) {
                    $stdout .= $chunk;
                }
                $errChunk = stream_get_contents($pipes[2]);
                if (is_string($errChunk) && '' !== $errChunk) {
                    $stderr .= $errChunk;
                }
                break;
            }
            usleep(50_000);
        }
        if (!$ready) {
            $status = proc_get_status($proc);
            throw new RuntimeException("Native topology smoke: runtime.ready not observed.\n".'controller running: '.($status['running'] ? 'yes' : 'no')."\n".'controller exitcode: '.var_export($status['exitcode'], true)."\nstdout:\n".substr($stdout, -2000)."\nstderr:\n".substr($stderr, -2000));
        }

        $status = proc_get_status($proc);
        $controllerPid = $status['pid'];
        if ($controllerPid <= 0) {
            throw new RuntimeException("Native topology smoke: controller pid unavailable\nstdout:\n".substr($stdout, -2000)."\nstderr:\n".substr($stderr, -2000));
        }
        $controllerCmdline = distribution_read_process_cmdline($controllerPid);
        if ('' === $controllerCmdline) {
            $controllerCmdline = $launchPath.' agent --controller';
        }

        // Consumers are launched before runtime.ready; still wait until expected transports are visible.
        $transportsReady = false;
        $descendants = [];
        $transportDeadline = microtime(true) + 15.0;
        $inspectionError = null;
        while (microtime(true) < $transportDeadline) {
            // Keep draining controller pipes so child-launch failures stay visible.
            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk) && '' !== $chunk) {
                $stdout .= $chunk;
            }
            $errChunk = stream_get_contents($pipes[2]);
            if (is_string($errChunk) && '' !== $errChunk) {
                $stderr .= $errChunk;
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $inspectionError = new RuntimeException(
                    'controller exited while waiting for messenger topology (exitcode='.var_export($status['exitcode'], true).')'
                );
                break;
            }
            try {
                $descendants = distribution_collect_descendant_cmdlines($controllerPid);
                if ($isPhar) {
                    distribution_assert_packaged_messenger_topology($launchPath, $descendants, isPhar: true);
                } else {
                    distribution_assert_native_messenger_topology($launchPath, $descendants);
                }
                $transportsReady = true;
                break;
            } catch (Throwable $e) {
                // Keep polling until deadline; last error is rethrown with pipe tails.
                $last = $e;
            }
            usleep(100_000);
        }
        if (!$transportsReady) {
            $msg = null !== $inspectionError
                ? $inspectionError->getMessage()
                : (isset($last) ? $last->getMessage() : 'expected messenger transports never appeared');
            throw new RuntimeException("Native topology smoke: failed after runtime.ready while waiting for messenger consumers.\n".$msg."\nstdout:\n".substr($stdout, -2000)."\nstderr:\n".substr($stderr, -2000));
        }

        $ownedSnapshot = $descendants;

        if ($isPhar) {
            $stagedPharCopies = glob($tmp.'/scratch/phar-*.phar');
            if (is_array($stagedPharCopies) && [] !== $stagedPharCopies) {
                throw new RuntimeException('Packaged topology smoke: Amp staged PHAR copies at broker readiness: '.implode(', ', $stagedPharCopies));
            }
        }

        // Prove the same broker can enqueue/reserve/ack through the Amp worker.
        $client = Client::connect($queuePaths->endpointPath, 5.0);
        try {
            // Isolated queue: Messenger consumers never select this name, so the
            // host Client cannot race the live run_control worker for the body.
            $proofQueue = 'packaged_topology_proof';
            $messageId = $client->send($proofQueue, 'native-topology-proof');
            if ($messageId < 1) {
                throw new RuntimeException('Native topology smoke: SEND returned non-positive id '.$messageId);
            }
            $delivery = $client->receive($proofQueue);
            if (null === $delivery) {
                throw new RuntimeException('Native topology smoke: RECEIVE returned empty after SEND');
            }
            if ($delivery->id !== $messageId || 'native-topology-proof' !== $delivery->body) {
                throw new RuntimeException('Native topology smoke: RECEIVE did not return the sent payload');
            }
            $client->acknowledge($delivery->receipt);
            if (null !== $client->receive($proofQueue)) {
                throw new RuntimeException('Native topology smoke: queue still had a delivery after ACK');
            }
            echo "  packaged topology: enqueue/reserve/ack ok (id={$messageId})\n";
        } finally {
            $client->close();
        }

        // Capture owned PIDs WHILE controller is still alive. After exit, orphans
        // reparent and pgrep -P <dead-controller> false-passes.
        // Keep the entire captured descendant tree, including title-rewritten
        // amp-process workers. Command markers alone only identify wrappers.
        $ownedSnapshot = $descendants;
        if ([] === $ownedSnapshot) {
            throw new RuntimeException('Native topology smoke: topology passed but owned PID snapshot is empty');
        }
        echo "  packaged topology: runtime.ready + broker/worker/consumers via renamed {$launchPath}\n";
        echo '  packaged topology: captured '.count($ownedSnapshot)." owned descendant PIDs before shutdown\n";
    } finally {
        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $status = proc_get_status($proc);
        if ($status['running']) {
            // Closing stdin requests normal controller shutdown. Never signal a
            // HATFIELD_SESSION_ID-tagged process, even this isolated smoke fixture.
            // Retain the parent's 7s stop budget for the shared 5s consumer/broker drain.
            $waitUntil = microtime(true) + 7.0;
            while (microtime(true) < $waitUntil) {
                // Keep output pipes open and drained during normal EOF shutdown.
                // Closing them early can turn a graceful log write into SIGPIPE.
                $stdout .= stream_get_contents($pipes[1]);
                $stderr .= stream_get_contents($pipes[2]);
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(50_000);
            }
            $status = proc_get_status($proc);
            if ($status['running']) {
                throw new RuntimeException('Native topology smoke: controller did not stop after stdin EOF; retained runtime '.$tmp.' (pid '.$status['pid'].')');
            }
        }
        foreach ([1, 2] as $fd) {
            fclose($pipes[$fd]);
        }
        $exitCode = $status['exitcode'];
        $closeCode = proc_close($proc);
        if (-1 === $exitCode) {
            $exitCode = $closeCode;
        }

        // Assert pre-captured owned PIDs are gone (or PID reused with different cmdline).
        if ($controllerPid > 0 && [] !== $ownedSnapshot) {
            try {
                distribution_assert_owned_pids_gone($ownedSnapshot, $controllerPid, $controllerCmdline, 5.0);
            } catch (Throwable $e) {
                throw new RuntimeException($e->getMessage().'; retained runtime '.$tmp, previous: $e);
            }
        }
        if (0 !== $exitCode) {
            throw new RuntimeException('Packaged topology smoke: controller exit '.$exitCode.' after stdin EOF; retained runtime '.$tmp."\nstderr:\n".substr($stderr, -2000));
        }
        echo '  packaged topology: stdin EOF exit=0; captured owned tree stopped before cleanup'."\n";

        try {
            \CastorTasks\remove_path_checked($tmp);
        } catch (Throwable $e) {
            fwrite(\STDERR, 'packaged topology cleanup warning: '.$e->getMessage()."\n");
        }
    }
}

/** List every release artifact present in the dist directory, so a later verify finds each one. */
function distribution_write_sha256sums(string $distDir): string
{
    $lines = [];
    foreach (HATFIELD_DIST_ARTIFACTS as $name) {
        if ('SHA256SUMS' === $name) {
            continue;
        }
        $path = $distDir.'/'.$name;
        if (!is_file($path)) {
            continue;
        }
        $hash = hash_file('sha256', $path);
        if (false === $hash) {
            throw new RuntimeException('Unable to hash '.$path);
        }
        $lines[] = $hash.'  '.$name;
    }
    sort($lines);
    $out = $distDir.'/SHA256SUMS';
    \CastorTasks\write_file_checked($out, implode("\n", $lines).([] !== $lines ? "\n" : ''));

    return $out;
}

function distribution_verify_sha256sums(string $distDir): void
{
    $sums = $distDir.'/SHA256SUMS';
    if (!is_file($sums)) {
        throw new RuntimeException('SHA256SUMS missing in '.$distDir);
    }
    $lines = file($sums, \FILE_IGNORE_NEW_LINES);
    if (false === $lines) {
        throw new RuntimeException('Unable to read SHA256SUMS');
    }
    $listed = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ('' === $line || str_starts_with($line, '#')) {
            continue;
        }
        if (!preg_match('/^([a-f0-9]{64})  (.+)$/', $line, $m)) {
            throw new RuntimeException('Invalid SHA256SUMS line: '.$line);
        }
        $path = $distDir.'/'.$m[2];
        if (!is_file($path)) {
            throw new RuntimeException('SHA256SUMS references missing file: '.$m[2]);
        }
        $actual = hash_file('sha256', $path);
        if ($actual !== $m[1]) {
            throw new RuntimeException("Checksum mismatch for {$m[2]}: expected {$m[1]}, got {$actual}");
        }
        $listed[$m[2]] = true;
    }

    // Require checksum coverage for every present native artifact. Execution of
    // foreign-platform binaries stays on matching matrix runners / host smoke.
    foreach (array_keys(distribution_targets()) as $target) {
        $native = distribution_artifact_name($target);
        $nativePath = $distDir.'/'.$native;
        if (!is_file($nativePath)) {
            continue;
        }
        if (!isset($listed[$native])) {
            throw new RuntimeException('SHA256SUMS missing native artifact: '.$native);
        }
    }

    echo "SHA256SUMS verified for {$distDir}\n";
}

#[AsTask(name: 'distribution:info', description: 'Show distribution artifact paths and host target')]
function distribution_info(): void
{
    $dist = distribution_dir();
    echo 'Dist dir: '.$dist.\PHP_EOL;
    echo 'Host target: '.distribution_host_target().\PHP_EOL;
    $pin = distribution_static_pin();
    echo 'SPC commit: '.$pin['static_php_cli_commit'].\PHP_EOL;
    echo 'PHP version: '.$pin['php_version'].\PHP_EOL;
    echo 'phpmicro commit: '.$pin['phpmicro_commit'].\PHP_EOL;
    echo 'phpmicro patch: '.$pin['phpmicro_patch'].\PHP_EOL;
    echo 'phpmicro patch sha256: '.$pin['phpmicro_patch_sha256'].\PHP_EOL;
    echo 'Extensions: '.implode(',', $pin['extensions']).\PHP_EOL;
    foreach (HATFIELD_DIST_ARTIFACTS as $name) {
        $path = $dist.'/'.$name;
        $state = is_file($path) ? filesize($path).' bytes' : 'missing';
        echo "  {$name}: {$state}\n";
    }
}

/**
 * The worktree-wide distribution build lock: builds share var/tmp staging and the
 * static runtime caches. It fails closed while another build holds it. The lock file is
 * opened close-on-exec, so a smoke process that outlives its build cannot keep it.
 */
function distribution_build_lock(string $directory): LockInterface
{
    require_once __DIR__.'/CastorCheckLockStore.php';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the distribution lock directory: '.$directory);
    }
    $lock = (new LockFactory(new CastorCheckLockStore($directory)))->createLock('distribution-build', ttl: null);
    if (!$lock->acquire()) {
        throw new RuntimeException(sprintf('Another distribution build holds the lock "distribution-build" in %s. Run again when it ends.', $directory));
    }

    return $lock;
}

#[AsTask(name: 'distribution:build', description: 'Build canonical PHAR into dist/ and generate checksums, under the distribution build lock')]
function distribution_build(
    #[AsOption(description: 'Output directory (default var/tmp/dist)')]
    ?string $output = null,
    #[AsOption(description: 'Release version to embed (HATFIELD_BUILD_VERSION)')]
    ?string $releaseVersion = null,
    #[AsOption(description: 'Commit SHA to embed')]
    ?string $commit = null,
    #[AsOption(description: 'Also build the host static binary from the PHAR')]
    bool $static = false,
    #[AsOption(description: 'Verify the dist directory afterwards: fully with --static, otherwise PHAR-only without native topology')]
    bool $verify = false,
): void {
    $lock = distribution_build_lock(distribution_root().'/var/tmp');
    try {
        distribution_build_phar($output, $releaseVersion, $commit);
        if ($static) {
            distribution_build_static_binary(target: null, output: $output, releaseVersion: $releaseVersion, commit: $commit, requireCachedRuntime: false);
        }
        if ($verify) {
            distribution_verify(output: $output, skipTopology: !$static, allowMissingNative: !$static);
        }
    } finally {
        $lock->release();
    }
}

function distribution_build_phar(?string $output, ?string $releaseVersion, ?string $commit): void
{
    if (null !== $releaseVersion && '' !== $releaseVersion) {
        putenv('HATFIELD_BUILD_VERSION='.$releaseVersion);
        $_ENV['HATFIELD_BUILD_VERSION'] = $releaseVersion;
    }
    if (null !== $commit && '' !== $commit) {
        putenv('HATFIELD_BUILD_COMMIT='.$commit);
        $_ENV['HATFIELD_BUILD_COMMIT'] = $commit;
    }

    $expectedVersion = (null !== $releaseVersion && '' !== $releaseVersion) ? $releaseVersion : null;
    $expectedCommit = (null !== $commit && '' !== $commit) ? $commit : null;

    $pharPath = \CastorTasks\phar_build();
    $dist = distribution_dir($output);
    if (!is_dir($dist) && !mkdir($dist, 0755, true) && !is_dir($dist)) {
        throw new RuntimeException('Unable to create dist dir: '.$dist);
    }
    $dest = $dist.'/hatfield.phar';
    if (is_file($dest)) {
        \CastorTasks\remove_path_checked($dest);
    }
    \CastorTasks\copy_file_checked($pharPath, $dest);
    chmod($dest, 0755);
    distribution_smoke_artifact(
        $dest,
        isPhar: true,
        expectedVersion: $expectedVersion,
        expectedCommit: $expectedCommit,
    );
    distribution_write_sha256sums($dist);
    echo "Distribution PHAR ready: {$dest}\n";
}

#[AsTask(name: 'distribution:build-static', description: 'Build host-native static binary from canonical PHAR')]
function distribution_build_static(
    #[AsOption(description: 'Target (linux-amd64|linux-arm64|darwin-arm64); default host')]
    ?string $target = null,
    #[AsOption(description: 'Output directory (default var/tmp/dist)')]
    ?string $output = null,
    #[AsOption(description: 'Release version to embed (HATFIELD_BUILD_VERSION)')]
    ?string $releaseVersion = null,
    #[AsOption(description: 'Commit SHA to embed')]
    ?string $commit = null,
    #[AsOption(description: 'Require the restored compiled runtime to pass verification instead of rebuilding')]
    bool $requireCachedRuntime = false,
): void {
    // The lock is not re-entrant: distribution:build calls the unlocked body directly.
    $lock = distribution_build_lock(distribution_root().'/var/tmp');
    try {
        distribution_build_static_binary($target, $output, $releaseVersion, $commit, $requireCachedRuntime);
    } finally {
        $lock->release();
    }
}

/** Build the native binary; callers hold the distribution build lock. */
function distribution_build_static_binary(?string $target, ?string $output, ?string $releaseVersion, ?string $commit, bool $requireCachedRuntime): void
{
    $target ??= distribution_host_target();
    distribution_assert_host_can_build($target);

    $expectedVersion = (null !== $releaseVersion && '' !== $releaseVersion) ? $releaseVersion : null;
    $expectedCommit = (null !== $commit && '' !== $commit) ? $commit : null;

    // Env identity is only for local rebuild path when dist PHAR is absent.
    // Release handoff uses the already-embedded PHAR from the PHAR job.
    if (null !== $expectedVersion) {
        putenv('HATFIELD_BUILD_VERSION='.$expectedVersion);
        $_ENV['HATFIELD_BUILD_VERSION'] = $expectedVersion;
    }
    if (null !== $expectedCommit) {
        putenv('HATFIELD_BUILD_COMMIT='.$expectedCommit);
        $_ENV['HATFIELD_BUILD_COMMIT'] = $expectedCommit;
    }

    $dist = distribution_dir($output);
    if (!is_dir($dist) && !mkdir($dist, 0755, true) && !is_dir($dist)) {
        throw new RuntimeException('Unable to create dist dir: '.$dist);
    }
    $resolved = distribution_resolve_canonical_phar_for_static($dist, $expectedVersion, $expectedCommit);
    $pharDest = $resolved['path'];

    $built = distribution_build_micro_sfx($target, $requireCachedRuntime);
    $out = $dist.'/'.distribution_artifact_name($target);
    distribution_combine_micro($built['spc'], $built['micro_sfx'], $pharDest, $out, $built['work_dir']);
    distribution_smoke_artifact(
        $out,
        isPhar: false,
        expectedVersion: $expectedVersion,
        expectedCommit: $expectedCommit,
    );
    distribution_smoke_native_process_topology($out);
    (new Filesystem())->copy($built['work_dir'].'/provenance.json', $dist.'/runtime-'.$target.'.json', true);
    distribution_write_sha256sums($dist);
    echo "Static binary ready: {$out} (phar source={$resolved['source']})\n";
}

#[AsTask(name: 'package:local', description: 'Build and install the current checkout as a host-native Hatfield binary')]
function package_local(
    #[AsOption(description: 'Install directory (default ~/.local/bin)')]
    ?string $installDir = null,
): void {
    $target = distribution_host_target();
    $destination = PathResolver::resolve($installDir ?? '~/.local/bin', distribution_root()).'/hatfield';
    $build = OwnedTemporaryDirectory::allocate(distribution_root().'/var/tmp', 'package-local-'.bin2hex(random_bytes(8)));
    try {
        distribution_build(output: $build->path, static: true);
        distribution_install_local_binary($build->path.'/'.distribution_artifact_name($target), $destination);
    } finally {
        $build->remove();
    }

    echo "Installed {$destination}. Existing versioned sessions keep their artifact; restart pre-versioned sessions.\n";
    distribution_cleanup_installed($destination);
}

/** Maintenance failure must not invalidate an already published installation. */
function distribution_cleanup_installed(string $destination): void
{
    try {
        $cleanup = new Process([$destination, 'cache:installed:cleanup', '--install-dir='.dirname($destination)]);
        $cleanup->mustRun(static function (string $type, string $buffer): void {
            echo $buffer;
        });
    } catch (Throwable $exception) {
        // Intentional post-install degradation: preserve the original error.
        echo 'WARNING: installed successfully, but installed-artifact cleanup failed: '.$exception->getMessage()."\n";
    }
}

/** Invoke the candidate's single lock-coordinated publisher before changing anything. */
function distribution_install_local_binary(string $artifact, string $destination): void
{
    if ('hatfield' !== basename($destination)) {
        throw new RuntimeException('The stable installed command must be named hatfield: '.$destination);
    }
    $publish = new Process([$artifact, 'install:publish', '--source='.$artifact, '--install-dir='.dirname($destination)]);
    $publish->mustRun(static function (string $type, string $buffer): void {
        echo $buffer;
    });
}

#[AsTask(name: 'distribution:checksums', description: 'Generate SHA256SUMS for artifacts in dist dir')]
function distribution_checksums(
    #[AsOption(description: 'Output directory (default var/tmp/dist)')]
    ?string $output = null,
): void {
    $dist = distribution_dir($output);
    if (!is_dir($dist)) {
        throw new RuntimeException('Dist dir missing: '.$dist);
    }
    $path = distribution_write_sha256sums($dist);
    echo "Wrote {$path}\n";
}

#[AsTask(name: 'distribution:verify', description: 'Verify dist artifacts: sizes, checksums, smokes')]
function distribution_verify(
    #[AsOption(description: 'Output directory (default var/tmp/dist)')]
    ?string $output = null,
    #[AsOption(description: 'Skip native process topology smoke (still may require native artifact)')]
    bool $skipTopology = false,
    #[AsOption(description: 'Allow missing hatfield.phar (default: required)')]
    bool $allowMissingPhar = false,
    #[AsOption(description: 'Allow missing host static artifact (default: required)')]
    bool $allowMissingNative = false,
): void {
    $dist = distribution_dir($output);
    if (!is_dir($dist)) {
        throw new RuntimeException('Dist dir missing: '.$dist);
    }

    $phar = $dist.'/hatfield.phar';
    if (is_file($phar)) {
        distribution_smoke_artifact($phar, isPhar: true);
        // Hard packaged-content proof: defaults/themes/migrations/selected docs present.
        distribution_assert_phar_bundled_resources($phar);
        distribution_smoke_packaged_process_topology($phar, isPhar: true);
    } elseif (!$allowMissingPhar) {
        throw new RuntimeException('distribution:verify requires hatfield.phar in '.$dist);
    } else {
        echo "Note: hatfield.phar missing in {$dist}\n";
    }

    $hostArtifact = $dist.'/'.distribution_artifact_name(distribution_host_target());
    if (is_file($hostArtifact)) {
        distribution_smoke_artifact($hostArtifact, isPhar: false);
        if (!$skipTopology) {
            distribution_smoke_native_process_topology($hostArtifact);
        }
    } elseif (!$allowMissingNative) {
        throw new RuntimeException('distribution:verify requires host static artifact '.$hostArtifact.' (build with castor distribution:build-static). Topology/CI must not soft-pass.');
    } else {
        echo "Note: host static artifact missing ({$hostArtifact})\n";
    }

    if (is_file($dist.'/SHA256SUMS')) {
        distribution_verify_sha256sums($dist);
    } else {
        throw new RuntimeException('distribution:verify requires SHA256SUMS in '.$dist);
    }

    echo "distribution:verify ok\n";
}

/**
 * Assert the PHAR archive contains bundled defaults, themes, migrations, selected docs.
 */
function distribution_assert_phar_bundled_resources(string $pharPath): void
{
    if (!is_file($pharPath)) {
        throw new RuntimeException('PHAR missing for bundled-resource proof: '.$pharPath);
    }
    $phar = new Phar($pharPath);
    $required = [
        'config/hatfield.defaults.yaml',
        'config/themes/catppuccin-mocha.yaml',
        'migrations/application/Version20260601152619.php',
        'vendor/amphp/parallel/src/Context/Internal/process-runner.php',
        'vendor/fabpot/amphp-sqlite3/src/Internal/worker.php',
    ];
    foreach ($required as $entry) {
        if (!isset($phar[$entry])) {
            throw new RuntimeException('PHAR missing bundled entry: '.$entry);
        }
        if ($phar[$entry]->isLink()) {
            throw new RuntimeException('PHAR entry must be materialized file, not symlink: '.$entry);
        }
    }

    $root = \CastorTasks\project_root_dir();
    $catalog = (new BuiltinDocsCatalog())->discover($root);
    $expected = [];
    foreach ($catalog as $entry) {
        $expected[$entry['relativePath']] = true;
        if (!isset($phar[$entry['relativePath']])) {
            throw new RuntimeException('PHAR missing selected built-in doc: '.$entry['relativePath']);
        }
        if ($phar[$entry['relativePath']]->isLink()) {
            throw new RuntimeException('PHAR built-in doc must be regular file: '.$entry['relativePath']);
        }
        $uri = 'phar://'.$pharPath.'/'.$entry['relativePath'];
        $packaged = file_get_contents($uri);
        $source = file_get_contents($entry['absolutePath']);
        if (false === $packaged || false === $source || $packaged !== $source) {
            throw new RuntimeException('PHAR built-in doc bytes must match source: '.$entry['relativePath']);
        }
    }
    // Exact Markdown inventory under both canonical archive doc roots, and
    // reject ANY archive entry under the vendor path-package Extension API docs tree.
    $canonicalPrefixes = [
        BuiltinDocsCatalog::CORE_DOCS_RELATIVE.'/',
        BuiltinDocsCatalog::EXTENSION_API_DOCS_RELATIVE.'/',
    ];
    $vendorApiDocsPrefix = 'vendor/ineersa/hatfield-extension-api/docs/';
    foreach (new RecursiveIteratorIterator($phar) as $file) {
        /** @var PharFileInfo $file */
        if (!$file->isFile()) {
            continue;
        }
        $rel = str_replace('\\', '/', $file->getPathname());
        if (str_contains($rel, '.phar/')) {
            $rel = substr($rel, strpos($rel, '.phar/') + strlen('.phar/'));
        }
        if (str_starts_with($rel, $vendorApiDocsPrefix) || $rel === rtrim($vendorApiDocsPrefix, '/')) {
            throw new RuntimeException('PHAR must not ship vendor path-package Extension API docs entry: '.$rel);
        }
        if (!str_ends_with($rel, '.md')) {
            continue;
        }
        $isCanonical = false;
        foreach ($canonicalPrefixes as $prefix) {
            if (str_starts_with($rel, $prefix)) {
                $isCanonical = true;
                break;
            }
        }
        if (!$isCanonical) {
            continue;
        }
        if (!isset($expected[$rel])) {
            throw new RuntimeException('PHAR contains unmarked/extra documentation file: '.$rel);
        }
    }

    if (isset($phar['internal-docs/settings.md'])) {
        throw new RuntimeException('PHAR must not contain legacy internal-docs projection');
    }
    echo '  phar bundled resources: ok ('.count($expected)." selected docs)\n";
}

#[AsTask(name: 'distribution:clean', description: 'Remove dist artifacts and static build caches')]
function distribution_clean(
    #[AsOption(description: 'Also remove static-php-cli clone cache')]
    bool $all = false,
): void {
    $dist = distribution_dir();
    if (is_dir($dist)) {
        \CastorTasks\remove_path_checked($dist);
        echo "Removed {$dist}\n";
    }
    foreach (['static-build', 'static-runtime'] as $directory) {
        $path = distribution_root().'/var/tmp/'.$directory;
        if (is_dir($path)) {
            \CastorTasks\remove_path_checked($path);
            echo "Removed {$path}\n";
        }
    }
    if ($all) {
        $spc = distribution_root().'/var/tmp/static-php-cli';
        if (is_dir($spc)) {
            \CastorTasks\remove_path_checked($spc);
            echo "Removed {$spc}\n";
        }
    }
}
