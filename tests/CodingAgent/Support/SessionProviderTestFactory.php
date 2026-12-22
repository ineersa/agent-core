<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\CodingAgent\Runtime\ChildRunTranscriptSnapshotProvider;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Replay\SessionReplayCoordinator;
use Ineersa\CodingAgent\Session\RunHistoryIndex;
use Ineersa\CodingAgent\Session\SessionHistoryProvider;
use Ineersa\CodingAgent\Session\SessionTranscriptProvider;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/** Real projection and history providers over the store a test supplies. */
final class SessionProviderTestFactory
{
    public static function projector(EventSubscriberInterface ...$subscribers): TranscriptProjector
    {
        return new TranscriptProjector(self::dispatcher(...$subscribers));
    }

    public static function transcripts(RunHistorySourceProviderInterface $sources, EventSubscriberInterface ...$subscribers): SessionTranscriptProvider
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();

        return new SessionTranscriptProvider(new SessionReplayCoordinator(
            $sources,
            new RunStateReducer($serializer, new ToolExecutionEndPayloadCodec($serializer), messageNormalizer: new AgentMessageNormalizer(), assistantMessageFactory: new ReplayAssistantMessageFactory()),
            self::eventMapper(),
            self::dispatcher(...$subscribers),
            new NullLogger(),
            new InMemoryCommandStore(),
            static fn (): null => null,
        ));
    }

    public static function childSnapshots(EventStoreInterface $events, EventSubscriberInterface ...$subscribers): ChildRunTranscriptSnapshotProvider
    {
        return new ChildRunTranscriptSnapshotProvider($events, self::eventMapper(), self::dispatcher(...$subscribers));
    }

    /** @param list<RunEvent> $events */
    public static function history(HatfieldSessionStore $sessions, array $events = []): SessionHistoryProvider
    {
        return new SessionHistoryProvider(
            HistoryEventStoreFactory::create($sessions, $events),
            new RunHistoryIndex(new LockFactory(new FlockStore()), new NullLogger()),
        );
    }

    /** Without subscribers every event is accepted and nothing is projected. */
    private static function dispatcher(EventSubscriberInterface ...$subscribers): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        foreach ($subscribers as $subscriber) {
            $dispatcher->addSubscriber($subscriber);
        }

        return $dispatcher;
    }

    private static function eventMapper(): RuntimeEventMapper
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();

        return new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec($serializer), $serializer);
    }
}
