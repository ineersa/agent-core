<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\DynamicToolDescriptionProcessor;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class DynamicToolDescriptionProcessorTest extends TestCase
{
    private ToolboxInterface $toolbox;

    protected function setUp(): void
    {
        $this->toolbox = $this->createToolbox([
            new Tool(new ExecutionReference('read_handler'), 'read', 'Read file contents', ['type' => 'object']),
            new Tool(new ExecutionReference('write_handler'), 'write', 'Write file contents', ['type' => 'object']),
            new Tool(new ExecutionReference('bash_handler'), 'bash', 'Execute bash command', ['type' => 'object']),
        ]);
    }

    /* ───────── Resolver with tools_ref ───────── */

    public function testResolverPathFiltersToolsByActiveSet(): void
    {
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->with('toolset:run:abc:turn:1')
            ->willReturn(new ActiveToolSet(
                toolNames: ['read'],
                allowListNames: ['read', 'bash'],
                modelContext: 'Scoped discovery context',
            ));

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);
        $input = new Input('test-model', new MessageBag());

        $processor->processInput($input, new ModelInvocationInput(
            runId: 'abc',
            turnNo: 1,
            toolsRef: 'toolset:run:abc:turn:1',
        ));

        $options = $input->getOptions();
        $this->assertArrayHasKey('tools', $options);
        $tools = $options['tools'];
        $this->assertCount(1, $tools);
        $this->assertSame('read', $tools[0]->getName());
        $this->assertSame('Scoped discovery context', $input->getMessageBag()->getSystemMessage()?->getContent());
        $this->assertArrayNotHasKey('tools_ref', $options);
        $this->assertArrayNotHasKey('turn_no', $options);
        $this->assertArrayNotHasKey('run_id', $options);
    }

    public function testResolverPathWithEmptyActiveSetResultsInNoTools(): void
    {
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->willReturn(new ActiveToolSet(toolNames: [], allowListNames: []));

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);
        $input = new Input('test-model', new MessageBag());

        $processor->processInput($input, new ModelInvocationInput(
            runId: 'session-stable-uuid',
            toolsRef: 'toolset:run:abc:turn:1',
        ));

        $options = $input->getOptions();
        // Empty active set removes tools option, falling through to no-tools path
        $this->assertArrayNotHasKey('tools', $options);
        $this->assertArrayNotHasKey('tools_ref', $options);
        $this->assertArrayNotHasKey('turn_no', $options);
        $this->assertArrayNotHasKey('run_id', $options);
    }

    public function testResolverPathPassesTurnNoAndRunIdToResolver(): void
    {
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->with('toolset:run:x:turn:5', 5, 'x')
            ->willReturn(new ActiveToolSet(toolNames: ['bash'], allowListNames: ['bash']));

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);
        $input = new Input('test-model', new MessageBag());

        $processor->processInput($input, new ModelInvocationInput(
            runId: 'x',
            turnNo: 5,
            toolsRef: 'toolset:run:x:turn:5',
        ));

        $options = $input->getOptions();
        $this->assertCount(1, $options['tools']);
        $this->assertSame('bash', $options['tools'][0]->getName());
        $this->assertArrayNotHasKey('run_id', $options);
        $this->assertArrayNotHasKey('tools_ref', $options);
        $this->assertArrayNotHasKey('turn_no', $options);
    }

    /* ───────── Fallback behavior unchanged ───────── */

    public function testWithoutToolsRefUsesAllToolboxTools(): void
    {
        $processor = new DynamicToolDescriptionProcessor($this->toolbox, toolSetResolver: PlatformCollaborators::toolSetResolver());
        $input = new Input('test-model', new MessageBag(), []);

        $processor->processInput($input);

        $options = $input->getOptions();
        $this->assertArrayHasKey('tools', $options);
        $this->assertCount(3, $options['tools']);
        $this->assertSame('read', $options['tools'][0]->getName());
        $this->assertSame('write', $options['tools'][1]->getName());
        $this->assertSame('bash', $options['tools'][2]->getName());
    }

    public function testWithoutToolsRefResolverIsNotCalled(): void
    {
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->never())->method('resolve');

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);
        $input = new Input('test-model', new MessageBag(), []);

        $processor->processInput($input);

        $options = $input->getOptions();
        $this->assertCount(3, $options['tools']);
    }

    public function testFlatStringArrayFilteringStillWorksWithResolverButNoRef(): void
    {
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->never())->method('resolve');

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);

        // Passing tools as flat string array without tools_ref — should fall
        // through to existing filtering logic and not invoke resolver.
        $input = new Input('test-model', new MessageBag(), [
            'tools' => ['bash'],
        ]);

        $processor->processInput($input);

        $options = $input->getOptions();
        $this->assertCount(1, $options['tools']);
        $this->assertSame('bash', $options['tools'][0]->getName());
    }

    public function testResolverWithToolsRefAndDescriptionOverrides(): void
    {
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->willReturn(new ActiveToolSet(toolNames: ['read', 'bash'], allowListNames: ['read', 'bash']));

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);
        $input = new Input('test-model', new MessageBag(), [
            'tools' => ['all_tools_from_toolbox'], // overridden by resolver
            'tool_descriptions' => ['read' => 'Custom read description'],
        ]);

        $processor->processInput($input, new ModelInvocationInput(toolsRef: 'ref'));

        $options = $input->getOptions();
        $this->assertCount(2, $options['tools']);
        $names = array_map(static fn (Tool $t): string => $t->getName(), $options['tools']);
        $this->assertContains('read', $names);
        $this->assertContains('bash', $names);

        // Description override should still apply
        foreach ($options['tools'] as $tool) {
            if ('read' === $tool->getName()) {
                $this->assertSame('Custom read description', $tool->getDescription());
            }
        }
    }

    public function testResolverWithEmptyToolboxPreservesFlatStringNames(): void
    {
        // When the toolbox returns no tools, preserve resolver-provided names
        // rather than discarding them because no Tool objects can be resolved.
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->willReturn(new ActiveToolSet(toolNames: ['read'], allowListNames: ['read']));

        $processor = new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: $resolver);
        $input = new Input('test-model', new MessageBag());

        $processor->processInput($input, new ModelInvocationInput(toolsRef: 'ref'));

        $options = $input->getOptions();
        // An empty toolbox does not discard the resolver's flat names.
        $this->assertArrayHasKey('tools', $options);
        $this->assertSame(['read'], $options['tools']);
    }

    public function testResolverPathUpdatesToolsOptionPreservingExistingFiltering(): void
    {
        // When resolver sets tool names and toolbox has matching tools,
        // the existing filtering path still runs and produces Tool[] results.
        $resolver = $this->createMock(ToolSetResolverInterface::class);
        $resolver->expects($this->once())
            ->method('resolve')
            ->willReturn(new ActiveToolSet(toolNames: ['write', 'bash'], allowListNames: ['write', 'bash']));

        $processor = new DynamicToolDescriptionProcessor($this->toolbox, $resolver);
        $input = new Input('test-model', new MessageBag());

        $processor->processInput($input, new ModelInvocationInput(toolsRef: 'ref'));

        $options = $input->getOptions();
        $this->assertCount(2, $options['tools']);
        $this->assertSame('write', $options['tools'][0]->getName());
        $this->assertSame('bash', $options['tools'][1]->getName());
    }

    /* ───────── Empty-tools / no-tools path ───────── */

    /**
     * When callers pass tools:[] for invocations that must not use tools
     * (e.g. summarization/compaction), the processor must remove BOTH
     * 'tools' and 'tool_descriptions' from options. Strict OpenAI-compatible
     * providers (e.g. vLLM, Runpod proxy) reject requests with an empty
     * tools array.
     */
    public function testEmptyToolsArrayRemovesBothToolsAndToolDescriptions(): void
    {
        $processor = new DynamicToolDescriptionProcessor($this->toolbox, toolSetResolver: PlatformCollaborators::toolSetResolver());
        $input = new Input('test-model', new MessageBag(), [
            'tools' => [],
            'tool_descriptions' => ['read' => 'should be removed'],
        ]);

        $processor->processInput($input);

        $options = $input->getOptions();
        $this->assertArrayNotHasKey('tools', $options, 'Empty tools array MUST be removed so strict providers do not reject the request');
        $this->assertArrayNotHasKey('tool_descriptions', $options, 'Tool descriptions MUST be removed when tools are empty');
    }

    /**
     * Explicit tools:[] is removed even when the toolbox is empty and
     * no toolsRef is supplied to invoke the resolver.
     */
    public function testExplicitEmptyToolsWithEmptyToolboxAndNoToolsRefRemovesToolsOption(): void
    {
        $processor = new DynamicToolDescriptionProcessor(toolbox: $this->createStub(ToolboxInterface::class), toolSetResolver: PlatformCollaborators::toolSetResolver());
        $input = new Input('test-model', new MessageBag(), [
            'tools' => [],
        ]);

        $processor->processInput($input);

        $options = $input->getOptions();
        $this->assertArrayNotHasKey('tools', $options);
    }

    /* ───────── Helpers ───────── */

    /**
     * @param list<Tool> $tools
     */
    private function createToolbox(array $tools): ToolboxInterface
    {
        return new class($tools) implements ToolboxInterface {
            /** @param list<Tool> $tools */
            public function __construct(
                private readonly array $tools,
            ) {
            }

            public function getTools(): array
            {
                return $this->tools;
            }

            public function execute(ToolCall $toolCall): ToolResult
            {
                throw new \RuntimeException('Not implemented in tests');
            }
        };
    }
}
