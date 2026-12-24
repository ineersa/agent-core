<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

/**
 * The ACP sessions of one connection, by session id.
 */
final class AcpSessionRegistry
{
    /** @var array<string, AcpSession> */
    private array $sessions = [];

    public function add(AcpSession $session): void
    {
        $this->sessions[$session->sessionId()] = $session;
    }

    public function find(string $sessionId): ?AcpSession
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function remove(AcpSession $session): void
    {
        // Only while the entry is this session: a load may have put another one in its place.
        if ($session === $this->find($session->sessionId())) {
            unset($this->sessions[$session->sessionId()]);
        }
    }

    /** @return list<AcpSession> */
    public function all(): array
    {
        return array_values($this->sessions);
    }

    public function clear(): void
    {
        $this->sessions = [];
    }
}
