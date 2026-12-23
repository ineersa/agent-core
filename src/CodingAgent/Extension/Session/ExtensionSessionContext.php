<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Session;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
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
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionContextUsageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\Exception\SessionInputUnavailableException;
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
        private RunOperationalStatusReaderInterface $runStatuses,
        private EventStoreInterface $runEvents,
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

    public function getSessionEventsPath(): ?string
    {
        $sessionId = $this->getSessionId();

        return '' === $sessionId ? null : $this->sessionStore->resolveSessionEventsPath($sessionId);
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
                'run_id' => $sessionId, 'session_id' => $sessionId, 'exception_class' => $exception::class, 'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
            ]);

            return new BackgroundSnapshotDTO($sessionId, null, null);
        }

        return new BackgroundSnapshotDTO(
            $sessionId,
            \count(array_filter($snapshot->children, static fn (BackgroundChildStatusDTO $child): bool => !(RunStatus::tryFrom($child->status)?->isTerminal() ?? false))),
            \count(array_filter($snapshot->work, static fn (BackgroundWorkDTO $work): bool => !$work->terminal && 'bash' === $work->kind)),
            $snapshot->schedules,
        );
    }

    public function getContextUsage(): ?SessionContextUsageDTO
    {
        // Interactive usage belongs to the TUI projection, not the runtime process.
        return null;
    }

    public function sendMessage(SessionMessageDTO $message): void
    {
        $notBlank = new Assert\NotBlank(normalizer: 'trim');
        $violations = $this->validator->validate([
            'source' => $message->source, 'label' => $message->label, 'text' => $message->text,
            'details' => $message->details, 'preview' => $message->preview,
        ], new Assert\Collection([
            'source' => $notBlank, 'label' => $notBlank, 'text' => $notBlank,
            'details' => new Assert\All([new Assert\Type('string')]),
            'preview' => new Assert\NotBlank(allowNull: true, normalizer: 'trim'),
        ]));
        if (0 !== $violations->count()) {
            throw new ValidationFailedException($message, $violations);
        }
        $sessionId = $this->getSessionId();
        if ('' === $sessionId) {
            throw new SessionInputUnavailableException('No session is selected.');
        }
        // Typed input waits in the TUI in these states; an extension retries on
        // a later session event instead. A session holding only standalone
        // !shell commands has no RunStarted, so no model to run a follow-up.
        $status = $this->runStatuses->findOperationalStatus($sessionId)?->status;
        if (null === $status || !$this->hasAgentRun($sessionId)) {
            throw new SessionInputUnavailableException(\sprintf('Session "%s" has no agent run yet.', $sessionId));
        }
        if (RunStatus::Cancelling === $status) {
            throw new SessionInputUnavailableException(\sprintf('Session "%s" is cancelling.', $sessionId));
        }

        // A follow-up wakes an idle or cancelled session, like typed input, and
        // waits for a safe boundary in an active one. The provenance keeps it
        // out of human input.
        $this->client->send($sessionId, new UserCommand(UserCommandTypeEnum::FollowUp, $message->text, ['metadata' => [
            'extension_message' => ['source' => $message->source, 'label' => $message->label, 'details' => $message->details, ...(null === $message->preview ? [] : ['preview' => $message->preview])],
        ]]));
    }

    private function hasAgentRun(string $sessionId): bool
    {
        // RunStarted comes first in an agent session and after a few events in
        // one that began with !shell, so the forward scan stops early.
        foreach ($this->runEvents->rangeFor($sessionId, 1, $this->runEvents->latestSequenceFor($sessionId) ?? 0) as $event) {
            if (RunEventTypeEnum::RunStarted->value === $event->type) {
                return true;
            }
        }

        return false;
    }
}
