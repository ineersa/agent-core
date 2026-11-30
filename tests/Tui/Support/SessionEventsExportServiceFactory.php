<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Support;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\ReplayEventPreparer;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Session\Export\EffectiveModelContextProjector;
use Ineersa\CodingAgent\Session\History\HistoryProjector;
use Ineersa\CodingAgent\Session\History\HistoryReplayFilter;
use Ineersa\Tui\Export\SessionEventsExportService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\Component\Filesystem\Filesystem;

final class SessionEventsExportServiceFactory
{
    public static function create(
        ?ToolboxInterface $toolbox = null,
        ?LoggerInterface $logger = null,
    ): SessionEventsExportService {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();

        return new SessionEventsExportService(
            contextProjector: new EffectiveModelContextProjector(
                eventPayloadNormalizer: new EventPayloadNormalizer(),
                replayEventPreparer: new ReplayEventPreparer(),
                historyReplayFilter: new HistoryReplayFilter(new HistoryProjector()),
                runStateReducer: new RunStateReducer(
                    AttributeSerializerValidatorTestFactory::denormalizer(),
                    new ToolExecutionEndPayloadCodec($serializer),
                    messageNormalizer: new AgentMessageNormalizer(),
                    assistantMessageFactory: new ReplayAssistantMessageFactory(),
                ),
                messageStorage: AttributeSerializerValidatorTestFactory::messageStorage(),
            ),
            toolbox: $toolbox ?? new Toolbox([]),
            filesystem: new Filesystem(),
            logger: $logger ?? new NullLogger(),
        );
    }
}
