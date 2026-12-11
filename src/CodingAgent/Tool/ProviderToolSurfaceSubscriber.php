<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionRefusal;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Refuses a model's tool call to a tool its requests did not offer.
 *
 * The execution allowlist also holds tools only the hatfield CLI reaches (on
 * the `cli` surface, every tool that is not offered directly), so it cannot
 * tell a model call from a nested one. A model call runs in the outermost tool
 * context of a model step; nested CLI calls and standalone invocations run
 * deeper or without a step and keep using the allowlist.
 */
final readonly class ProviderToolSurfaceSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private StackToolExecutionContextAccessor $contextAccessor,
        private ToolSetResolverInterface $toolSets,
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

        $event->setResult(new ToolResult($event->getToolCall(), new ToolExecutionRefusal(\sprintf(
            'Tool "%s" is not among the tools offered to this run. Offered tools: %s',
            $name,
            [] === $active->toolNames ? '(none)' : implode(', ', $active->toolNames),
        ))));
    }
}
