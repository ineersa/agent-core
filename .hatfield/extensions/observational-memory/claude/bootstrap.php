<?php

declare(strict_types=1);
use Ineersa\HatfieldExt\ObservationalMemory\Claude\ProcessExec;
use Symfony\Component\Filesystem\Filesystem;

/*
 * Shared bootstrap for the Claude Code and AGY entry points in claude/bin.
 *
 * The plugin directory is a read-only, versioned copy without vendor/. On first
 * start of each plugin version this installs the package's Composer
 * dependencies into the persistent plugin data directory. stdout is reserved
 * for the MCP protocol (and for hooks would reach the conversation or violate
 * AGY's strict protojson output): Composer output and diagnostics go to stderr.
 */

/**
 * @param list<string> $argv
 *
 * @return array{pluginRoot: string, dataDir: string, projectDir: ?string}
 */
function observationalMemoryBootstrap(array $argv = [], bool $requireProjectDir = true): array
{
    $pluginRoot = dirname(__DIR__);
    // Validate host-provided paths before installing anything so nothing is ever
    // installed into, or resolved against, an unexpected directory by accident.
    $dataDir = observationalMemoryDataDir();
    $projectDir = $requireProjectDir ? observationalMemoryProjectDir($argv, $pluginRoot) : null;
    require_once observationalMemoryDependencies($pluginRoot, $dataDir);

    return ['pluginRoot' => $pluginRoot, 'dataDir' => $dataDir, 'projectDir' => $projectDir];
}

function observationalMemoryManifestVersion(string $pluginRoot): string
{
    $manifestFile = is_file($pluginRoot.'/plugin.json') ? $pluginRoot.'/plugin.json' : $pluginRoot.'/.claude-plugin/plugin.json';
    $manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : [];

    return is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : 'dev';
}

/**
 * Each plugin version gets its own installation, keyed by a hash of its
 * generated composer.json (which embeds the version-specific plugin root) and
 * the package's requirements. After an update, running sessions keep the old
 * plugin root: separate installations keep their hooks and MCP servers from
 * re-installing over each other's vendor/.
 */
function observationalMemoryDependencies(string $pluginRoot, string $dataDir): string
{
    $composerJson = [
        'name' => 'local/observational-memory-claude-plugin',
        'type' => 'project',
        'require' => [
            'ineersa/hatfield-ext-observational-memory' => '*@dev',
            // Track the Extension API mirror's main, not its latest tag. Only a release
            // splits the mirror, so it can still lag this plugin; see the check below.
            'ineersa/hatfield-extension-api' => 'dev-main',
        ],
        'repositories' => [['type' => 'path', 'url' => $pluginRoot, 'options' => ['symlink' => true]]],
        'minimum-stability' => 'dev',
        'prefer-stable' => true,
    ];
    $composerJsonText = json_encode($composerJson, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
    $installs = $dataDir.'/install';
    $installDir = $installs.'/'.hash('sha256', $composerJsonText.file_get_contents($pluginRoot.'/composer.json'));
    $autoload = $installDir.'/vendor/autoload.php';
    // Written last: a failed or interrupted install never looks complete.
    $complete = $installDir.'/install.complete';
    if (is_file($complete)) {
        return $autoload;
    }

    if (!is_dir($installs) && !mkdir($installs, 0700, true) && !is_dir($installs)) {
        observationalMemoryFail('cannot create plugin data directory');
    }
    // Concurrent sessions, the MCP server and hooks share the data directory; install once.
    $lock = fopen($dataDir.'/install.lock', 'cb');
    if (false === $lock || !flock($lock, \LOCK_EX)) {
        observationalMemoryFail('cannot lock plugin data directory');
    }
    if (is_file($complete)) {
        return $autoload;
    }

    if (!is_dir($installDir) && !mkdir($installDir, 0700) && !is_dir($installDir)) {
        observationalMemoryFail('cannot create the installation directory');
    }
    file_put_contents($installDir.'/composer.json', $composerJsonText);

    $composer = getenv('COMPOSER_BINARY');
    if (!is_string($composer) || '' === $composer) {
        $composer = 'composer';
    }
    fwrite(\STDERR, "observational-memory: installing Composer dependencies into {$installDir}\n");
    $process = proc_open(
        [$composer, 'update', '--no-dev', '--no-interaction', '--no-progress', '--optimize-autoloader', '--working-dir='.$installDir],
        [0 => ['file', '/dev/null', 'r'], 1 => \STDERR, 2 => \STDERR],
        $pipes,
    );
    if (!is_resource($process) || 0 !== proc_close($process) || !is_file($autoload)) {
        observationalMemoryFail('composer update failed; run it manually in '.$installDir);
    }
    // The Extension API mirror is split only by a release, so dev-main can lag
    // this plugin's host. A host that no longer matches the installed interface
    // is a fatal error when its class loads, which this process cannot catch:
    // load it in a separate process and leave the installation incomplete, so
    // the next start runs composer update again, until the mirror catches up.
    $check = proc_open(
        [\PHP_BINARY, '-d', 'display_errors=stderr', '-r', 'require $argv[1]; exit(class_exists($argv[2]) ? 0 : 1);', '--', $autoload, ProcessExec::class],
        [0 => ['file', '/dev/null', 'r'], 1 => \STDERR, 2 => \STDERR],
        $pipes,
    );
    if (!is_resource($check)) {
        observationalMemoryFail('cannot start PHP to check the installation in '.$installDir);
    }
    if (0 !== proc_close($check)) {
        observationalMemoryFail('the installed Extension API does not match this plugin version; the next start installs again');
    }
    file_put_contents($complete, '');

    require_once $autoload;
    // Installations of removed plugin versions are unusable: their vendor/
    // symlinks the package into the missing plugin root.
    $installed = glob($installs.'/*/composer.json');
    foreach (false === $installed ? [] : $installed as $file) {
        $url = json_decode((string) file_get_contents($file), true)['repositories'][0]['url'] ?? null;
        if (is_string($url) && !is_dir($url)) {
            (new Filesystem())->remove(dirname($file));
        }
    }
    flock($lock, \LOCK_UN);

    return $autoload;
}

function observationalMemoryDataDir(): string
{
    if (false !== getenv('PLUGIN_DATA')) {
        return observationalMemoryAbsoluteEnv('PLUGIN_DATA');
    }
    if (false !== getenv('CLAUDE_PLUGIN_DATA')) {
        return observationalMemoryAbsoluteEnv('CLAUDE_PLUGIN_DATA');
    }
    // Workspace-local AGY plugins export PLUGIN_ROOT without PLUGIN_DATA; keep
    // Composer installs under ANTIGRAVITY_APP_DATA_DIR instead of the workspace.
    if (false !== getenv('PLUGIN_ROOT')) {
        return observationalMemoryAbsoluteEnv('ANTIGRAVITY_APP_DATA_DIR').'/plugin-data/observational-memory';
    }

    observationalMemoryFail('PLUGIN_DATA or CLAUDE_PLUGIN_DATA must be an absolute path; start this through the plugin');
}

/** @param list<string> $argv */
function observationalMemoryProjectDir(array $argv, string $pluginRoot): string
{
    $cliProjectDir = observationalMemoryProjectDirArg($argv);
    if (null !== $cliProjectDir) {
        return observationalMemoryResolveDirectory($cliProjectDir, '--project-dir');
    }
    if (false !== getenv('CLAUDE_PROJECT_DIR')) {
        return observationalMemoryResolveDirectory(observationalMemoryAbsoluteEnv('CLAUDE_PROJECT_DIR'), 'CLAUDE_PROJECT_DIR');
    }
    if (false !== getenv('PLUGIN_ROOT') || false !== getenv('PLUGIN_DATA')) {
        // AGY spawns plugin MCP servers with cwd=PLUGIN_ROOT while PWD inherits
        // the directory the agent session was started in.
        $pluginReal = realpath($pluginRoot);
        foreach ([getenv('PWD'), getcwd()] as $candidate) {
            if (!is_string($candidate) || !str_starts_with($candidate, '/') || str_contains($candidate, '${') || !is_dir($candidate)) {
                continue;
            }
            $resolved = realpath($candidate);
            if (false !== $resolved && $resolved !== $pluginReal) {
                return observationalMemoryTrimPath($resolved);
            }
        }
        observationalMemoryFail('cannot determine project directory; start the agent from a project directory or pass --project-dir');
    }

    return observationalMemoryResolveDirectory(observationalMemoryAbsoluteEnv('CLAUDE_PROJECT_DIR'), 'CLAUDE_PROJECT_DIR');
}

/** @param list<string> $argv */
function observationalMemoryProjectDirArg(array $argv): ?string
{
    $count = count($argv);
    for ($i = 1; $i < $count; ++$i) {
        if ('--project-dir' === $argv[$i]) {
            if ($i + 1 >= $count) {
                observationalMemoryFail('--project-dir requires an absolute directory path');
            }

            return $argv[$i + 1];
        }
        if (str_starts_with($argv[$i], '--project-dir=')) {
            return substr($argv[$i], strlen('--project-dir='));
        }
    }

    return null;
}

function observationalMemoryResolveDirectory(string $path, string $label): string
{
    if (!str_starts_with($path, '/') || str_contains($path, '${')) {
        observationalMemoryFail($label.' must be an absolute path');
    }
    $resolved = realpath($path);
    if (false === $resolved || !is_dir($resolved)) {
        observationalMemoryFail($label.' is not a directory');
    }

    return observationalMemoryTrimPath($resolved);
}

function observationalMemoryAbsoluteEnv(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || !str_starts_with($value, '/') || str_contains($value, '${')) {
        observationalMemoryFail($name.' must be an absolute path; start this through the plugin');
    }

    return observationalMemoryTrimPath($value);
}

function observationalMemoryTrimPath(string $path): string
{
    $trimmed = rtrim($path, '/');

    return '' === $trimmed ? '/' : $trimmed;
}

function observationalMemoryFail(string $message): never
{
    fwrite(\STDERR, 'observational-memory: '.$message."\n");
    exit(1);
}
