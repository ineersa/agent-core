<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\Hatfield\ExtensionApi\Agent\AgentCallRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Agent\AgentRunnerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecOptionsDTO;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecResultDTO;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionDeletedHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookInterface;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use Ineersa\Hatfield\ExtensionApi\Scheduler\RecurringJobSourceInterface;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\BackgroundSnapshotDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionContextUsageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionEventReaderInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\RegisteredToolInvokerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;

/**
 * In-memory test-double for ExtensionApiInterface.
 *
 * Collects tool registrations, hooks, and settings in-memory so tests
 * can inspect what an extension registered during the loading phase
 * without depending on the production ToolRegistry/DI wiring.
 *
 * The v2+ methods (exec, registerPromptContributor, registerCommand,
 * registerToolCallRewriteHook) throw LogicException — tests that need
 * these capabilities should use the production ExtensionToolRegistryBridge
 * or a dedicated test stub.
 */
final class InMemoryExtensionApiBridge implements ExtensionApiInterface
{
    /** Receives session()->sendMessage(); unset means no selected session. */
    public ?\Closure $sessionMessageSink = null;

    private string $cwd;

    /**
     * Collected tool registrations, in registration order.
     *
     * @var list<ToolRegistrationDTO>
     */
    private array $registeredTools = [];

    /**
     * Registered tool call hooks, in registration order.
     *
     * @var list<ToolCallHookInterface>
     */
    private array $toolCallHooks = [];

    /**
     * Registered tool result hooks, in registration order.
     *
     * @var list<ToolResultHookInterface>
     */
    private array $toolResultHooks = [];

    /** @var array<string, ExtensionAgentJobHandlerInterface> */
    private array $extensionAgentJobHandlers = [];

    public function __construct(?string $cwd = null)
    {
        $this->cwd = $cwd ?? '';
    }

    public function tools(): RegisteredToolInvokerInterface
    {
        throw new \LogicException('Unused fixture capability.');
    }

    public function notifyOwner(OwnerNotificationDTO $notification): void
    {
        throw new \LogicException('Unused fixture capability.');
    }

    public function registerRecurringJobSource(string $sourceId, RecurringJobSourceInterface $source): void
    {
        throw new \LogicException('Unused fixture capability.');
    }

    public function registerTool(ToolRegistrationDTO $tool): void
    {
        $this->registeredTools[] = $tool;
    }

    /**
     * Return all collected tool registrations and clear the buffer.
     *
     * @return list<ToolRegistrationDTO>
     */
    public function drainRegistrations(): array
    {
        $tools = $this->registeredTools;
        $this->registeredTools = [];

        return $tools;
    }

    /**
     * Peek at collected registrations without draining.
     *
     * @return list<ToolRegistrationDTO>
     */
    public function getRegistrations(): array
    {
        return $this->registeredTools;
    }

    public function registerToolCallHook(ToolCallHookInterface $hook): void
    {
        $this->toolCallHooks[] = $hook;
    }

    /**
     * @return list<ToolCallHookInterface>
     */
    public function getToolCallHooks(): array
    {
        return $this->toolCallHooks;
    }

    public function registerToolResultHook(ToolResultHookInterface $hook): void
    {
        $this->toolResultHooks[] = $hook;
    }

    /**
     * @return list<ToolResultHookInterface>
     */
    public function getToolResultHooks(): array
    {
        return $this->toolResultHooks;
    }

    public function getSettings(string $key): array
    {
        return [];
    }

    public function getCwd(): string
    {
        return $this->cwd;
    }

    public function exec(): ExecInterface
    {
        return new class implements ExecInterface {
            public function exec(string $command, array $args = [], ?ExecOptionsDTO $options = null): ExecResultDTO
            {
                throw new \LogicException('exec is not supported on the InMemoryExtensionApiBridge. Use the production ExtensionToolRegistryBridge.');
            }
        };
    }

    public function registerPromptContributor(PromptContributorInterface $contributor): void
    {
        throw new \LogicException('registerPromptContributor is not supported on the InMemoryExtensionApiBridge. Use the production ExtensionToolRegistryBridge.');
    }

    public function registerSkill(string $skillDirectory): void
    {
        // Test bridge does not inspect skill registrations.
    }

    public function registerCommand(CommandDefinitionDTO $definition, ExtensionCommandHandlerInterface $handler): void
    {
        throw new \LogicException('registerCommand is not supported on the InMemoryExtensionApiBridge. Use the production ExtensionToolRegistryBridge.');
    }

    public function registerToolCallRewriteHook(string $toolName, ToolCallRewriteHookInterface $hook): void
    {
        throw new \LogicException('registerToolCallRewriteHook is not supported on the InMemoryExtensionApiBridge. Use the production ExtensionToolRegistryBridge.');
    }

    public function registerAfterTurnCommitHook(AfterTurnCommitHookInterface $hook): void
    {
        // Registration is accepted for ExtensionApi contract coverage; this
        // in-memory bridge does not expose after-turn hooks for inspection.
    }

    public function registerSessionDeletedHook(AfterSessionDeletedHookInterface $hook): void
    {
    }

    public function registerSessionStartHook(AfterSessionStartHookInterface $hook): void
    {
        // Registration is accepted for ExtensionApi contract coverage; this
        // in-memory bridge does not expose session-start hooks for inspection.
    }

    public function registerBeforeCompactionHook(BeforeCompactionHookInterface $hook): void
    {
        // Test bridge does not inspect compaction hooks yet.
    }

    public function isChildRun(string $runId): bool
    {
        return false;
    }

    public function isTemporarySession(string $runId): bool
    {
        return false;
    }

    public function agent(): AgentRunnerInterface
    {
        return new class implements AgentRunnerInterface {
            public function run(AgentCallRequestDTO $request): void
            {
                throw new \LogicException('agent() is not supported on the InMemoryExtensionApiBridge. Use the production ExtensionToolRegistryBridge.');
            }

            public function contextWindow(string $exactModel): ?int
            {
                throw new \LogicException('agent() is not supported on the InMemoryExtensionApiBridge. Use the production ExtensionToolRegistryBridge.');
            }
        };
    }

    public function sessionEvents(): SessionEventReaderInterface
    {
        return new class implements SessionEventReaderInterface {
            public function readRange(string $runId, int $startSeq, int $endSeq): iterable
            {
                return [];
            }
        };
    }

    public function session(): SessionContextInterface
    {
        // Registration-only processes have no selected session.
        return new class($this->sessionMessageSink) implements SessionContextInterface {
            public function __construct(private readonly ?\Closure $sink)
            {
            }

            public function getSessionId(): string
            {
                return '';
            }

            public function getSessionDisplayTitle(): ?string
            {
                return null;
            }

            public function getSessionEventsPath(): ?string
            {
                return null;
            }

            public function getBackgroundSnapshot(): BackgroundSnapshotDTO
            {
                return new BackgroundSnapshotDTO('', null, null);
            }

            public function getContextUsage(): ?SessionContextUsageDTO
            {
                return null;
            }

            public function sendMessage(SessionMessageDTO $message): void
            {
                if (null === $this->sink) {
                    throw new \LogicException('No session is selected.');
                }
                ($this->sink)($message);
            }
        };
    }

    public function registerExtensionAgentJobHandler(string $handlerId, ExtensionAgentJobHandlerInterface $handler): void
    {
        if (isset($this->extensionAgentJobHandlers[$handlerId])) {
            throw new \InvalidArgumentException(\sprintf('Extension agent job handler "%s" is already registered.', $handlerId));
        }

        $this->extensionAgentJobHandlers[$handlerId] = $handler;
    }

    public function dispatchExtensionAgentJob(ExtensionAgentJobRequestDTO $request): void
    {
        // This registration-only double has no worker or job queue. Tests that
        // exercise dispatch use an explicit expectation on ExtensionApiInterface.
    }
}
