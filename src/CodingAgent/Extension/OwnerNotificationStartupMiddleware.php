<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\CodingAgent\Extension\DTO\DeliverOwnerNotificationDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final readonly class OwnerNotificationStartupMiddleware implements MiddlewareInterface
{
    public function __construct(private EventStoreInterface $events, private HatfieldSessionStore $sessions)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if ($message instanceof DeliverOwnerNotificationDTO
            && 'run_control' === $envelope->last(ReceivedStamp::class)?->getTransportName()
            && $this->sessions->exists($message->runId()) && null === $this->events->latestSequenceFor($message->runId())) {
            throw new RecoverableMessageHandlingException('Attributed notification is waiting for session history: '.$message->runId(), retryDelay: 1000);
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
