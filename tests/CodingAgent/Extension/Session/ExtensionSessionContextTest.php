<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Session;

use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\InMemoryEventStore;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionContext;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\Exception\SessionInputUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

final class ExtensionSessionContextTest extends IsolatedKernelTestCase
{
    public function testResolvesTheSelectedCanonicalEventsPath(): void
    {
        [$context, $events] = $this->context($this->createStub(AgentSessionClient::class), null, []);
        $this->assertNull($context->getContextUsage());
        $this->assertNull($context->getSessionEventsPath());
        $sessions = self::getContainer()->get(HatfieldSessionStore::class);
        $runId = $sessions->createSession('path proof');
        self::getContainer()->get(PreparedTransitionEventStoreInterface::class)->appendTransition(
            [new RunEvent($runId, 0, 0, RunEventTypeEnum::RunStarted->value)],
            ['run_id' => $runId, 'predecessor_seq' => 0],
        );
        $events->select($runId, false);
        $this->assertNull($context->getContextUsage());
        $path = $context->getSessionEventsPath();
        $this->assertSame($sessions->resolveSessionsBasePath().'/'.$runId.'/events.jsonl', $path);
        $this->assertSame(self::getContainer()->get(SessionRunEventStore::class)->historySource($runId)->path, $path);
        $this->assertStringStartsWith('/', $path);
        $this->assertStringContainsString(RunEventTypeEnum::RunStarted->value, (string) file_get_contents($path));
    }

    public function testSendMessageFollowsUpTheSelectedSessionWithExtensionProvenance(): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('send')->with('7', new UserCommand(UserCommandTypeEnum::FollowUp, 'Message from heron.', ['metadata' => [
            'extension_message' => ['source' => 'hatfield-360', 'label' => 'Agent mail from heron', 'details' => ['message_id' => 'm1'], 'preview' => 'What are you on?'],
        ]]));
        [$context, $events] = $this->context($client, RunStatus::Running, [RunEventTypeEnum::RunStarted]);
        $events->select('7', false);

        $context->sendMessage(new SessionMessageDTO('hatfield-360', 'Agent mail from heron', 'Message from heron.', ['message_id' => 'm1'], 'What are you on?'));
    }

    public function testSendMessageFollowsUpAPromptStartedAfterStandaloneShell(): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('send');
        [$context, $events] = $this->context($client, RunStatus::Completed, ['tool_execution_end', RunEventTypeEnum::RunStarted]);
        $events->select('7', false);

        $context->sendMessage(new SessionMessageDTO('hatfield-360', 'Agent mail', 'Hi'));
    }

    public static function unavailableSessions(): iterable
    {
        yield 'no selected session' => [false, RunStatus::Running, [RunEventTypeEnum::RunStarted], 'No session is selected.'];
        yield 'no operational run' => [true, null, [], 'has no agent run yet'];
        yield 'only standalone shell' => [true, RunStatus::Completed, ['tool_execution_end'], 'has no agent run yet'];
        yield 'cancelling' => [true, RunStatus::Cancelling, [RunEventTypeEnum::RunStarted], 'is cancelling'];
    }

    /** @param list<RunEventTypeEnum|string> $eventTypes */
    #[DataProvider('unavailableSessions')]
    public function testSendMessageRefusesSessionThatCannotTakeInput(bool $selected, ?RunStatus $status, array $eventTypes, string $reason): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->never())->method('send');
        [$context, $events] = $this->context($client, $status, $eventTypes);
        if ($selected) {
            $events->select('7', false);
        }

        $this->expectException(SessionInputUnavailableException::class);
        $this->expectExceptionMessage($reason);
        $context->sendMessage(new SessionMessageDTO('hatfield-360', 'Agent mail', 'Hi'));
    }

    public static function refusedMessages(): iterable
    {
        yield 'blank text' => ['7', new SessionMessageDTO('hatfield-360', 'Agent mail', ' '), 'text'];
        yield 'blank label' => ['7', new SessionMessageDTO('hatfield-360', '', 'Hi'), 'label'];
        yield 'blank source' => ['7', new SessionMessageDTO('', 'Agent mail', 'Hi'), 'source'];
        yield 'non-string detail' => ['7', new SessionMessageDTO('hatfield-360', 'Agent mail', 'Hi', ['count' => 1]), 'details'];
        yield 'blank preview' => ['7', new SessionMessageDTO('hatfield-360', 'Agent mail', 'Hi', [], ' '), 'preview'];
    }

    #[DataProvider('refusedMessages')]
    public function testSendMessageRefusesInvalidDeliveryWithoutSending(string $sessionId, SessionMessageDTO $message, string $field): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->never())->method('send');
        [$context, $events] = $this->context($client, RunStatus::Running, [RunEventTypeEnum::RunStarted]);
        $events->select($sessionId, false);

        try {
            $context->sendMessage($message);
            $this->fail('An invalid message must be refused.');
        } catch (ValidationFailedException $exception) {
            $this->assertStringContainsString('['.$field.']', $exception->getViolations()->get(0)->getPropertyPath());
        }
    }

    /**
     * @param list<RunEventTypeEnum|string> $eventTypes events of session "7", in order
     *
     * @return array{ExtensionSessionContext, ExtensionSessionEventPublisher}
     */
    private function context(AgentSessionClient $client, ?RunStatus $status, array $eventTypes): array
    {
        $events = new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger());
        $statuses = $this->createStub(RunOperationalStatusReaderInterface::class);
        $statuses->method('findOperationalStatus')->willReturn(null === $status ? null : new RunOperationalStatusDTO($status, \count($eventTypes)));
        $runEvents = new InMemoryEventStore();
        foreach ($eventTypes as $index => $type) {
            $runEvents->seed(new RunEvent('7', $index + 1, 0, $type instanceof RunEventTypeEnum ? $type->value : $type));
        }

        return [new ExtensionSessionContext(
            $events,
            self::getContainer()->get(HatfieldSessionStore::class),
            self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            new NullLogger(),
            Validation::createValidator(),
            $statuses,
            $runEvents,
            $client,
        ), $events];
    }
}
