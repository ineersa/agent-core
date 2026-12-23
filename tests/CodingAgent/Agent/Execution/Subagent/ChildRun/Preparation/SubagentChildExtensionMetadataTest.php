<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\ChildRun\Preparation;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\HatfieldExt\ObservationalMemory\ObservationalMemoryExtension;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\MapToolArgumentsDescriber;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\Component\Clock\MonotonicClock;

/**
 * Test thesis: child launch persists effective extension allowlist in RunMetadata
 * and never leaks globally enabled optional extensions (OM isolation).
 */
#[Group('db')]
final class SubagentChildExtensionMetadataTest extends IsolatedKernelTestCase
{
    public function testUnavailableExtensionCauseReachesParentToolResult(): void
    {
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        $handler = new class($factory) {
            public function __construct(private SubagentChildLaunchInputFactory $factory)
            {
            }

            public function __invoke(array $arguments): mixed
            {
                return $this->factory->build(
                    identity: new ChildRunIdentityDTO('parent-missing', 'child-missing', 'agent_missing', 'scout', 'task'),
                    definition: new AgentDefinitionDTO(name: 'scout', description: 'd', tools: ['read'], model: 'llama_cpp_test/test', extensions: ['MissingExtension'], inheritProjectContext: false, instructions: 'work'),
                    allowedTools: ['read'], mcp: ['mode' => 'none', 'tools' => []], launch: ['model' => 'llama_cpp_test/test', 'reasoning' => 'medium'],
                );
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'subagent', description: 'launch', parametersJsonSchema: [], handler: $handler, promptLine: 'subagent');
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(), toolbox: new RegistryBackedToolbox(
                $registry,
                new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
                new Factory(new MapToolArgumentsDescriber()),
            ), contextAccessor: new StackToolExecutionContextAccessor(), toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()),
        );
        $result = $executor->execute(ToolCallBuilder::create('missing-extension-call')->withToolName('subagent')->withArguments([])->build());
        $this->assertTrue($result->isError);
        $this->assertStringContainsString('MissingExtension', $result->content[0]['text']);
        $this->assertStringContainsString('extensions.enabled', $result->content[0]['text']);
        $this->assertStringNotContainsString('An error occurred while executing tool', $result->content[0]['text']);
    }

    public function testSubagentMetadataPersistsAlwaysOnOnlyWhenFrontmatterOmitsExtensions(): void
    {
        $factory = self::getContainer()->get(SubagentChildLaunchInputFactory::class);
        \assert($factory instanceof SubagentChildLaunchInputFactory);

        $prepared = $factory->build(
            identity: new ChildRunIdentityDTO(
                parentRunId: 'parent-ext-1',
                childRunId: 'child-ext-1',
                artifactId: 'agent_ext1',
                displayName: 'scout',
                taskSummary: 'task'),
            definition: new AgentDefinitionDTO(
                name: 'scout',
                description: 'd',
                tools: ['read'],
                model: 'llama_cpp_test/test',
                extensions: null,
                inheritProjectContext: false,
                instructions: 'do work'),
            allowedTools: ['read'],
            mcp: ['mode' => 'none', 'tools' => []],
            launch: ['model' => 'llama_cpp_test/test', 'reasoning' => 'medium'],
        );

        $extensions = $prepared->metadata?->extensions;
        $this->assertIsArray($extensions);
        $this->assertSame([SafeGuardExtension::class], $extensions);
        $this->assertNotContains(ObservationalMemoryExtension::class, $extensions);
    }
}
