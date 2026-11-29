<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Session;

use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundChildStatusDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkDTO;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\BackgroundSnapshotDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class ExtensionSessionContext implements SessionContextInterface
{
    public function __construct(
        private ExtensionSessionEventPublisher $events,
        private HatfieldSessionStore $sessionStore,
        private BackgroundWorkSnapshotProvider $backgroundWork,
        private LoggerInterface $logger,
        private ValidatorInterface $validator,
        // The process client owns interactive session selection. Lazy: it
        // publishes selection through the extension events this API serves.
        #[Autowire(service: JsonlProcessAgentSessionClient::class, lazy: true)]
        private AgentSessionClient $client,
    ) {
    }

    public function getSessionId(): string
    {
        return $this->events->sessionId();
    }

    public function getSessionDisplayTitle(): ?string
    {
        $sessionId = $this->getSessionId();

        return '' === $sessionId ? null : $this->sessionStore->findDisplayTitle($sessionId);
    }

    public function getBackgroundSnapshot(): BackgroundSnapshotDTO
    {
        $sessionId = $this->getSessionId();
        if ('' === $sessionId) {
            return new BackgroundSnapshotDTO($sessionId, null, null);
        }
        try {
            $snapshot = $this->backgroundWork->snapshot($sessionId);
        } catch (\Throwable $exception) {
            $this->logger->warning('extension.background_inventory_unavailable', [
                'component' => 'extension_session_context', 'event_type' => 'background_inventory_unavailable',
                'run_id' => $sessionId, 'session_id' => $sessionId, 'exception_class' => $exception::class,
            ]);

            return new BackgroundSnapshotDTO($sessionId, null, null);
        }

        return new BackgroundSnapshotDTO(
            $sessionId,
            \count(array_filter($snapshot->children, static fn (BackgroundChildStatusDTO $child): bool => !(RunStatus::tryFrom($child->status)?->isTerminal() ?? false))),
            \count(array_filter($snapshot->work, static fn (BackgroundWorkDTO $work): bool => !$work->terminal && \in_array($work->kind, ['bash', 'code_mode'], true))),
            $snapshot->schedules,
        );
    }

    public function sendMessage(SessionMessageDTO $message): void
    {
        $sessionId = $this->getSessionId();
        $notBlank = new Assert\NotBlank(normalizer: 'trim');
        $violations = $this->validator->validate([
            'session_id' => $sessionId, 'source' => $message->source, 'label' => $message->label,
            'text' => $message->text, 'details' => $message->details,
        ], new Assert\Collection([
            'session_id' => $notBlank, 'source' => $notBlank, 'label' => $notBlank, 'text' => $notBlank,
            'details' => new Assert\All([new Assert\Type('string')]),
        ]));
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($message, $violations);
        }

        // A follow-up wakes an idle or cancelled session, like typed input, and
        // waits for a safe boundary in an active one. The provenance keeps it
        // out of human input.
        $this->client->send($sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, $message->text, ['metadata' => [
            'extension_message' => ['source' => $message->source, 'label' => $message->label, 'details' => $message->details],
        ]]));
    }
}
