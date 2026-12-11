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
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\NestedToolExecutor;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;

/**
 * Extends {@see PerMethodIsolatedKernelTestCase} because it registers an extension
 * tool in the container's registry.
 */
final class ProviderToolSurfaceSubscriberTest extends PerMethodIsolatedKernelTestCase
{
    public function testAModelCallToAToolTheCliSurfaceDoesNotOfferIsRefusedAndANestedCallRuns(): void
    {
        $container = self::getContainer();
        $this->assertSame(ToolSurfaceModeEnum::Cli, $container->get(ToolFilterRuntimeConfig::class)->surface);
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
        $this->assertSame('Tool "write" is not among the tools offered to this run. Offered tools: agent_cancel, agent_resume, agent_retrieve, agent_steer, subagent, ask_human, bash, view_image', $direct->content[0]['text']);
        $this->assertFileDoesNotExist($path);

        // A nested call of that step, as a hatfield CLI call from its bash call runs one, keeps the allowlist.
        $token = $this->createStub(CancellationTokenInterface::class);
        $owner = new ToolContext($run, 1, 'bash-call', 'bash', $token, null, stepId: 'step-1');
        $nested = $container->get(NestedToolExecutor::class);
        $result = $container->get(StackToolExecutionContextAccessor::class)->with($owner,
            static fn () => $nested->execute('nested-write', 'write', ['path' => $path, 'content' => 'x'], $owner, $token, programmatic: false));

        $this->assertStringStartsWith('Successfully wrote', (string) $result);
        $this->assertSame("x\n", file_get_contents($path));
    }

    public function testAModelCallToAnExtensionToolIsRefusedOnTheCliSurface(): void
    {
        $container = self::getContainer();
        $container->get(ExtensionApiInterface::class)->registerTool(new ToolRegistrationDTO('surface_probe', 'Probe', ['type' => 'object'], new class implements ExtensionToolHandlerInterface {
            public function __invoke(array $arguments): mixed
            {
                throw new \LogicException('A refused call must not run.');
            }
        }));
        $run = $container->get(HatfieldSessionStore::class)->createSession('surface');
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running));

        $active = $container->get(ToolSetResolverInterface::class)->resolve('registered', 1, $run);
        $this->assertContains('bash', $active->toolNames);
        $this->assertNotContains('surface_probe', $active->toolNames);
        $this->assertContains('surface_probe', $active->allowListNames);

        $direct = $container->get(ToolExecutorInterface::class)->execute(new ToolCall(
            'model-probe', 'surface_probe', [], 0, $run,
            context: ['turn_no' => 1, 'tools_ref' => 'registered', 'step_id' => 'step-1'],
        ));
        $this->assertTrue($direct->details['refused'] ?? false);
        $this->assertStringStartsWith('Tool "surface_probe" is not among the tools offered to this run.', $direct->content[0]['text']);

        $bash = $container->get(ToolExecutorInterface::class)->execute(new ToolCall(
            'model-bash', 'bash', ['command' => 'echo direct'], 0, $run,
            context: ['turn_no' => 1, 'tools_ref' => 'registered', 'step_id' => 'step-1'],
        ));
        $this->assertFalse($bash->details['refused'] ?? false);
        $this->assertStringContainsString('direct', $bash->content[0]['text']);
    }
}
