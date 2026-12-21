<?php

declare(strict_types=1);

namespace Ineersa\Tui\Extension;

use Ineersa\Hatfield\ExtensionApi\Session\DTO\BackgroundSnapshotDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionContextUsageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\DTO\SessionMessageDTO;
use Ineersa\Hatfield\ExtensionApi\Session\SessionContextInterface;
use Ineersa\Tui\Listener\FooterStateInitializer;
use Ineersa\Tui\Runtime\TuiSessionState;

/** Reads the same live projection as the footer without copying it into runtime state. */
final class TuiSessionContextDecorator implements SessionContextInterface
{
    private ?TuiSessionState $state = null;

    public function __construct(private readonly SessionContextInterface $inner)
    {
    }

    public function bindState(?TuiSessionState $state): void
    {
        $this->state = $state;
    }

    public function getSessionId(): string
    {
        return $this->inner->getSessionId();
    }

    public function getSessionDisplayTitle(): ?string
    {
        return $this->inner->getSessionDisplayTitle();
    }

    public function getSessionEventsPath(): ?string
    {
        return $this->inner->getSessionEventsPath();
    }

    public function getBackgroundSnapshot(): BackgroundSnapshotDTO
    {
        return $this->inner->getBackgroundSnapshot();
    }

    public function sendMessage(SessionMessageDTO $message): void
    {
        $this->inner->sendMessage($message);
    }

    public function getContextUsage(): ?SessionContextUsageDTO
    {
        $state = $this->state;
        $sessionId = $this->getSessionId();
        if (null === $state || '' === $sessionId || $state->sessionId !== $sessionId) {
            return null;
        }

        $invocation = $state->footerInvocation;
        $answering = null !== $invocation && !$invocation->completed;
        $model = $answering ? $invocation->model : $state->footerModel;
        $reasoning = trim($answering ? $invocation->reasoning : $state->footerReasoning);

        return new SessionContextUsageDTO(
            '' === $model ? null : FooterStateInitializer::shortModelName($model),
            $state->usage->latestInputTokens > 0 ? $state->usage->latestInputTokens : null,
            $model === $state->footerModel && $state->contextWindow > 0 ? $state->contextWindow : null,
            '' === $reasoning ? null : $reasoning,
        );
    }
}
