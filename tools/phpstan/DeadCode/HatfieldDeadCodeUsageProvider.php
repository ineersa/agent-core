<?php

declare(strict_types=1);

namespace Ineersa\Tools\PHPStan\DeadCode;

use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionProvenanceDTO;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionReceiptDTO;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Extension\ChildRun\Metadata\RunStartedMetadataDTO;
use Ineersa\CodingAgent\Extension\ChildRun\Metadata\RunStartedSessionMetadataDTO;
use Ineersa\CodingAgent\Extension\ChildRun\Metadata\RunStartedToolsScopeDTO;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\Http\LlmCancelAwareHttpClient;
use Ineersa\CodingAgent\Mcp\DTO\McpServerDescriptionDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolDescriptionDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolSearchResultDTO;
use Ineersa\CodingAgent\Mcp\DTO\McpToolSummaryDTO;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\Hatfield\ExtensionApi\Agent\AgentRunnerInterface;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Hatfield\ExtensionApi\Session\SessionEventReaderInterface;
use Ineersa\Hatfield\ExtensionApi\Tui\TuiExtensionContextInterface;
use Ineersa\HatfieldExt\ObservationalMemory\DTO\LibrarianResponseDTO;
use Ineersa\Tui\Theme\ThemeColorEnum;
use ShipMonk\PHPStan\DeadCode\Provider\ReflectionBasedMemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\VirtualUsageData;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Marks Hatfield dynamic entry points that ShipMonk cannot infer from PHP alone.
 *
 * Coverage is intentionally narrow:
 * - EventSubscriberInterface::getSubscribedEvents (Symfony provider marks
 *   returned listener methods, not the entrypoint itself)
 * - published ExtensionApi contracts
 * - theme YAML palette tokens
 * - proven Symfony Serializer / durable projection / event payload types
 *
 * No class-wide internal-interface exemptions. Native call analysis covers
 * production interface methods; test-only interface members stay deletable.
 */
final class HatfieldDeadCodeUsageProvider extends ReflectionBasedMemberUsageProvider
{
    /**
     * Exact classes whose public properties are read by Symfony Serializer,
     * Validator, durable projection persistence, or event-payload denormalization.
     *
     * @var list<class-string>
     */
    private const array SERIALIZED_PROPERTY_CLASSES = [
        ModelNotificationDTO::class,
        DeferredSubagentBatchProjectionDTO::class,
        DeferredSubagentChildProjectionDTO::class,
        RunMetadata::class,
        RunStartedMetadataDTO::class,
        RunStartedSessionMetadataDTO::class,
        RunStartedToolsScopeDTO::class,
        SubagentProgressSnapshotDTO::class,
        LibrarianResponseDTO::class,
        // CliToolCallHandler normalizes these discovery replies with Serializer.
        McpServerDescriptionDTO::class,
        McpToolDescriptionDTO::class,
        McpToolSearchResultDTO::class,
        McpToolSummaryDTO::class,
    ];

    protected function shouldMarkMethodAsUsed(\ReflectionMethod $method): ?VirtualUsageData
    {
        if ('getSubscribedEvents' === $method->getName()
            && $method->getDeclaringClass()->implementsInterface(EventSubscriberInterface::class)) {
            return VirtualUsageData::withNote('Symfony EventSubscriberInterface DIC entrypoint');
        }

        $className = $method->getDeclaringClass()->getName();

        if (str_starts_with($className, 'Ineersa\\Hatfield\\ExtensionApi\\')) {
            return VirtualUsageData::withNote('Published Hatfield ExtensionApi contract');
        }

        // These published capability methods must remain on every implementor
        // (host bridge and test doubles), even without current in-repo callers.
        // The Castor extension was the last local rewrite-hook registration.
        // Task-workflow now installs a versioned project skill instead of registering one.
        if (\in_array($method->getName(), ['registerToolResultHook', 'registerToolCallRewriteHook', 'registerSkill', 'agent', 'sessionEvents'], true)
            && $method->getDeclaringClass()->implementsInterface(ExtensionApiInterface::class)) {
            return VirtualUsageData::withNote('Published ExtensionApiInterface method with no current extension callers');
        }

        // External extensions consume these exact public TUI methods even when
        // no bundled extension calls them; keep internal methods analyzable.
        if (\in_array($method->getName(), ['setExtensionWarning', 'formatMuted', 'formatRolePrefix', 'turnRowsInDisplayOrder', 'setStatus', 'onTick'], true)
            && $method->getDeclaringClass()->implementsInterface(TuiExtensionContextInterface::class)) {
            return VirtualUsageData::withNote('Published TuiExtensionContextInterface method with no current extension callers');
        }

        if ('contextWindow' === $method->getName()
            && $method->getDeclaringClass()->implementsInterface(AgentRunnerInterface::class)) {
            return VirtualUsageData::withNote('Published AgentRunnerInterface method with no current extension callers');
        }

        if ('readRange' === $method->getName()
            && $method->getDeclaringClass()->implementsInterface(SessionEventReaderInterface::class)) {
            return VirtualUsageData::withNote('Published SessionEventReaderInterface method with no current extension callers');
        }

        if ('getSessionEventsPath' === $method->getName()
            && $method->getDeclaringClass()->implementsInterface(SessionContextInterface::class)) {
            return VirtualUsageData::withNote('Published SessionContextInterface method with no current extension callers');
        }

        // Measured with this rule removed: ShipMonk reports both required
        // HttpClientInterface methods as "all usages excluded by tests excluder".
        // LlmCancelAwareHttpClient::stream is invoked by vendor AsyncResponse via
        // HttpClientInterface; concrete override call sites are not attributed.
        if (LlmCancelAwareHttpClient::class === $className
            && \in_array($method->getName(), ['stream', 'withOptions'], true)
            && $method->getDeclaringClass()->implementsInterface(HttpClientInterface::class)) {
            return VirtualUsageData::withNote('HttpClientInterface method called through vendor AsyncResponse / typed interface');
        }

        return null;
    }

    protected function shouldMarkPropertyAsRead(\ReflectionProperty $property): ?VirtualUsageData
    {
        $className = $property->getDeclaringClass()->getName();

        if (str_starts_with($className, 'Ineersa\\Hatfield\\ExtensionApi\\')) {
            return VirtualUsageData::withNote('Published Hatfield ExtensionApi contract');
        }

        if (\in_array($className, self::SERIALIZED_PROPERTY_CLASSES, true)) {
            return VirtualUsageData::withNote('Symfony Serializer / Validator / durable projection / event payload property');
        }

        if (\in_array($className, [BackgroundCompletionProvenanceDTO::class, BackgroundCompletionReceiptDTO::class, DeliverBackgroundCompletionDTO::class], true)
            && \in_array($property->getName(), ['deferredId', 'invocation'], true)) {
            return VirtualUsageData::withNote('Native PHP wire fields on persisted background notifications');
        }

        // PHP stream wrappers expose a public $context filled by the engine.
        if ('context' === $property->getName()
            && $property->getDeclaringClass()->hasMethod('stream_open')) {
            return VirtualUsageData::withNote('PHP stream-wrapper engine-managed $context property');
        }

        return null;
    }

    protected function shouldMarkEnumCaseAsUsed(\ReflectionEnumUnitCase $enumCase): ?VirtualUsageData
    {
        if (ThemeColorEnum::class === $enumCase->getDeclaringClass()->getName()) {
            return VirtualUsageData::withNote('Theme YAML palette token resolved by enum string value');
        }

        return null;
    }
}
