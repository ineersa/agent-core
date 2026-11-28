<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Agent\ChildExtensionSelectionService;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\ChildExtensionsConfigDTO;
use Ineersa\CodingAgent\Config\ExtensionsConfig;
use Ineersa\CodingAgent\Config\ForksConfigDTO;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Extension\ExtensionManager;
use Ineersa\Hatfield\ExtensionApi\Agent\AgentRunnerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Agent\ExtensionAgentJobRequestDTO;
use Ineersa\Hatfield\ExtensionApi\Command\CommandDefinitionDTO;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Compaction\BeforeCompactionHookInterface;
use Ineersa\Hatfield\ExtensionApi\Exec\ExecInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionDeletedHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterTurnCommitHookInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\SessionToolWorkerStartHookInterface;
use Ineersa\Hatfield\ExtensionApi\Prompt\PromptContributorInterface;
use Ineersa\Hatfield\ExtensionApi\Scheduler\RecurringJobSourceInterface;
use Ineersa\Hatfield\ExtensionApi\Session\ExternalAgentMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\OwnerNotificationDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionEventReaderInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\RegisteredToolInvokerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolCallRewriteHookInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolResultHookInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Test thesis: child extension selection unions always_on with optional lists,
 * never leaks global extensions.enabled optionals, and fails closed when a
 * selected class is unavailable or failed to register.
 */
final class ChildExtensionSelectionServiceTest extends TestCase
{
    public function testSubagentUnionOrderDedupAndNoGlobalLeak(): void
    {
        $always = 'Ineersa\\CodingAgent\\Extension\\Builtin\\SafeGuard\\SafeGuardExtension';
        $optional = 'Ineersa\\HatfieldExt\\TaskWorkflow\\TaskWorkflowExtension';
        $globalOnly = 'Ineersa\\HatfieldExt\\ObservationalMemory\\ObservationalMemoryExtension';

        $service = $this->service(
            agentsAlwaysOn: [$always, $optional],
            forksEnabled: [],
            globallyEnabled: [$always, $optional, $globalOnly],
        );

        $definition = $this->definition(extensions: [$optional, $always]);
        $effective = $service->resolveForSubagent($definition);

        $this->assertSame([$always, $optional], $effective);
        $this->assertNotContains($globalOnly, $effective);

        $omitted = $service->resolveForSubagent($this->definition(extensions: null));
        $this->assertSame([$always, $optional], $omitted);
    }

    public function testForkUnionUsesEnabledNotGlobal(): void
    {
        $always = 'Ineersa\\CodingAgent\\Extension\\Builtin\\SafeGuard\\SafeGuardExtension';
        $workflow = 'Ineersa\\HatfieldExt\\TaskWorkflow\\TaskWorkflowExtension';
        $globalOnly = 'Ineersa\\HatfieldExt\\ObservationalMemory\\ObservationalMemoryExtension';

        $service = $this->service(
            agentsAlwaysOn: [$always],
            forksEnabled: [$always, $workflow, $always],
            globallyEnabled: [$always, $workflow, $globalOnly],
        );

        $this->assertSame([$always, $workflow], $service->resolveForFork());
    }

    public function testAssertSelectedAvailableFailsWhenNotGloballyEnabled(): void
    {
        $always = 'Ineersa\\CodingAgent\\Extension\\Builtin\\SafeGuard\\SafeGuardExtension';
        $service = $this->service(
            agentsAlwaysOn: [$always],
            forksEnabled: [],
            globallyEnabled: [],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not enabled in the parent');
        $service->assertSelectedAvailable([$always], 'test');
    }

    public function testAssertSelectedAvailableFailsWhenRegistrationFailed(): void
    {
        $failing = ChildExtensionSelectionFailingExtension::class;
        $service = $this->service(
            agentsAlwaysOn: [$failing],
            forksEnabled: [],
            globallyEnabled: [$failing],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed to register');
        $service->assertSelectedAvailable([$failing], 'test');
    }

    public function testAssertSelectedAvailableSucceedsWhenLoaded(): void
    {
        $ok = ChildExtensionSelectionOkExtension::class;
        $service = $this->service(
            agentsAlwaysOn: [$ok],
            forksEnabled: [],
            globallyEnabled: [$ok],
        );

        $service->assertSelectedAvailable([$ok], 'test');
        $this->addToAssertionCount(1);
    }

    /**
     * @param list<string> $agentsAlwaysOn
     * @param list<string> $forksEnabled
     * @param list<string> $globallyEnabled
     */
    private function service(
        array $agentsAlwaysOn,
        array $forksEnabled,
        array $globallyEnabled,
    ): ChildExtensionSelectionService {
        $appConfig = new AppConfig(
            tui: new TuiConfig(theme: 'default'),
            logging: new LoggingConfig(),
            extensions: new ExtensionsConfig(enabled: $globallyEnabled),
            forks: new ForksConfigDTO(extensions: new ChildExtensionsConfigDTO(enabled: $forksEnabled)),
            agents: new AgentsConfig(
                extensions: new ChildExtensionsConfigDTO(alwaysOn: $agentsAlwaysOn),
            ),
        );

        $manager = new ExtensionManager(
            $appConfig,
            new class implements ExtensionApiInterface {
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
                }

                public function registerToolCallHook(ToolCallHookInterface $hook): void
                {
                }

                public function registerToolResultHook(ToolResultHookInterface $hook): void
                {
                }

                public function getSettings(string $key): array
                {
                    return [];
                }

                public function getCwd(): string
                {
                    return '/tmp';
                }

                public function exec(): ExecInterface
                {
                    throw new \LogicException('unused');
                }

                public function registerPromptContributor(PromptContributorInterface $contributor): void
                {
                }

                public function registerSkill(string $skillDirectory): void
                {
                }

                public function registerCommand(CommandDefinitionDTO $definition, ExtensionCommandHandlerInterface $handler): void
                {
                }

                public function registerToolCallRewriteHook(string $toolName, ToolCallRewriteHookInterface $hook): void
                {
                }

                public function registerAfterTurnCommitHook(AfterTurnCommitHookInterface $hook): void
                {
                }

                public function registerSessionDeletedHook(AfterSessionDeletedHookInterface $hook): void
                {
                }

                public function registerSessionToolWorkerStartHook(SessionToolWorkerStartHookInterface $hook): void
                {
                }

                public function deliverExternalAgentMessage(ExternalAgentMessageDTO $message): void
                {
                }

                public function registerSessionStartHook(AfterSessionStartHookInterface $hook): void
                {
                }

                public function registerBeforeCompactionHook(BeforeCompactionHookInterface $hook): void
                {
                }

                public function isChildRun(string $runId): bool
                {
                    return false;
                }

                public function agent(): AgentRunnerInterface
                {
                    throw new \LogicException('unused');
                }

                public function sessionEvents(): SessionEventReaderInterface
                {
                    throw new \LogicException('unused');
                }

                public function session(): SessionContextInterface
                {
                    throw new \LogicException('unused');
                }

                public function registerExtensionAgentJobHandler(string $handlerId, ExtensionAgentJobHandlerInterface $handler): void
                {
                }

                public function dispatchExtensionAgentJob(ExtensionAgentJobRequestDTO $request): void
                {
                }
            },
            new NullLogger(),
            new EventDispatcher(),
            new SettingsPathResolver('/tmp', '/tmp/home'),
        );

        return new ChildExtensionSelectionService($appConfig, $manager);
    }

    /** @param list<string>|null $extensions */
    private function definition(?array $extensions): AgentDefinitionDTO
    {
        return new AgentDefinitionDTO(
            name: 'scout',
            description: 'scout',
            tools: ['read'],
            extensions: $extensions,
        );
    }
}

final class ChildExtensionSelectionOkExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
    }
}

final class ChildExtensionSelectionFailingExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        throw new \RuntimeException('boom');
    }
}
