<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\ToolExecutorInterface;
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
}
