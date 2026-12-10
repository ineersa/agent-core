<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Ineersa\CodingAgent\Mcp\Tool\McpFunctionDeclarationGenerator;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeUnsupportedTools;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Refuses a model's tool call to a tool its requests did not offer.
 *
 * The execution allowlist also holds tools only scripts reach (with code mode
 * on, every tool that is not offered directly; bash is offered directly and is
 * also a script function), so it cannot tell a model call from a nested one.
 * A model call runs in the outermost tool context of a model step; nested code
 * mode calls and standalone invocations run deeper or without a step and keep
 * using the allowlist.
 */
final readonly class ProviderToolSurfaceSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private StackToolExecutionContextAccessor $contextAccessor,
        private ToolSetResolverInterface $toolSets,
        private ToolRegistryInterface $registry,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Before extension tool-call hooks, so a refused call asks for no approval.
        return [ToolCallRequested::class => ['onToolCallRequested', 16]];
    }

    public function onToolCallRequested(ToolCallRequested $event): void
    {
        $context = $this->contextAccessor->current();
        if (null === $context || null === $context->stepId() || 1 !== $this->contextAccessor->depth()) {
            return;
        }

        $name = $event->getToolCall()->getName();
        $active = $this->toolSets->resolve('registered', $context->turnNo(), $context->runId());
        if (\in_array($name, $active->toolNames, true)) {
            return;
        }

        $event->setResult(new ToolResult($event->getToolCall(), new ToolExecutionRefusal($this->message($name, $active->toolNames, $active->allowListNames))));
    }

    /**
     * @param list<string> $offered
     * @param list<string> $executable
     */
    private function message(string $name, array $offered, array $executable): string
    {
        if (\in_array(CodeModeTool::NAME, $offered, true) && \in_array($name, $executable, true) && !CodeModeUnsupportedTools::isDirect($name)) {
            $definition = $this->registry->toolDefinition($name);

            $mcp = $definition?->handler instanceof McpToolHandler;

            return match (true) {
                null !== $definition?->runtimeDefinition => \sprintf('Tool "%s" is not a direct tool here: it is the function %s() inside code_mode scripts.', $name, $mcp ? McpFunctionDeclarationGenerator::functionName($name) : $name),
                // mcp_tool() refuses every other tool, so it is advice for MCP tools only.
                $mcp => \sprintf('Tool "%s" is not a direct tool here: code_mode scripts reach it with mcp_tool(\'%s\', [...]).', $name, $name),
                default => \sprintf('Tool "%s" is not available while code mode is on.', $name),
            };
        }

        return \sprintf('Tool "%s" is not among the tools offered to this run. Offered tools: %s', $name, [] === $offered ? '(none)' : implode(', ', $offered));
    }
}
