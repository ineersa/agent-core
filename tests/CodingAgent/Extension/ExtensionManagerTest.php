<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ExtensionsConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\ExtensionManager;
use Ineersa\CodingAgent\Tests\Extension\Support\NoOpExtensionToolHandler;
use Ineersa\CodingAgent\Tests\Support\ExtensionUpdateFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionInterface;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Tui\Render\Renderer;

final class ExtensionManagerTest extends TestCase
{
    private string $extensionsDir;
    private string $autoloadPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extensionsDir = TestDirectoryIsolation::createOsTempDir('hatfield-ext-test');
        mkdir($this->extensionsDir.'/.hatfield/extensions/vendor', 0755, true);
        $this->autoloadPath = $this->extensionsDir.'/.hatfield/extensions/vendor/autoload.php';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TestDirectoryIsolation::removeDirectory($this->extensionsDir);
    }

    // ── Tests: InMemoryExtensionApiBridge ──

    public function testBridgeCollectsRegistrations(): void
    {
        $bridge = new InMemoryExtensionApiBridge();

        $dto1 = new ToolRegistrationDTO(name: 'tool_a', description: 'A', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler());
        $dto2 = new ToolRegistrationDTO(name: 'tool_b', description: 'B', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler());

        $bridge->registerTool($dto1);
        $bridge->registerTool($dto2);

        $this->assertCount(2, $bridge->getRegistrations());
        $this->assertSame('tool_a', $bridge->getRegistrations()[0]->name);
        $this->assertSame('tool_b', $bridge->getRegistrations()[1]->name);
    }

    public function testBridgeDrainClearsRegistrations(): void
    {
        $bridge = new InMemoryExtensionApiBridge();
        $bridge->registerTool(
            new ToolRegistrationDTO(name: 'tool_x', description: 'X', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler())
        );

        $drained = $bridge->drainRegistrations();
        $this->assertCount(1, $drained);
        $this->assertSame('tool_x', $drained[0]->name);
        $this->assertCount(0, $bridge->getRegistrations());
    }

    public function testBridgeEmptyDrainReturnsEmptyArray(): void
    {
        $bridge = new InMemoryExtensionApiBridge();
        $this->assertSame([], $bridge->drainRegistrations());
        $this->assertSame([], $bridge->getRegistrations());
    }

    // ── InMemoryExtensionApiBridge hook methods ──

    public function testBridgeCollectsToolCallHooks(): void
    {
        $bridge = new InMemoryExtensionApiBridge();
        $hookA = $this->dummyToolCallHook('hook_a');
        $hookB = $this->dummyToolCallHook('hook_b');

        $bridge->registerToolCallHook($hookA);
        $bridge->registerToolCallHook($hookB);

        $this->assertCount(2, $bridge->getToolCallHooks());
        $this->assertSame($hookA, $bridge->getToolCallHooks()[0]);
        $this->assertSame($hookB, $bridge->getToolCallHooks()[1]);
    }

    public function testBridgeCollectsToolResultHooks(): void
    {
        $bridge = new InMemoryExtensionApiBridge();
        $hookA = $this->dummyToolResultHook('result_a');
        $hookB = $this->dummyToolResultHook('result_b');

        $bridge->registerToolResultHook($hookA);
        $bridge->registerToolResultHook($hookB);

        $this->assertCount(2, $bridge->getToolResultHooks());
        $this->assertSame($hookA, $bridge->getToolResultHooks()[0]);
        $this->assertSame($hookB, $bridge->getToolResultHooks()[1]);
    }

    public function testBridgeHooksCoexistWithTools(): void
    {
        $bridge = new InMemoryExtensionApiBridge();

        $bridge->registerTool(new ToolRegistrationDTO(name: 'tool_x', description: 'X', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler()));
        $bridge->registerToolCallHook($this->dummyToolCallHook('hook_x'));
        $bridge->registerToolResultHook($this->dummyToolResultHook('result_x'));

        $this->assertCount(1, $bridge->getRegistrations());
        $this->assertCount(1, $bridge->getToolCallHooks());
        $this->assertCount(1, $bridge->getToolResultHooks());
    }

    // ── Tests: ExtensionManager ──

    public function testLoadExtensionsWithEmptyListDoesNothing(): void
    {
        $config = $this->createAppConfig(cwd: $this->extensionsDir, extensions: []);
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new NullLogger();

        $manager = new ExtensionManager($config, $bridge, $logger, new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        $this->assertCount(0, $bridge->getRegistrations());
    }

    public function testLoadExtensionsRequiresAutoloadWhenPresent(): void
    {
        // Create an autoloader that registers a test class
        $autoloadCode = <<<'PHP'
<?php
// Autoloader that maps the test extension namespace
spl_autoload_register(function (string $class): void {
    if ('HatfieldExtTest\\SampleExtension' === $class) {
        require_once __DIR__ . '/SampleExtension.php';
    }
});
PHP;
        file_put_contents($this->autoloadPath, $autoloadCode);

        // Create the sample extension class file next to autoload.php
        $extensionCode = <<<'PHP'
<?php
namespace HatfieldExtTest;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\CodingAgent\Tests\Extension\Support\NoOpExtensionToolHandler;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;

class SampleExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        $api->registerTool(new ToolRegistrationDTO(
            name: 'sample_tool',
            description: 'A sample extension tool',
            parametersJsonSchema: [],
            handler: new NoOpExtensionToolHandler(),
        ));
    }
}
PHP;
        file_put_contents(
            \dirname($this->autoloadPath).'/SampleExtension.php',
            $extensionCode
        );

        $config = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            extensions: new ExtensionsConfig(enabled: ['HatfieldExtTest\\SampleExtension'], autoUpdate: false),
            cwd: $this->extensionsDir,
        );
        $bridge = new InMemoryExtensionApiBridge();
        $factory = new LockFactory(new InMemoryStore());
        $root = \dirname($this->autoloadPath, 2);
        $writer = $factory->createLock('hatfield-extension-update-'.hash('sha256', $root), ttl: null);
        $this->assertTrue($writer->acquire());
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturnCallback((new MockClock())->now(...));
        $clock->expects($this->once())->method('sleep')->willReturnCallback(function () use ($writer, $bridge): void {
            $this->assertCount(0, $bridge->getRegistrations());
            $writer->release();
        });
        $manager = new ExtensionManager($config, $bridge, new NullLogger(), new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks($factory, $clock));
        $manager->loadExtensions();

        $this->assertCount(1, $bridge->getRegistrations());
        $this->assertSame('sample_tool', $bridge->getRegistrations()[0]->name);
    }

    public static function autoloadRedirects(): iterable
    {
        yield 'autoload.php link' => [false];
        yield 'vendor link' => [true];
    }

    #[DataProvider('autoloadRedirects')]
    public function testEscapingAutoloadersAreDiagnosedAndWholeRootAliasesStillLoad(bool $linkVendor): void
    {
        $outside = $this->extensionsDir.'/outside';
        mkdir($outside);
        $outsideAutoload = $outside.'/autoload.php';
        file_put_contents($outsideAutoload, '<?php throw new \\RuntimeException("Escaping autoloader ran");');
        if ($linkVendor) {
            rmdir(\dirname($this->autoloadPath));
            symlink($outside, \dirname($this->autoloadPath));
        } else {
            symlink($outsideAutoload, $this->autoloadPath);
        }
        $userAlias = $this->extensionsDir.'/home/.hatfield/extensions';
        mkdir(\dirname($userAlias), 0755, true);
        $actualUserRoot = $this->extensionsDir.'/shared';
        mkdir($actualUserRoot.'/vendor', 0755, true);
        $userAutoload = $actualUserRoot.'/vendor/autoload.php';
        file_put_contents($userAutoload, '<?php // valid autoloader under a whole-root alias');
        symlink($actualUserRoot, $userAlias);
        $config = $this->createAppConfig($this->extensionsDir, ['Example\\MissingExtension']);
        $manager = new ExtensionManager($config, new InMemoryExtensionApiBridge(), new NullLogger(), new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $diagnostics = $manager->loadExtensions();
        $this->assertStringContainsString('Composer autoload path escapes the extension installation', implode("\n", $diagnostics));
        $this->assertStringContainsString($outsideAutoload, implode("\n", $diagnostics));
        $this->assertContains($userAutoload, get_included_files());
        $this->assertNotContains($outsideAutoload, get_included_files());
        $this->assertSame($diagnostics, $manager->loadExtensions());
    }

    public static function generatedComposerRedirects(): iterable
    {
        yield 'Composer directory' => ['autoload_real.php', true];
        yield 'redirect beside a relocated bootstrap' => ['autoload_static.php', false, true];
        foreach (['autoload_real.php', 'ClassLoader.php', 'platform_check.php', 'autoload_static.php', 'autoload_psr4.php', 'autoload_namespaces.php', 'autoload_classmap.php'] as $file) {
            yield $file => [$file, false];
        }
    }

    #[DataProvider('generatedComposerRedirects')]
    public function testEscapingGeneratedComposerPathsAreRejectedBeforeEntryPointRuns(string $file, bool $linkDirectory, bool $relocateBootstrap = false): void
    {
        $outside = $this->extensionsDir.'/outside';
        mkdir($outside);
        file_put_contents($outside.'/'.$file, '<?php');
        $composer = \dirname($this->autoloadPath).'/composer';
        if ($linkDirectory) {
            symlink($outside, $composer);
            $outsideTarget = $outside;
        } else {
            mkdir($composer);
            $outsideTarget = $outside.'/'.$file;
            if ($relocateBootstrap) {
                $bootstrapDirectory = \dirname($composer).'/relocated';
                mkdir($bootstrapDirectory);
                file_put_contents($bootstrapDirectory.'/autoload_real.php', '<?php');
                symlink($bootstrapDirectory.'/autoload_real.php', $composer.'/autoload_real.php');
                $composer = $bootstrapDirectory;
            }
            symlink($outsideTarget, $composer.'/'.$file);
        }
        file_put_contents($this->autoloadPath, '<?php throw new \\RuntimeException("Composer entry point must not execute");');
        $config = $this->createAppConfig($this->extensionsDir, ['Example\\MissingExtension']);
        $manager = new ExtensionManager($config, new InMemoryExtensionApiBridge(), new NullLogger(), new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $diagnostics = implode("\n", $manager->loadExtensions());
        $this->assertStringContainsString('Composer autoload path escapes the extension installation', $diagnostics);
        $this->assertStringContainsString($outsideTarget, $diagnostics);
        $this->assertNotContains($this->autoloadPath, get_included_files());
    }

    public function testLoadExtensionsSkipsMissingClass(): void
    {
        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['NoSuch\\NonExistentExtension']
        );
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new TestLogger();

        $manager = new ExtensionManager($config, $bridge, $logger, new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        $this->assertCount(0, $bridge->getRegistrations());
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('not found', $logger->records[0]['message']);
    }

    public function testLoadExtensionsSkipsNonHatfieldExtension(): void
    {
        $autoloadCode = <<<'PHP'
<?php
spl_autoload_register(function (string $class): void {
    if ('HatfieldExtTest\\PlainClass' === $class) {
        require_once __DIR__ . '/PlainClass.php';
    }
});
PHP;
        file_put_contents($this->autoloadPath, $autoloadCode);

        file_put_contents(
            \dirname($this->autoloadPath).'/PlainClass.php',
            <<<'PHP'
<?php
namespace HatfieldExtTest;
class PlainClass {}
PHP
        );

        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['HatfieldExtTest\\PlainClass']
        );
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new TestLogger();

        $manager = new ExtensionManager($config, $bridge, $logger, new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        $this->assertCount(0, $bridge->getRegistrations());
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('does not implement HatfieldExtensionInterface', $logger->records[0]['message']);
    }

    public function testLoadExtensionsContinuesAfterSingleFailure(): void
    {
        $autoloadCode = <<<'PHP'
<?php
spl_autoload_register(function (string $class): void {
    $map = [
        'HatfieldExtTest\\GoodExtension',
        'HatfieldExtTest\\FailingExtension',
        'HatfieldExtTest\\AnotherGoodExtension',
    ];
    if (in_array($class, $map, true)) {
        require_once __DIR__ . '/' . substr(strrchr($class, '\\') ?: $class, 1) . '.php';
    }
});
PHP;
        file_put_contents($this->autoloadPath, $autoloadCode);

        // Good extension
        file_put_contents(
            \dirname($this->autoloadPath).'/GoodExtension.php',
            <<<'PHP'
<?php
namespace HatfieldExtTest;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\CodingAgent\Tests\Extension\Support\NoOpExtensionToolHandler;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;

class GoodExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        $api->registerTool(new ToolRegistrationDTO(name: 'good_tool', description: 'Good', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler()));
    }
}
PHP
        );

        // Failing extension (throws on register)
        file_put_contents(
            \dirname($this->autoloadPath).'/FailingExtension.php',
            <<<'PHP'
<?php
namespace HatfieldExtTest;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;

class FailingExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        throw new \RuntimeException('Something went wrong');
    }
}
PHP
        );

        // Another good extension
        file_put_contents(
            \dirname($this->autoloadPath).'/AnotherGoodExtension.php',
            <<<'PHP'
<?php
namespace HatfieldExtTest;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\CodingAgent\Tests\Extension\Support\NoOpExtensionToolHandler;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;

class AnotherGoodExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        $api->registerTool(new ToolRegistrationDTO(name: 'another_tool', description: 'Another', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler()));
    }
}
PHP
        );

        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: [
                'HatfieldExtTest\\GoodExtension',
                'HatfieldExtTest\\FailingExtension',
                'HatfieldExtTest\\AnotherGoodExtension',
            ]
        );
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new TestLogger();

        $manager = new ExtensionManager($config, $bridge, $logger, new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        // Both good extensions should have registered their tools
        // despite the middleware failure
        $names = array_map(static fn (ToolRegistrationDTO $dto): string => $dto->name, $bridge->getRegistrations());
        $this->assertContains('good_tool', $names);
        $this->assertContains('another_tool', $names);
        $this->assertCount(2, $bridge->getRegistrations());
        $errorRecords = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'error' === $record['level'],
        ));
        $this->assertGreaterThanOrEqual(1, \count($errorRecords));
    }

    public function testLoadExtensionsWithoutAutoloadStillLoadsKnownClasses(): void
    {
        // Don't create the autoload file; load a class that PHP already knows
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new NullLogger();

        // HatfieldExtensionInterface does NOT implement HatfieldExtensionInterface,
        // so this will be skipped. We're just verifying no crash when autoload is absent.
        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['Ineersa\\Hatfield\\ExtensionApi\\ExtensionApiInterface']
        );

        $manager = new ExtensionManager($config, $bridge, $logger, new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        $this->assertCount(0, $bridge->getRegistrations());
    }

    public function testLoadExtensionsWithHookRegistration(): void
    {
        $autoloadCode = <<<'PHP'
<?php
spl_autoload_register(function (string $class): void {
    if ('HatfieldExtTest\\HookRegistrationExtension' === $class) {
        require_once __DIR__ . '/HookRegistrationExtension.php';
    }
});
PHP;
        file_put_contents($this->autoloadPath, $autoloadCode);

        file_put_contents(
            \dirname($this->autoloadPath).'/HookRegistrationExtension.php',
            <<<'PHP'
<?php
namespace HatfieldExtTest;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\CodingAgent\Tests\Extension\Support\NoOpExtensionToolHandler;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultContextDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultDecisionDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;

class HookRegistrationExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        $api->registerTool(new ToolRegistrationDTO(name: 'hook_ext_tool', description: 'Tool from hook extension', parametersJsonSchema: [], handler: new NoOpExtensionToolHandler()));
        $api->registerToolCallHook(new class implements ToolCallHookInterface {
            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::allow();
            }
        });
        $api->registerToolResultHook(new class implements ToolResultHookInterface {
            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                return ToolResultDecisionDTO::keep();
            }
        });
    }
}
PHP
        );

        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['HatfieldExtTest\\HookRegistrationExtension']
        );
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new NullLogger();

        $manager = new ExtensionManager($config, $bridge, $logger, new EventDispatcher(), new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        // Verify tool registration
        $this->assertCount(1, $bridge->getRegistrations());
        $this->assertSame('hook_ext_tool', $bridge->getRegistrations()[0]->name);

        // Verify hook registrations
        $this->assertCount(1, $bridge->getToolCallHooks());
        $this->assertCount(1, $bridge->getToolResultHooks());
    }

    public function testLoadExtensionsInjectsLoggerAndRegistersEventSubscribers(): void
    {
        $autoloadCode = <<<'PHP'
<?php
spl_autoload_register(function (string $class): void {
    if ('HatfieldExtTest\\SubscriberAwareExtension' === $class) {
        require_once __DIR__ . '/SubscriberAwareExtension.php';
    }
});
PHP;
        file_put_contents($this->autoloadPath, $autoloadCode);

        file_put_contents(
            \dirname($this->autoloadPath).'/SubscriberAwareExtension.php',
            <<<'PHP'
<?php
namespace HatfieldExtTest;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class SubscriberAwareExtension implements HatfieldExtensionInterface, LoggerAwareInterface, EventSubscriberInterface
{
    public static ?LoggerInterface $injectedLogger = null;
    public static int $subscriberCalls = 0;

    public function setLogger(LoggerInterface $logger): void
    {
        self::$injectedLogger = $logger;
    }

    public function register(ExtensionApiInterface $api): void
    {
    }

    public static function getSubscribedEvents(): array
    {
        return ['om.test.event' => 'onTestEvent'];
    }

    public function onTestEvent(): void
    {
        ++self::$subscriberCalls;
    }
}
PHP
        );

        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['HatfieldExtTest\\SubscriberAwareExtension']
        );
        $bridge = new InMemoryExtensionApiBridge();
        $logger = new NullLogger();
        $dispatcher = new EventDispatcher();

        $manager = new ExtensionManager($config, $bridge, $logger, $dispatcher, new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'), ExtensionUpdateFixture::locks());
        $manager->loadExtensions();

        // Autoload the generated fixture class before asserting on its static state.
        $extensionClass = 'HatfieldExtTest\SubscriberAwareExtension';
        $this->assertTrue(class_exists($extensionClass));
        $extensionReflection = new \ReflectionClass($extensionClass);
        $this->assertSame($logger, $extensionReflection->getStaticPropertyValue('injectedLogger'));
        $dispatcher->dispatch(new \stdClass(), 'om.test.event');
        $this->assertSame(1, $extensionReflection->getStaticPropertyValue('subscriberCalls'));
    }

    public function testLifecycleFailuresDoNotPreventLaterExtensionsOrRepeatLoading(): void
    {
        foreach (['construct', 'logger', 'register', 'subscribe'] as $stage) {
            $class = 'LifecycleFailure'.ucfirst($stage);
            $source = <<<'PHP'
<?php
namespace HatfieldExtTest;
class CLASS_NAME implements \Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface, \Psr\Log\LoggerAwareInterface, \Symfony\Component\EventDispatcher\EventSubscriberInterface, \Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionInterface
{
    public function registerTui(\Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface $context): void {}
    public function __construct() { self::fail('construct'); }
    public function setLogger(\Psr\Log\LoggerInterface $logger): void { self::fail('logger'); }
    public function register(\Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface $api): void { self::fail('register'); }
    public static function getSubscribedEvents(): array { self::fail('subscribe'); return []; }
    private static function fail(string $stage): void
    {
        if ('FAILURE_STAGE' === $stage) { throw new \RuntimeException('lifecycle-'.$stage); }
    }
}
PHP;
            $path = $this->extensionsDir.'/'.$class.'.php';
            file_put_contents($path, str_replace(['CLASS_NAME', 'FAILURE_STAGE'], [$class, $stage], $source));
            require $path;
            $valid = new class implements HatfieldExtensionInterface, TuiExtensionInterface {
                public static int $calls = 0;

                public function registerTui(TuiExtensionContextInterface $context): void
                {
                }

                public function register(ExtensionApiInterface $api): void
                {
                    ++self::$calls;
                }
            };
            $valid::$calls = 0;
            $logger = new TestLogger();
            $manager = new ExtensionManager(
                $this->createAppConfig($this->extensionsDir, ['HatfieldExtTest\\'.$class, $valid::class]),
                new InMemoryExtensionApiBridge(),
                $logger,
                new EventDispatcher(),
                new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'),
                ExtensionUpdateFixture::locks(),
            );
            $diagnostics = $manager->loadExtensions();
            $this->assertCount(1, $diagnostics);
            $this->assertStringContainsString('lifecycle-'.$stage, $diagnostics[0]);
            $outcomes = $manager->getLoadOutcomes();
            $this->assertCount(2, $outcomes);
            $this->assertFalse($outcomes[0]->loaded);
            $this->assertTrue($outcomes[1]->loaded);
            $this->assertSame($diagnostics[0], $outcomes[0]->errorMessage);
            $this->assertCount(1, $manager->getTuiExtensions());
            $this->assertInstanceOf($valid::class, $manager->getTuiExtensions()[0]);
            $this->assertSame('error', $logger->records[0]['level']);
            $this->assertSame($diagnostics, $manager->loadExtensions());
            $this->assertSame($outcomes, $manager->getLoadOutcomes());
            $this->assertSame(1, $valid::$calls);
            $this->assertCount(1, $logger->records);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExtensionAutoloadWithoutPrependKeepsHostSymfonyTuiRenderer(): void
    {
        $hostVendor = \dirname(__DIR__, 3).'/vendor';
        require $hostVendor.'/autoload.php';

        $fakeTuiRoot = $this->extensionsDir.'/.hatfield/extensions/vendor/symfony/tui';
        mkdir($fakeTuiRoot.'/Render', 0755, true);
        file_put_contents($fakeTuiRoot.'/Render/Renderer.php', <<<'PHP'
<?php

namespace Symfony\Component\Tui\Render;

final class Renderer
{
    public function render($root, int $columns, int $rows): array
    {
        return ['shadowed'];
    }
}
PHP);

        $fakeRootExport = var_export($fakeTuiRoot, true);
        file_put_contents($this->autoloadPath, <<<PHP
<?php

\$loader = new Composer\Autoload\ClassLoader();
\$loader->addPsr4('Symfony\\\\Component\\\\Tui\\\\', {$fakeRootExport}.'/');
\$loader->register(false);
PHP);

        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['NoSuch\\NonExistentExtension'],
        );
        $manager = new ExtensionManager(
            $config,
            new InMemoryExtensionApiBridge(),
            new TestLogger(),
            new EventDispatcher(),
            new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'),
            ExtensionUpdateFixture::locks(),
        );
        $manager->loadExtensions();

        $rendererClass = new \ReflectionClass(Renderer::class);
        $this->assertSame($hostVendor.'/symfony/tui/Render/Renderer.php', $rendererClass->getFileName());
        $this->assertTrue(method_exists(Renderer::class, 'renderFrame'));
        $this->assertFalse(method_exists(Renderer::class, 'render'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPrependedExtensionAutoloadCanShadowHostSymfonyTuiRenderer(): void
    {
        $hostVendor = \dirname(__DIR__, 3).'/vendor';
        require $hostVendor.'/autoload.php';

        $fakeTuiRoot = $this->extensionsDir.'/.hatfield/extensions/vendor/symfony/tui';
        mkdir($fakeTuiRoot.'/Render', 0755, true);
        file_put_contents($fakeTuiRoot.'/Render/Renderer.php', <<<'PHP'
<?php

namespace Symfony\Component\Tui\Render;

final class Renderer
{
    public function render($root, int $columns, int $rows): array
    {
        return ['shadowed'];
    }
}
PHP);

        $fakeRootExport = var_export($fakeTuiRoot, true);
        file_put_contents($this->autoloadPath, <<<PHP
<?php

\$loader = new Composer\Autoload\ClassLoader();
\$loader->addPsr4('Symfony\\\\Component\\\\Tui\\\\', {$fakeRootExport}.'/');
\$loader->register(true);
PHP);

        $config = $this->createAppConfig(
            cwd: $this->extensionsDir,
            extensions: ['NoSuch\\NonExistentExtension'],
        );
        $manager = new ExtensionManager(
            $config,
            new InMemoryExtensionApiBridge(),
            new TestLogger(),
            new EventDispatcher(),
            new SettingsPathResolver($this->extensionsDir, $this->extensionsDir.'/home'),
            ExtensionUpdateFixture::locks(),
        );
        $manager->loadExtensions();

        $rendererClass = new \ReflectionClass(Renderer::class);
        $this->assertSame($fakeTuiRoot.'/Render/Renderer.php', $rendererClass->getFileName());
        $this->assertFalse(method_exists(Renderer::class, 'renderFrame'));
        $this->assertTrue(method_exists(Renderer::class, 'render'));
    }

    // ── Helpers ──

    private function dummyToolCallHook(string $label = 'test'): ToolCallHookInterface
    {
        return new class($label) implements ToolCallHookInterface {
            public function __construct(private readonly string $label)
            {
            }

            public function onToolCall(ToolCallContextDTO $context): ToolCallDecisionDTO
            {
                return ToolCallDecisionDTO::allow();
            }

            public function label(): string
            {
                return $this->label;
            }
        };
    }

    private function dummyToolResultHook(string $label = 'test'): ToolResultHookInterface
    {
        return new class($label) implements ToolResultHookInterface {
            public function __construct(private readonly string $label)
            {
            }

            public function onToolResult(ToolResultContextDTO $context): ToolResultDecisionDTO
            {
                return ToolResultDecisionDTO::keep();
            }

            public function label(): string
            {
                return $this->label;
            }
        };
    }

    /**
     * @param list<class-string> $extensions
     */
    private function createAppConfig(
        string $cwd,
        array $extensions = [],
    ): AppConfig {
        $tui = new TuiConfig(theme: 'cyberpunk', themePaths: []);
        $logging = new LoggingConfig(logDir: $cwd.'/var/tmp', level: Level::Info, maxFiles: 7);

        return new AppConfig(
            tui: $tui,
            logging: $logging,
            extensions: new ExtensionsConfig(enabled: $extensions),
            cwd: $cwd,
        );
    }
}
