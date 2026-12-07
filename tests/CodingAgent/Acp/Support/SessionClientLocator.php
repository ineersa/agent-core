<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Acp\Support;

use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Process\JsonlProcessAgentSessionClient;
use Psr\Container\ContainerInterface;

/**
 * The client locator of an ACP session factory for tests: hands out the given session clients, one per
 * request in order, under the id the factory asks the container by.
 */
final class SessionClientLocator implements ContainerInterface
{
    /** @var list<string> What was asked for, in order */
    public array $requests = [];

    /** @param list<AgentSessionClient> $clients */
    public function __construct(
        private array $clients,
        private readonly string $exhausted = 'A session asked for a client and none was left.',
    ) {
    }

    public function get(string $id): mixed
    {
        $this->requests[] = $id;

        return array_shift($this->clients) ?? throw new \LogicException($this->exhausted);
    }

    public function has(string $id): bool
    {
        return JsonlProcessAgentSessionClient::class === $id;
    }
}
