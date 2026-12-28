<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Process;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Controller\ConsumerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueEnv;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Thesis: every variable a session adds for its own controller, broker and
 * workers is either removed from user-facing launches or deliberately kept.
 */
#[CoversClass(RuntimeProcessConfig::class)]
final class RuntimeProcessConfigTest extends IsolatedKernelTestCase
{
    /**
     * HATFIELD_SESSION_ID is the only session variable launched commands keep:
     * it tags their processes as the session's for cleanup and the "never
     * signal session-tagged processes" rule, and nested Hatfield commands read it.
     */
    private const array KEPT = ['HATFIELD_SESSION_ID'];

    private const string SCOPE_INI_DIR = '/tmp/hatfield-scoped-ini';

    private string $tmpDir;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('runtime-env');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            false === $value ? putenv($name) : putenv($name.'='.$value);
        }
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testUserProcessEnvironmentDropsOnlyTheListedVariables(): void
    {
        $this->setEnv([
            ...array_fill_keys(RuntimeProcessConfig::SESSION_INTERNAL_ENV, 'leaked'),
            'HATFIELD_SESSION_ID' => 'session-7',
            'HATFIELD_BINARY_PATH' => '/user/hatfield',
        ]);

        $env = RuntimeProcessConfig::userProcessEnvironment();

        $this->assertSame([], array_intersect(RuntimeProcessConfig::SESSION_INTERNAL_ENV, array_keys($env)));
        $this->assertSame('session-7', $env['HATFIELD_SESSION_ID'] ?? null);
        $this->assertSame('/user/hatfield', $env['HATFIELD_BINARY_PATH'] ?? null);
        $this->assertSame(getenv('PATH'), $env['PATH'] ?? null);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function scopedPhpScanCases(): iterable
    {
        $marker = self::SCOPE_INI_DIR;

        yield 'marker without scan path removes marker and keeps scan unset' => [null, null];
        yield 'marker alone restores explicitly empty scan path' => [$marker, ''];
        yield 'colon plus marker restores unset scan path' => [':'.$marker, null];
        yield 'custom scan path plus marker restores custom verbatim' => ['/user/ini:/second:'.$marker, '/user/ini:/second'];
        yield 'non-matching final component leaves scan path unchanged' => ['/user/ini:'.$marker.':other', '/user/ini:'.$marker.':other'];
    }

    #[DataProvider('scopedPhpScanCases')]
    public function testUserProcessEnvironmentRestoresPhpScanConfiguration(?string $scan, ?string $expected): void
    {
        $this->setEnv([
            'H360_PHP_SCOPE_INI_DIR' => self::SCOPE_INI_DIR,
            'PHP_INI_SCAN_DIR' => $scan ?? false,
        ]);

        $env = RuntimeProcessConfig::userProcessEnvironment();

        $this->assertArrayNotHasKey('H360_PHP_SCOPE_INI_DIR', $env);
        if (null === $expected) {
            $this->assertArrayNotHasKey('PHP_INI_SCAN_DIR', $env);
        } else {
            $this->assertArrayHasKey('PHP_INI_SCAN_DIR', $env);
            $this->assertSame($expected, $env['PHP_INI_SCAN_DIR']);
        }
    }

    public function testUserProcessEnvironmentKeepsPhpScanWithoutScopeMarker(): void
    {
        $this->setEnv([
            'H360_PHP_SCOPE_INI_DIR' => false,
            'PHP_INI_SCAN_DIR' => self::SCOPE_INI_DIR.':/user/ini',
        ]);

        $env = RuntimeProcessConfig::userProcessEnvironment();

        $this->assertArrayNotHasKey('H360_PHP_SCOPE_INI_DIR', $env);
        $this->assertSame(self::SCOPE_INI_DIR.':/user/ini', $env['PHP_INI_SCAN_DIR'] ?? null);
    }

    public function testUserProcessEnvironmentRemovesEmptyScopeMarkerWithoutChangingScan(): void
    {
        $this->setEnv([
            'H360_PHP_SCOPE_INI_DIR' => '',
            'PHP_INI_SCAN_DIR' => '/user/ini:',
        ]);

        $env = RuntimeProcessConfig::userProcessEnvironment();

        $this->assertArrayNotHasKey('H360_PHP_SCOPE_INI_DIR', $env);
        $this->assertSame('/user/ini:', $env['PHP_INI_SCAN_DIR'] ?? null);
    }

    public function testEverySessionAddedVariableIsRemovedOrKept(): void
    {
        $this->assertSame([], array_intersect(self::KEPT, RuntimeProcessConfig::SESSION_INTERNAL_ENV));
        $added = [...$this->addedByKernelBoot(), ...$this->addedByConsoleApplication()];
        // Give every inherited Hatfield and Symfony variable a value no source
        // sets, so whatever the spawned fixtures receive from a source shows up
        // as an addition without relying on the list under test. The QA run
        // tag stays so the run's leak check still owns the fixtures.
        $sentinels = [];
        foreach (getenv() as $name => $value) {
            if (1 === preg_match('/^(HATFIELD_|APP_)/', $name) && !str_starts_with($name, 'HATFIELD_QA_')) {
                $sentinels[$name] = 'drift-sentinel';
            }
        }
        $this->setEnv($sentinels);

        $added = [
            ...$added,
            ...$this->addedByClient(),
            ...$this->addedByConsumerSupervisor(),
            ...array_keys(SessionSqliteQueueEnv::processEnv(new SessionSqliteQueuePaths('session-drift', $this->tmpDir.'/q.sqlite', '/tmp/hq-drift/q.sock'))),
            ...array_keys((new ToolFilterRuntimeConfig())->processEnv()),
        ];

        $unaccounted = array_values(array_diff(array_unique($added), RuntimeProcessConfig::SESSION_INTERNAL_ENV, self::KEPT));
        sort($unaccounted);
        $this->assertSame([], $unaccounted, 'Add each new session variable to RuntimeProcessConfig::SESSION_INTERNAL_ENV, or keep it here with a reason.');
        $this->assertContains('HATFIELD_SESSION_ID', $added);
    }

    /** @return list<string> */
    private function addedByKernelBoot(): array
    {
        // Boot from another directory so a variable derived from the working
        // directory changes value even when the class kernel already set it.
        $cwd = getcwd();
        $this->assertIsString($cwd);
        chdir($this->tmpDir);
        $this->setEnv(['HATFIELD_CWD' => getenv('HATFIELD_CWD')]);
        // Kernel::boot() also writes $_ENV, which container env lookups prefer.
        $globals = [$_ENV['HATFIELD_CWD'] ?? null, $_SERVER['HATFIELD_CWD'] ?? null];
        $before = getenv();
        $kernel = new Kernel('test', false);
        try {
            $kernel->boot();

            return self::added($before, getenv());
        } finally {
            $kernel->shutdown();
            chdir($cwd);
            [$env, $server] = $globals;
            if (null === $env) {
                unset($_ENV['HATFIELD_CWD']);
            } else {
                $_ENV['HATFIELD_CWD'] = $env;
            }
            if (null === $server) {
                unset($_SERVER['HATFIELD_CWD']);
            } else {
                $_SERVER['HATFIELD_CWD'] = $server;
            }
        }
    }

    /**
     * Every Hatfield process runs a Symfony Console Application. Run one in a
     * child with only PATH and report what its command sees beyond that.
     *
     * @return list<string>
     */
    private function addedByConsoleApplication(): array
    {
        $script = $this->tmpDir.'/console.php';
        file_put_contents($script, <<<'PHP'
<?php
require $argv[1];
$app = new Symfony\Component\Console\Application();
$app->setAutoExit(false);
$app->register('dump')->setCode(static function () use ($argv): int {
    file_put_contents($argv[2], json_encode(getenv()));

    return 0;
});
exit($app->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'dump']), new Symfony\Component\Console\Output\NullOutput()));
PHP);
        $dump = $this->tmpDir.'/console.json';
        $base = ['PATH' => (string) getenv('PATH')];
        $process = proc_open([\PHP_BINARY, $script, \dirname(__DIR__, 4).'/vendor/autoload.php', $dump], [], $pipes, $this->tmpDir, $base);
        $this->assertIsResource($process);
        $this->assertSame(0, proc_close($process));

        return self::added($base, self::readDump($dump));
    }

    /** @return list<string> */
    private function addedByClient(): array
    {
        $dump = $this->tmpDir.'/client.json';
        $script = $this->tmpDir.'/controller.php';
        file_put_contents($script, <<<'PHP'
<?php
file_put_contents(substr($argv[1], strlen('--env-dump=')), json_encode(getenv()));
fwrite(STDOUT, json_encode(['type' => 'runtime.ready', 'runId' => '', 'seq' => 0, 'payload' => ['version' => '1.0']])."\n");
fflush(STDOUT);
$command = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
fwrite(STDOUT, json_encode(['type' => 'run.started', 'runId' => $command['runId'], 'seq' => 1, 'payload' => ['status' => 'running']])."\n");
PHP);
        $client = new JsonlProcessAgentSessionClient(
            backgroundProcesses: self::getContainer()->get(BackgroundProcessManager::class),
            runtimeConfig: new RuntimeProcessConfig(self::locator([\PHP_BINARY, $script, '--env-dump='.$dump], $script), $this->tmpDir),
            promptTemplatesConfig: new PromptTemplatesRuntimeConfig(),
            toolFilterConfig: new ToolFilterRuntimeConfig(),
            logger: new TestLogger(),
            sessionStore: self::getContainer()->get(HatfieldSessionStore::class),
            childBackground: self::getContainer()->get(ChildInvocationBackgroundService::class),
            backgroundWork: self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            extensionEvents: self::getContainer()->get(ExtensionSessionEventPublisher::class),
        );
        $before = getenv();
        try {
            // start() returns after runtime.ready, which the fixture sends after its dump.
            $client->start(new StartRunRequest(prompt: 'hello', runId: 'session-drift'));
        } finally {
            $client->shutdown();
        }

        return self::added($before, self::readDump($dump));
    }

    /** @return list<string> */
    private function addedByConsumerSupervisor(): array
    {
        $script = $this->tmpDir.'/consumer.php';
        file_put_contents($script, <<<'PHP'
<?php
$name = $argv[1];
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--transport=')) {
        $name = substr($arg, strlen('--transport='));
    }
}
$name = in_array($name, ['tool', 'llm'], true) ? $name : $argv[2];
file_put_contents(__DIR__.'/consumer-'.$name.'.json', json_encode(getenv()));
PHP);
        $supervisor = new ConsumerSupervisor(new TestLogger(), new RuntimeProcessConfig(self::locator([\PHP_BINARY, $script], $script), $this->tmpDir), new ToolFilterRuntimeConfig());
        $consumers = new \ReflectionProperty($supervisor, 'consumers');
        // The supervisor passes getenv() on, and Symfony Process fills in keys
        // only $_ENV holds (Dotenv, phpunit.xml): neither is a supervisor addition.
        $before = getenv() + $_ENV;
        $added = [];
        try {
            foreach (['tool', 'mcp', 'extension_agent'] as $transport) {
                $supervisor->launch($transport);
                $process = $consumers->getValue($supervisor)[$transport.'#0'] ?? null;
                $this->assertInstanceOf(Process::class, $process);
                // The fixture dumps its environment and exits.
                $process->wait();
                $added = [...$added, ...self::added($before, self::readDump($this->tmpDir.'/consumer-'.$transport.'.json'))];
            }
        } finally {
            $supervisor->shutdownUntil(hrtime(true));
        }

        return $added;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     *
     * @return list<string>
     */
    private static function added(array $before, array $after): array
    {
        return array_keys(array_filter($after, static fn (string $value, string $name): bool => ($before[$name] ?? null) !== $value, \ARRAY_FILTER_USE_BOTH));
    }

    /** @return array<string, string> */
    private static function readDump(string $path): array
    {
        self::assertFileExists($path);

        return json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $command */
    private static function locator(array $command, string $path): AppExecutableLocator
    {
        return new class($command, $path) implements AppExecutableLocator {
            /** @param list<string> $command */
            public function __construct(private readonly array $command, private readonly string $path)
            {
            }

            public function command(): array
            {
                return $this->command;
            }

            public function path(): string
            {
                return $this->path;
            }
        };
    }

    /** @param array<string, string|false> $values */
    private function setEnv(array $values): void
    {
        foreach ($values as $name => $value) {
            if (!\array_key_exists($name, $this->savedEnv)) {
                $this->savedEnv[$name] = getenv($name);
            }
            false === $value ? putenv($name) : putenv($name.'='.$value);
        }
    }
}
