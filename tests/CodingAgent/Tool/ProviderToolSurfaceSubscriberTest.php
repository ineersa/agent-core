<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\ToolCall;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeNestedToolExecutor;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;

/**
 * Extends {@see PerMethodIsolatedKernelTestCase} because it turns code mode on
 * in the container's registry.
 */
final class ProviderToolSurfaceSubscriberTest extends PerMethodIsolatedKernelTestCase
{
    public function testModelCallToAToolOnlyScriptsReachIsRefusedAndTheScriptCallRuns(): void
    {
        $container = self::getContainer();
        (new ToolFilterRuntimeConfig(new CodeModeConfig(true)))->applyToRegistry($container->get(ToolRegistryInterface::class));
        $run = $container->get(HatfieldSessionStore::class)->createSession('surface');
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running));
        $path = $this->isolatedCwd().'/direct.txt';

        // A model call: the outermost tool context of a model step.
        $direct = $container->get(ToolExecutorInterface::class)->execute(new ToolCall(
            'model-write', 'write', ['path' => $path, 'content' => 'x'], 0, $run,
            context: ['turn_no' => 1, 'tools_ref' => 'registered', 'step_id' => 'step-1'],
        ));

        $this->assertTrue($direct->isError);
        $this->assertTrue($direct->details['refused'] ?? false);
        $this->assertSame('Tool "write" is not a direct tool here: it is the function write() inside code_mode scripts.', $direct->content[0]['text']);
        $this->assertFileDoesNotExist($path);

        // The same tool called from a script of that step.
        $token = $this->createStub(CancellationTokenInterface::class);
        $owner = new ToolContext($run, 1, 'script', 'code_mode', $token, null, stepId: 'step-1');
        $nested = $container->get(CodeModeNestedToolExecutor::class);
        $result = $container->get(StackToolExecutionContextAccessor::class)->with($owner,
            static fn () => $nested->execute('nested-write', 'write', ['path' => $path, 'content' => 'x'], $owner, $token));

        $this->assertStringStartsWith('Successfully wrote', (string) $result);
        $this->assertSame("x\n", file_get_contents($path));
    }

    /** A tool that is neither offered, a function nor MCP gets no mcp_tool() advice: mcp_tool() would refuse it. */
    /** An extension tool without a script function stays executable for its extension, but mcp_tool() refuses it too. */
    public function testAModelCallToAnExtensionToolWithoutAFunctionIsRefusedAsUnavailableWhileCodeModeIsOn(): void
    {
        $container = self::getContainer();
        (new ToolFilterRuntimeConfig(new CodeModeConfig(true)))->applyToRegistry($container->get(ToolRegistryInterface::class));
        $container->get(ExtensionApiInterface::class)->registerTool(new ToolRegistrationDTO('surface_probe', 'Probe', ['type' => 'object'], new class implements ExtensionToolHandlerInterface {
            public function __invoke(array $arguments): mixed
            {
                throw new \LogicException('A refused call must not run.');
            }
        }));
        $run = $container->get(HatfieldSessionStore::class)->createSession('surface');
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running));

        $direct = $container->get(ToolExecutorInterface::class)->execute(new ToolCall(
            'model-probe', 'surface_probe', [], 0, $run,
            context: ['turn_no' => 1, 'tools_ref' => 'registered', 'step_id' => 'step-1'],
        ));

        $this->assertTrue($direct->details['refused'] ?? false);
        $this->assertSame('Tool "surface_probe" is not available while code mode is on.', $direct->content[0]['text']);
    }

    public function testBashIsOfferedDirectlyAndStaysAScriptFunction(): void
    {
        $container = self::getContainer();
        (new ToolFilterRuntimeConfig(new CodeModeConfig(true)))->applyToRegistry($container->get(ToolRegistryInterface::class));
        $run = $container->get(HatfieldSessionStore::class)->createSession('surface');
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running));

        $active = $container->get(ToolSetResolverInterface::class)->resolve('registered', 1, $run);
        $this->assertContains('bash', $active->toolNames);
        $this->assertNotContains('write', $active->toolNames);
        $this->assertArrayHasKey('bash', $container->get(ToolRegistryInterface::class)->runtimeDefinitions($active->allowListNames));

        $direct = $container->get(ToolExecutorInterface::class)->execute(new ToolCall(
            'model-bash', 'bash', ['command' => 'echo direct'], 0, $run,
            context: ['turn_no' => 1, 'tools_ref' => 'registered', 'step_id' => 'step-1'],
        ));
        $this->assertFalse($direct->details['refused'] ?? false);
        $this->assertStringContainsString('direct', $direct->content[0]['text']);

        $token = $this->createStub(CancellationTokenInterface::class);
        $owner = new ToolContext($run, 1, 'script', 'code_mode', $token, null, stepId: 'step-1');
        $nested = $container->get(CodeModeNestedToolExecutor::class);
        $result = $container->get(StackToolExecutionContextAccessor::class)->with($owner,
            static fn () => $nested->execute('nested-bash', 'bash', ['command' => 'echo nested'], $owner, $token));
        $this->assertStringContainsString('nested', json_encode($result, \JSON_THROW_ON_ERROR));
    }
}
