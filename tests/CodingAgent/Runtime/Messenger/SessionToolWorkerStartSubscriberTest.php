<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\DeliverExternalAgentMessageDTO;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Runtime\Messenger\SessionToolWorkerStartSubscriber;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\SessionToolWorkerStartHookInterface;
use Ineersa\HatfieldExt\Hatfield360\Hatfield360Extension;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

use function Amp\async;
use function Amp\ByteStream\splitLines;
use function Amp\Socket\listen;

#[CoversClass(SessionToolWorkerStartSubscriber::class)]
final class SessionToolWorkerStartSubscriberTest extends IsolatedKernelTestCase
{
    public function testOnlyControllerToolSlotRunsOwnerHooks(): void
    {
        $registry = new ExtensionHookRegistry();
        $hook = $this->createMock(SessionToolWorkerStartHookInterface::class);
        $hook->expects($this->once())->method('onSessionToolWorkerStart')->with(new AfterSessionStartHookContextDTO('owner'));
        $registry->addSessionToolWorkerStartHook($hook);
        $previous = getenv('HATFIELD_CODE_MODE_REPLY_SLOT');
        try {
            $subscriber = new SessionToolWorkerStartSubscriber($registry, new NullLogger(), 'owner');
            putenv('HATFIELD_CODE_MODE_REPLY_SLOT=tool-1');
            $subscriber(self::starting('tool'));
            putenv('HATFIELD_CODE_MODE_REPLY_SLOT=extension_agent');
            $subscriber(self::starting('extension_agent'));
            putenv('HATFIELD_CODE_MODE_REPLY_SLOT=tool-0');
            $subscriber(self::starting('agent'));
            (new SessionToolWorkerStartSubscriber($registry, new NullLogger(), ''))(self::starting('tool'));
            $subscriber(self::starting('tool', 'agent', 'code_mode_requests'));
        } finally {
            putenv(false === $previous ? 'HATFIELD_CODE_MODE_REPLY_SLOT' : 'HATFIELD_CODE_MODE_REPLY_SLOT='.$previous);
        }
    }

    public function testRegisteredExtensionPushReachesEstablishedRunMailboxBeforeAnyToolCall(): void
    {
        $container = self::getContainer();
        $fixture = new SubmissionFixture($container);
        $directory = TestDirectoryIsolation::createOsTempDir('mail');
        $endpoint = $directory.'/m.sock';
        $server = listen('unix://'.$endpoint);
        $environment = [
            'HATFIELD_SESSION_ID' => $fixture->parent,
            'HATFIELD_CODE_MODE_REPLY_SLOT' => 'tool-0',
            'H360_MAIL_ENDPOINT' => $endpoint,
            'H360_STATUS_LAUNCH_ID' => 'launch',
            'H360_STATUS_TOKEN' => 'credential',
        ];
        $previous = [];
        foreach ($environment as $key => $value) {
            $previous[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $deadline = new TimeoutCancellation(5);
        $dispatcher = $container->get('event_dispatcher');
        $queued = new DeferredFuture();
        $onSend = static function (SendMessageToTransportsEvent $event) use ($queued): void {
            if ($event->getEnvelope()->getMessage() instanceof DeliverExternalAgentMessageDTO) {
                $queued->complete();
            }
        };
        $dispatcher->addListener(SendMessageToTransportsEvent::class, $onSend);
        try {
            (new Hatfield360Extension())->register($container->get(ExtensionApiInterface::class));
            $dispatcher->dispatch(self::starting('tool', 'agent', 'code_mode_requests'));
            $peer = async(static function () use ($server, $deadline): void {
                $socket = $server->accept($deadline);
                self::assertNotNull($socket);
                try {
                    $lines = splitLines($socket, $deadline);
                    $lines->valid();
                    self::assertSame(['type' => 'hello', 'launchId' => 'launch', 'token' => 'credential'], json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR));
                    $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\"}\n{\"type\":\"mail\",\"message\":{\"id\":\"startup-mail\",\"from\":\"heron\",\"text\":\"Before any tool call\",\"replyTo\":null,\"sentAt\":1}}\n");
                } finally {
                    $socket->close();
                }
            });
            $peer->await($deadline);
            $queued->getFuture()->await($deadline);
            $transport = $container->get('messenger.transport.run_control');
            $this->assertInstanceOf(InMemoryTransport::class, $transport);
            $sent = $transport->getSent();
            $this->assertCount(1, $sent);
            $message = $sent[0]->getMessage();
            $this->assertInstanceOf(DeliverExternalAgentMessageDTO::class, $message);
            $this->assertSame($fixture->parent, $message->runId());
            $this->assertSame('startup-mail', $message->message->messageId);
            $this->assertSame('heron', $message->message->from);
            $container->get('agent.command.bus')->dispatch($sent[0]->with(new ReceivedStamp('run_control')));
            $mailbox = $container->get(CommandStoreInterface::class);
            $this->assertTrue($mailbox->has($fixture->parent, $message->identity));
            $this->assertFalse($mailbox->has($fixture->child, $message->identity));
        } finally {
            $dispatcher->removeListener(SendMessageToTransportsEvent::class, $onSend);
            $server->close();
            TestDirectoryIsolation::removeDirectory($directory);
            foreach ($previous as $key => [$value, $env, $serverValue]) {
                putenv(false === $value ? $key : $key.'='.$value);
                unset($_ENV[$key], $_SERVER[$key]);
                if (null !== $env) {
                    $_ENV[$key] = $env;
                }
                if (null !== $serverValue) {
                    $_SERVER[$key] = $serverValue;
                }
            }
        }
    }

    private static function starting(string ...$receivers): WorkerStartedEvent
    {
        return new WorkerStartedEvent(new Worker(array_combine($receivers, array_map(static fn (): InMemoryTransport => new InMemoryTransport(), $receivers)), new TestMessageBus()));
    }
}
