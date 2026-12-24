<?php

declare(strict_types=1);

/**
 * Dependency management, static analysis, code-style, and security-audit tasks.
 *
 * These are independent tooling tasks — no live LLM dependency,
 * no PHAR dependency, no process-tree management.
 */

use Castor\Attribute\AsTask;
use Symfony\Component\Filesystem\Path;

use function Castor\context;
use function Castor\run;
use function CastorTasks\composer_github_auth_env;
use function CastorTasks\dead_code_cache_root_dir;
use function CastorTasks\ensure_castor_only_stub;
use function CastorTasks\ensure_dead_code_symfony_container_xml;
use function CastorTasks\github_token;
use function CastorTasks\project_root_dir;
use function CastorTasks\regenerate_dead_code_baseline;
use function CastorTasks\regenerate_phpstan_baseline;
use function CastorTasks\regenerate_phpstan_tests_baseline;
use function CastorTasks\run_quiet_command_with_environment;
use function CastorTasks\run_with_environment;
use function CastorTasks\summarize_deptrac_json;
use function CastorTasks\summarize_php_cs_fixer_json;
use function CastorTasks\summarize_phpstan_json;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/shared.php';
require_once __DIR__.'/env.php';

#[AsTask(name: 'update-package', description: 'Update a Composer package and validate the lock file')]
function update_package(string $package): void
{
    $root = project_root_dir();
    // The token goes to the update — the one command that talks to GitHub — through its process
    // environment and outside Castor's run(): Castor prints the environment of a command started
    // through run() when that command fails.
    run_with_environment(
        'composer update --no-interaction --no-progress -- '.escapeshellarg($package),
        composer_github_auth_env('composer', $root),
        $root,
    );
    run(['composer', 'validate', '--check-lock'], context: context()->withWorkingDirectory($root));
}

// ─── Static analysis ──────────────────────────────────────────────

#[AsTask(name: 'deptrac', description: 'Run Deptrac architecture validation')]
function deptrac(): void
{
    $cmd = qa_observability_env_command().' '.\PHP_BINARY.' vendor/bin/deptrac --config-file=depfile.yaml --no-progress --no-ansi'
        .' --formatter=json';
    $exitCode = 0;
    $output = [];
    exec($cmd, $output, $exitCode);
    $output = implode("\n", $output);
    echo $output.\PHP_EOL;
    $summary = summarize_deptrac_json($output);
    if ('' !== $summary) {
        echo $summary;
    }
    if (0 !== $exitCode) {
        fail_quality(sprintf('Deptrac failed with exit code %d', $exitCode));
    }
    exit(0);
}

function run_phpstan_lane(string $configFile, string $cacheSubdir, ?string $path, string $label): void
{
    try {
        ensure_castor_only_stub(project_root_dir().'/'.$cacheSubdir);
    } catch (Throwable $e) {
        fail_quality($e->getMessage());
    }

    $cmd = qa_observability_env_command().' '.\PHP_BINARY.' vendor/bin/phpstan analyse -c '.escapeshellarg($configFile).' --no-progress'
        .' --error-format=json --no-ansi';
    if (null !== $path) {
        $cmd .= ' '.escapeshellarg($path);
    }
    $exitCode = 0;
    $output = [];
    exec($cmd, $output, $exitCode);
    $output = implode("\n", $output);
    echo $output.\PHP_EOL;
    $summary = summarize_phpstan_json($output);
    if ('' !== $summary) {
        echo $summary;
    }
    if (0 !== $exitCode) {
        fail_quality(sprintf('%s failed with exit code %d', $label, $exitCode));
    }
}

#[AsTask(name: 'phpstan', description: 'Run PHPStan static analysis')]
function phpstan(?string $path = null): void
{
    run_phpstan_lane('phpstan.dist.neon', 'var/phpstan', $path, 'PHPStan');
}

#[AsTask(name: 'phpstan:tests', description: 'Run PHPStan static analysis on tests')]
function phpstan_tests(?string $path = null): void
{
    run_phpstan_lane('phpstan.tests.neon', 'var/phpstan-tests', $path, 'PHPStan (tests)');
}

#[AsTask(name: 'phpstan:baseline', description: 'Regenerate the main PHPStan baseline')]
function phpstan_baseline(): void
{
    try {
        ensure_castor_only_stub(project_root_dir().'/var/phpstan');
        $result = regenerate_phpstan_baseline();
    } catch (Throwable $e) {
        fail_quality($e->getMessage());
    }

    echo $result['output'];
    if ('' !== $result['output'] && !str_ends_with($result['output'], "\n")) {
        echo \PHP_EOL;
    }
    if (0 !== $result['exitCode']) {
        fail_quality(sprintf('PHPStan baseline generation failed with exit code %d', $result['exitCode']));
    }
}

#[AsTask(name: 'phpstan:tests:baseline', description: 'Regenerate the test PHPStan baseline')]
function phpstan_tests_baseline(): void
{
    try {
        ensure_castor_only_stub(project_root_dir().'/var/phpstan-tests');
        $result = regenerate_phpstan_tests_baseline();
    } catch (Throwable $e) {
        fail_quality($e->getMessage());
    }

    echo $result['output'];
    if ('' !== $result['output'] && !str_ends_with($result['output'], "\n")) {
        echo \PHP_EOL;
    }
    if (0 !== $result['exitCode']) {
        fail_quality(sprintf('PHPStan (tests) baseline generation failed with exit code %d', $result['exitCode']));
    }
}

#[AsTask(name: 'lsp:check', description: 'Run Symfony Language Tools diagnostics')]
function lsp_check(string $path = ''): void
{
    $args = [
        'symfony',
        'lsp:check',
        '--workspace='.project_root_dir(),
        '--format=json',
        '--environment=dev',
        '--debug',
        '--profile',
        '--verbose',
        '--timeout=90',
    ];
    if ('' !== $path) {
        $args[] = Path::makeAbsolute($path, (string) getcwd());
    }

    $command = qa_symfony_cli_env_command().' '.implode(' ', array_map('escapeshellarg', $args));
    // The CLI sends GITHUB_TOKEN with its release lookup, which is anonymous otherwise.
    $githubToken = github_token();
    $result = run_quiet_command_with_environment(
        timeout_check_command($command, 100),
        null === $githubToken ? [] : ['GITHUB_TOKEN' => $githubToken],
    );
    $output = $result->getOutput();
    $errorOutput = $result->getErrorOutput();
    echo $output;
    if ('' !== $errorOutput) {
        fwrite(\STDERR, $errorOutput);
    }

    $exitCode = $result->getExitCode();
    if (124 === $exitCode) {
        fail_quality('Symfony Language Tools timed out after 100 seconds.');
    }

    $decoded = json_decode($output, true);
    if (!is_array($decoded)) {
        if (127 === $exitCode) {
            fail_quality('Symfony CLI is required to run Symfony Language Tools.');
        }
        fail_quality(sprintf('Symfony Language Tools did not return valid JSON (exit code %d).', $exitCode));
    }

    $version = $decoded['tool']['version'] ?? null;
    if (!is_string($version) || version_compare($version, '0.21.0', '<')) {
        fail_quality('Symfony Language Tools 0.21.0 or newer is required. Install or update it through Symfony CLI.');
    }

    if (true !== ($decoded['complete'] ?? false)) {
        fail_quality('Symfony Language Tools analysis was incomplete.');
    }

    if (0 !== $exitCode) {
        fail_quality(sprintf('Symfony Language Tools failed with exit code %d.', $exitCode));
    }
}

#[AsTask(name: 'dead-code', description: 'Run ShipMonk dead-code detector')]
function dead_code(): void
{
    try {
        ensure_castor_only_stub(dead_code_cache_root_dir());
        ensure_dead_code_symfony_container_xml();
    } catch (Throwable $e) {
        fail_quality($e->getMessage());
    }

    $cmd = qa_observability_env_command().' '.\PHP_BINARY.' vendor/bin/phpstan analyse -c phpstan.dead-code.neon --no-progress'
        .' --error-format=json --no-ansi';
    $exitCode = 0;
    $output = [];
    exec($cmd, $output, $exitCode);
    $output = implode("\n", $output);
    echo $output.\PHP_EOL;
    $summary = summarize_phpstan_json($output);
    if ('' !== $summary) {
        echo $summary;
    }
    if (0 !== $exitCode) {
        fail_quality(sprintf('Dead-code detector failed with exit code %d', $exitCode));
    }
}

#[AsTask(name: 'dead-code:baseline', description: 'Regenerate ShipMonk dead-code baseline')]
function dead_code_baseline(): void
{
    try {
        ensure_castor_only_stub(dead_code_cache_root_dir());
        ensure_dead_code_symfony_container_xml();
        $result = regenerate_dead_code_baseline();
    } catch (Throwable $e) {
        fail_quality($e->getMessage());
    }

    echo $result['output'];
    if ('' !== $result['output'] && !str_ends_with($result['output'], "\n")) {
        echo \PHP_EOL;
    }
    if (0 !== $result['exitCode']) {
        fail_quality(sprintf('Dead-code baseline generation failed with exit code %d', $result['exitCode']));
    }
}

// ─── Coding style ─────────────────────────────────────────────────

#[AsTask(name: 'cs-fix', description: 'Fix coding style')]
function cs_fix(string $path = ''): void
{
    $cmd = qa_observability_env_command().' '.\PHP_BINARY.' vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php --no-ansi'
        .' --format=json --show-progress=none';
    if ('' !== $path) {
        $cmd .= ' '.escapeshellarg($path);
    }
    passthru($cmd, $exitCode);
    if (0 !== $exitCode) {
        fail_quality(sprintf('CS fixer failed with exit code %d', $exitCode));
    }
}

#[AsTask(name: 'cs-check', description: 'Check coding style (dry-run)')]
function cs_check(string $path = ''): void
{
    $cmd = qa_observability_env_command().' '.\PHP_BINARY.' vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php --dry-run --no-ansi'
        .' --format=json --show-progress=none';
    if ('' !== $path) {
        $cmd .= ' '.escapeshellarg($path);
    }
    $exitCode = 0;
    $output = [];
    exec($cmd, $output, $exitCode);
    $output = implode("\n", $output);
    echo $output.\PHP_EOL;
    $summary = summarize_php_cs_fixer_json($output);
    if ('' !== $summary) {
        echo $summary;
    }
    if (0 !== $exitCode) {
        fail_quality(sprintf('CS check failed with exit code %d', $exitCode));
    }
}

#[AsTask(name: 'analyse', description: 'Run static analysis (PHPStan + Deptrac)')]
function analyse(): void
{
    phpstan();
    phpstan_tests();
    deptrac();
}
