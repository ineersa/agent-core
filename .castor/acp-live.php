<?php

declare(strict_types=1);

use Castor\Attribute\AsTask;
use CastorTasks\OwnedTemporaryDirectory;
use Ineersa\CodingAgent\Tests\Support\ExtensionAgentCassetteConnection;
use Symfony\Component\Yaml\Yaml;

use function CastorTasks\initialize_standalone_qa_run;
use function CastorTasks\maybe_reexec_castor_task_under_pi_bwrap;
use function CastorTasks\pi_bwrap_already_inside;
use function CastorTasks\pi_bwrap_disabled_by_env;
use function CastorTasks\pi_bwrap_script_available;
use function CastorTasks\project_root_dir;
use function CastorTasks\report_path;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/shared.php';

#[AsTask(name: 'test:acp-live', description: 'Run the ACP acceptance scenarios against a live Hatfield process and llama_cpp/flash (not part of castor check)')]
function test_acp_live(): void
{
    // As for the agent, the whole task runs in the sandbox when the wrapper is there: the scenarios then prove
    // what the process tree of an agent gets, not only what this shell gets.
    maybe_reexec_castor_task_under_pi_bwrap('test:acp-live');
    echo pi_bwrap_already_inside()
        ? "Running under pi-bwrap.\n"
        : 'Running without pi-bwrap: '.match (true) {
            pi_bwrap_disabled_by_env() => 'HATFIELD_BWRAP=0.',
            !pi_bwrap_script_available() => 'the wrapper script is not available.',
            default => 'the Castor executable was not found.',
        }."\n";

    echo "\n=== ACP live acceptance scenarios (live llama_cpp/flash) ===\n\n";

    $root = project_root_dir();
    // Read the operator's settings before entering isolated QA HOME. Never write them.
    $connection = ExtensionAgentCassetteConnection::load($root, $root);

    initialize_standalone_qa_run();
    // Inside the directory of this run: its finalizer removes that with the run, whatever ends the task.
    $runId = getenv('HATFIELD_QA_RUN_ID');
    if (!\is_string($runId) || '' === $runId) {
        throw new RuntimeException('The QA run of this task has no id.');
    }
    $private = OwnedTemporaryDirectory::allocate($root.'/var/tmp/'.$runId, 'acp-live-'.bin2hex(random_bytes(8)), 0700);
    $private->assertOwned();
    $settings = $private->path.'/connection.yaml';
    file_put_contents($settings, Yaml::dump($connection));
    chmod($settings, 0600);

    // Nothing in the block below ends the process: exit() skips finally, and the connection must not outlive the run.
    $failure = null;
    $result = ['exitCode' => -1, 'output' => 'no result', 'duration' => 0.0];
    try {
        // umask 077: the connection, the settings of every scenario and what they record stay private to the run.
        $prefix = 'umask 077; '.qa_observability_env_command().' APP_ENV=test ';
        $migrate = run_test_db_migrate_bounded($prefix.\PHP_BINARY.' bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration');
        if (0 !== $migrate['exitCode']) {
            $failure = 'acp-live test database migration failed: '.$migrate['output'];
        }

        // Before any scenario. A run that cannot reach its model proves nothing: it fails with the exact blocker.
        $failure ??= acp_live_model_blocker($connection);

        if (null === $failure) {
            // Not run_test_command_bounded(): its cap is the gate's 210 s, and a live model is slower than that. The
            // gate and its budget are untouched; every scenario still runs on protocol events, never on a wait.
            $result = run_commands_parallel(
                ['acp-live' => [
                    'cmd' => $prefix.'HATFIELD_PRIVATE_CASSETTE_DIR='.escapeshellarg($private->path).' '.\PHP_BINARY.' vendor/bin/phpunit'
                        .' --group=acp-live --colors=never --no-progress --fail-on-all-issues --display-all-issues'
                        .' --log-junit='.report_path('phpunit-acp-live.junit.xml'),
                    'log' => report_path('test-acp-live.log'),
                ]],
                // A safety cap for the whole suite: one that reaches it hung, and its log says where.
                ['acp-live' => 900],
            )['acp-live'] ?? $result;
        }
    } finally {
        unlink($settings);
        $private->remove();
    }

    if (null !== $failure) {
        fail_quality($failure);
    }

    if ('' !== $result['output']) {
        echo $result['output'];
    }
    echo acp_live_scenario_durations();

    $summary = read_suite_junit_summary('acp-live');
    if ('' !== $summary) {
        echo "{$summary}\n";
    }

    if (124 === $result['exitCode']) {
        fail_quality(sprintf('ACP live scenarios timed out after %.1fs', $result['duration']));
    }
    if (0 !== $result['exitCode']) {
        fail_quality(sprintf('ACP live scenarios failed in %.1fs (exit code %d)', $result['duration'], $result['exitCode']));
    }
    echo sprintf("\nOK (%.1fs)\n", $result['duration']);
    exit(0);
}

/**
 * Asks the model for one token, before any scenario.
 *
 * Returns null once it answered. Anything else is the exact blocker, so that the run is never reported as passed or
 * skipped when its model is not there.
 *
 * @param array{base_url: non-empty-string, api_key: ?string} $connection
 */
function acp_live_model_blocker(array $connection): ?string
{
    $url = rtrim($connection['base_url'], '/').'/chat/completions';
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if (null !== $connection['api_key'] && '' !== $connection['api_key']) {
        $headers[] = 'Authorization: Bearer '.$connection['api_key'];
    }

    // The curl extension, not Symfony HttpClient: inside the Castor phar, its internals are those of the phar.
    $handle = curl_init($url);
    if (false === $handle) {
        return 'The model did not answer at '.$url.': curl_init() failed.';
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode([
            'model' => 'flash',
            'messages' => [['role' => 'user', 'content' => 'Say hi.']],
            'max_tokens' => 1,
        ], \JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        // A safety cap: an endpoint that answers does so at once.
        CURLOPT_TIMEOUT => 60,
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);

    if (false === $body) {
        return 'The model did not answer at '.$url.': '.$error;
    }
    if (200 !== $status) {
        return 'The model did not answer at '.$url.': HTTP '.$status.' '.$body;
    }

    echo 'The model answered at '.$url.".\n";

    return null;
}

/**
 * Every scenario with the seconds it took, in the order PHPUnit ran them: a live model is the slow part, and
 * this says where the time of a run goes.
 */
function acp_live_scenario_durations(): string
{
    $path = report_path('phpunit-acp-live.junit.xml');
    $xml = is_file($path) ? @simplexml_load_file($path) : false;
    if (false === $xml) {
        return "Scenario durations unavailable.\n";
    }

    $lines = ["\nScenario durations:"];
    $total = 0.0;
    foreach ($xml->xpath('//testcase') ?: [] as $case) {
        $seconds = (float) ($case['time'] ?? 0);
        $total += $seconds;
        $lines[] = sprintf('  %6.1fs  %s', $seconds, (string) $case['name']);
    }
    $lines[] = sprintf('  %6.1fs  total', $total);

    return implode("\n", $lines)."\n";
}
