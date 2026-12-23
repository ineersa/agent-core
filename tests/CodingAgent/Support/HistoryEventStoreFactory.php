<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Replay\ReplayAssistantMessageFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Agent\Artifact\AgentIdFactory;
use Ineersa\CodingAgent\Entity\DeferredSubagentChild;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\FileRunSequenceAllocator;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\RunPresentationProjectorFactory;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class HistoryEventStoreFactory
{
    public static function presentationFactory(): RunPresentationProjectorFactory
    {
        return new RunPresentationProjectorFactory(new ReplayAssistantMessageFactory(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()));
    }

    /**
     * @param list<RunEvent>          $events
     * @param ?AgentChildRunDirectory $children null when no run of the test is a child
     */
    public static function create(HatfieldSessionStore $sessionStore, array $events = [], ?LoggerInterface $logger = null, ?LockFactory $locks = null, ?AgentChildRunDirectory $children = null): SessionRunEventStore
    {
        $locks ??= new LockFactory(new FlockStore());
        $store = new SessionRunEventStore(
            $sessionStore, $children ?? self::noChildren(), new SessionAgentArtifactPathResolver($sessionStore),
            new EventPayloadNormalizer(), $locks, $logger ?? new NullLogger(), new FileRunSequenceAllocator(),
            self::presentationFactory(), new RunLockManager($locks, lockKeyPrefix: 'hatfield-run-'),
        );
        if ([] !== $events) {
            PreparedEventStoreSeeder::appendMany($store, $events);
        }

        return $store;
    }

    /** For tests without a database. */
    private static function noChildren(): AgentChildRunDirectory
    {
        return (new class('no children') extends TestCase {
            public function directory(): AgentChildRunDirectory
            {
                $connection = $this->createStub(Connection::class);
                $connection->method('fetchAssociative')->willReturn(false);
                $manager = $this->createStub(EntityManagerInterface::class);
                $manager->method('getConnection')->willReturn($connection);
                $manager->method('getClassMetadata')->willReturn(new ClassMetadata(DeferredSubagentChild::class));
                $registry = $this->createStub(ManagerRegistry::class);
                $registry->method('getManagerForClass')->willReturn($manager);

                return new AgentChildRunDirectory(new DeferredSubagentChildRepository(
                    $registry, $this->createStub(SerializerInterface::class), $this->createStub(ValidatorInterface::class),
                    $this->createStub(ClockInterface::class), new AgentIdFactory(),
                ));
            }
        })->directory();
    }
}
