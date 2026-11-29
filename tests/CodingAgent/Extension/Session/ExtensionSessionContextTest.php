<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension\Session;

use Ineersa\CodingAgent\Extension\Session\ExtensionSessionContext;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

final class ExtensionSessionContextTest extends IsolatedKernelTestCase
{
    public function testSendMessageFollowsUpTheSelectedSessionWithExtensionProvenance(): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->once())->method('send')->with('7', new UserCommand(UserCommandTypeEnum::FollowUp, 'Message from heron.', ['metadata' => [
            'extension_message' => ['source' => 'hatfield-360', 'label' => 'Agent mail from heron', 'details' => ['message_id' => 'm1']],
        ]]));
        [$context, $events] = $this->context($client);
        $events->select('7', false);

        $context->sendMessage(new SessionMessageDTO('hatfield-360', 'Agent mail from heron', 'Message from heron.', ['message_id' => 'm1']));
    }

    public static function refusedMessages(): iterable
    {
        yield 'no selected session' => ['', new SessionMessageDTO('hatfield-360', 'Agent mail', 'Hi'), 'session_id'];
        yield 'blank text' => ['7', new SessionMessageDTO('hatfield-360', 'Agent mail', ' '), 'text'];
        yield 'blank label' => ['7', new SessionMessageDTO('hatfield-360', '', 'Hi'), 'label'];
        yield 'blank source' => ['7', new SessionMessageDTO('', 'Agent mail', 'Hi'), 'source'];
        yield 'non-string detail' => ['7', new SessionMessageDTO('hatfield-360', 'Agent mail', 'Hi', ['count' => 1]), 'details'];
    }

    #[DataProvider('refusedMessages')]
    public function testSendMessageRefusesInvalidDeliveryWithoutSending(string $sessionId, SessionMessageDTO $message, string $field): void
    {
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->never())->method('send');
        [$context, $events] = $this->context($client);
        if ('' !== $sessionId) {
            $events->select($sessionId, false);
        }

        try {
            $context->sendMessage($message);
            $this->fail('An invalid message must be refused.');
        } catch (ValidationFailedException $exception) {
            $this->assertStringContainsString('['.$field.']', $exception->getViolations()->get(0)->getPropertyPath());
        }
    }

    /** @return array{ExtensionSessionContext, ExtensionSessionEventPublisher} */
    private function context(AgentSessionClient $client): array
    {
        $events = new ExtensionSessionEventPublisher(new EventDispatcher(), new NullLogger());

        return [new ExtensionSessionContext(
            $events,
            self::getContainer()->get(HatfieldSessionStore::class),
            self::getContainer()->get(BackgroundWorkSnapshotProvider::class),
            new NullLogger(),
            Validation::createValidator(),
            $client,
        ), $events];
    }
}
