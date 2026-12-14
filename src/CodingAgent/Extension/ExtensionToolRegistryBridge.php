<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Extension\Agent\ExtensionAgentJobDispatcher;
use Ineersa\CodingAgent\Extension\Agent\ExtensionAgentJobRegistry;
use Ineersa\CodingAgent\Extension\Exception\IsolatedSessionNotificationRefusedException;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Skills\SkillDiscovery;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\AgentRunnerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\Command\CommandRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionDeletedHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookInterface;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use Ineersa\Hatfield\ExtensionApi\Scheduler\RecurringJobSourceInterface;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionEventReaderInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\RegisteredToolInvokerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

/**
 * Bridges public ExtensionApiInterface calls to the internal ToolRegistry.
 *
 * Extensions call registerTool(ToolRegistrationDTO) during their
 * HatfieldExtensionInterface::register() lifecycle. This bridge translates
 * each public DTO into a permanent tool registration on the CodingAgent
 * ToolRegistry, so extension-provided tools flow through the same active
 * tool set, provider schema exposure, execution allowlist, and prompt
 * metadata deduplication as built-in tools.
 *
 * This is an app-internal service. The ExtensionApi boundary remains pure:
 * ExtensionApi code (interfaces, DTOs) has no knowledge of ToolRegistry or
 * CodingAgent internals. The bridge sits in the AppExtension layer and is
 * the sole adapter between the two.
 */
final readonly class ExtensionToolRegistryBridge implements ExtensionApiInterface
{
    public function __construct(
        private ToolRegistryInterface $toolRegistry,
        private ExtensionHookRegistry $hookRegistry,
        private AppConfig $appConfig,
        private ExecInterface $execBridge,
        private CommandRegistryInterface $commandRegistry,
        private AgentRunnerInterface $agentRunner,
        private SessionEventReaderInterface $sessionEventReader,
        private ExtensionAgentJobRegistry $extensionAgentJobRegistry,
        private ExtensionAgentJobDispatcher $extensionAgentJobDispatcher,
        private StackToolExecutionContextAccessor $toolContextAccessor,
        private SkillDiscovery $skillDiscovery,
        private ExtensionToolInvoker $toolInvoker,
        private ChildRunExtensionAllowlistReaderInterface $children,
        private ExtensionRecurringJobRegistry $recurringJobs,
        #[Autowire(service: 'agent.command.bus')] private MessageBusInterface $commandBus,
        private RunRelationshipReaderInterface $runRelationships,
        private HatfieldSessionRepository $sessions,
        private SessionContextInterface $sessionContext,
        private HatfieldSessionStore $sessionStore,
        private LoggerInterface $logger,
    ) {
    }

    public function tools(): RegisteredToolInvokerInterface
    {
        return $this->toolInvoker;
    }

    public function notifyOwner(OwnerNotificationDTO $notification): void
    {
        $this->toolInvoker->assertOwner($notification->runId);
        if ($this->sessionStore->isIsolated($notification->runId)) {
            // Intentional refusal: a notification would start a turn nobody prompted, and give the model of an
            // isolated session what its client did not send. Neither the identity nor the text is logged.
            $this->logger->info('extension.owner_notification_refused', [
                'component' => 'extension_api',
                'event_type' => 'owner_notification_refused',
                'run_id' => $notification->runId,
                'session_id' => $notification->runId,
                'reason' => 'isolated_session',
            ]);

            throw new IsolatedSessionNotificationRefusedException(\sprintf('Session "%s" is isolated: its model receives what its client sent alone, so no notification is delivered to it.', $notification->runId));
        }
        $violations = Validation::createValidator()->validate([
            'identity' => $notification->identity, 'text' => $notification->text,
        ], new Assert\Collection([
            'identity' => new Assert\NotBlank(normalizer: 'trim'),
            'text' => new Assert\NotBlank(normalizer: 'trim'),
        ]));
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($notification, $violations);
        }
        $this->commandBus->dispatch(new DeliverBackgroundCompletionDTO(
            $notification->runId, $notification->identity, $notification->text,
            origin: ['interrupted' => $notification->interrupted, 'retire_on_owner_cancel' => true],
        ));
    }

    public function registerRecurringJobSource(string $sourceId, RecurringJobSourceInterface $source): void
    {
        $this->recurringJobs->register($sourceId, $source);
    }

    /**
     * Register a permanent tool from an extension.
     *
     * Maps the public ToolRegistrationDTO fields to ToolRegistryInterface::registerTool()
     * signatures, deriving a default prompt line from name and description
     * when the DTO does not provide a promptSummary.
     *
     * ToolRegistry::registerTool() handles idempotent re-registration,
     * empty-name/description validation, and prompt metadata deduplication.
     *
     * @throws \InvalidArgumentException on empty name or description
     */
    public function registerTool(ToolRegistrationDTO $tool): void
    {
        // Accepts argument-only ExtensionToolHandlerInterface or contextual handlers.
        $adapter = new ExtensionToolHandlerAdapter($tool->handler, $this->toolContextAccessor, $this->children, $tool->mainOnly);

        $this->toolRegistry->registerTool(
            name: $tool->name,
            description: $tool->description,
            parametersJsonSchema: $tool->parametersJsonSchema,
            handler: $adapter,
            promptLine: $tool->promptSummary ?? \sprintf('%s: %s', $tool->name, $tool->description),
            promptGuidelines: $tool->promptGuidelines,
            timeoutSeconds: $tool->timeoutSeconds,
            extensionOwnerClass: ExtensionRegistrationContext::currentOwnerClass(),
            mainOnly: $tool->mainOnly,
            outputJsonSchema: $tool->outputSchema,
        );
    }

    /**
     * Register a tool call hook.
     *
     * Hooks are stored in registration order on the shared ExtensionHookRegistry
     * so they can be iterated and dispatched during tool execution.
     */
    public function registerToolCallHook(ToolCallHookInterface $hook): void
    {
        $this->hookRegistry->addToolCallHook($hook);
    }

    /**
     * Register a tool result hook.
     *
     * Hooks are stored in registration order on the shared ExtensionHookRegistry
     * so they can be iterated and dispatched after tool execution.
     */
    public function registerToolResultHook(ToolResultHookInterface $hook): void
    {
        $this->hookRegistry->addToolResultHook($hook);
    }

    public function getSettings(string $key): array
    {
        $settings = $this->appConfig->extensions->settings[$key] ?? [];

        return \is_array($settings) ? $settings : [];
    }

    public function getCwd(): string
    {
        return $this->appConfig->cwd;
    }

    public function exec(): ExecInterface
    {
        return $this->execBridge;
    }

    public function registerPromptContributor(PromptContributorInterface $contributor): void
    {
        $this->hookRegistry->addPromptContributor($contributor);
    }

    public function registerSkill(string $skillDirectory): void
    {
        $this->skillDiscovery->registerSkill($skillDirectory);
    }

    public function registerCommand(CommandDefinitionDTO $definition, ExtensionCommandHandlerInterface $handler): void
    {
        $this->commandRegistry->register($definition, $handler);
    }

    public function registerToolCallRewriteHook(string $toolName, ToolCallRewriteHookInterface $hook): void
    {
        $this->hookRegistry->addToolCallRewriteHook($toolName, $hook);
    }

    public function registerAfterTurnCommitHook(AfterTurnCommitHookInterface $hook): void
    {
        $this->hookRegistry->addAfterTurnCommitHook($hook);
    }

    public function registerSessionDeletedHook(AfterSessionDeletedHookInterface $hook): void
    {
        $this->hookRegistry->addSessionDeletedHook($hook);
    }

    public function registerSessionStartHook(AfterSessionStartHookInterface $hook): void
    {
        $this->hookRegistry->addSessionStartHook($hook);
    }

    public function registerBeforeCompactionHook(BeforeCompactionHookInterface $hook): void
    {
        $this->hookRegistry->addBeforeCompactionHook($hook);
    }

    public function agent(): AgentRunnerInterface
    {
        return $this->agentRunner;
    }

    public function sessionEvents(): SessionEventReaderInterface
    {
        return $this->sessionEventReader;
    }

    public function session(): SessionContextInterface
    {
        return $this->sessionContext;
    }

    public function isChildRun(string $runId): bool
    {
        // Persisted session identity is authoritative even during controller
        // startup, which clears disposable projections before invoking hooks.
        // Native children live outside this registry and use operational identity.
        $session = $this->sessions->findRelationship($runId);
        if (null !== $session) {
            return null !== $session['parent_run_id'];
        }

        return $this->runRelationships->isAgentChild($runId);
    }

    public function isTemporarySession(string $runId): bool
    {
        // A run is kept only if its root session is kept. Native children carry no
        // session row, so both parent links are followed until the root row. A cycle
        // or a top-level run without a row is unknown identity and must not look kept.
        $seen = [];
        while (!isset($seen[$runId])) {
            $seen[$runId] = true;
            $session = $this->sessions->findRelationship($runId);
            if (null !== $session) {
                if (null === $session['parent_run_id']) {
                    return $session['temporary'];
                }
                $runId = $session['parent_run_id'];
                continue;
            }

            $parentRunId = $this->runRelationships->readParentRunId($runId);
            if (null === $parentRunId) {
                break;
            }
            $runId = $parentRunId;
        }

        throw new \RuntimeException(\sprintf('Root session for run "%s" cannot be established.', $runId));
    }

    public function registerExtensionAgentJobHandler(string $handlerId, ExtensionAgentJobHandlerInterface $handler): void
    {
        $this->extensionAgentJobRegistry->register($handlerId, $handler);
    }

    public function dispatchExtensionAgentJob(ExtensionAgentJobRequestDTO $request): void
    {
        $this->extensionAgentJobDispatcher->dispatch($request);
    }
}
