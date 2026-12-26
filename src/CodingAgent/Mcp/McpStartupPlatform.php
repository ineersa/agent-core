<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp;

use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\RunCancellationToken;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Psr\Log\LoggerInterface;

use function Amp\delay;

/** Wait in the LLM worker, before the adapter takes its tool snapshot, never in the controller. */
final class McpStartupPlatform implements PlatformInterface
{
    /** @var array<string, true> */
    private array $timedOut = [];

    public function __construct(
        private readonly PlatformInterface $inner,
        private readonly McpToolCatalogStoreInterface $catalogs,
        private readonly RunOperationalStatusReaderInterface $statuses,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function invoke(ModelInvocationRequest $request): PlatformInvocationResult
    {
        $runId = $request->input->runId;
        if (null === $runId || '' === $runId || false === $request->options->toolsEnabled) {
            return $this->inner->invoke($request);
        }

        $deadline = $this->catalogs->read($runId)?->startupDeadline;
        if (null !== $deadline) {
            $token = $request->options->cancelToken ?? new RunCancellationToken($this->statuses, $runId);
            while (!$token->isCancellationRequested()) {
                $remaining = $deadline - hrtime(true) / 1e9;
                if ($remaining <= 0) {
                    if (isset($this->timedOut[$runId])) {
                        break;
                    }
                    $this->timedOut[$runId] = true;
                    $this->logger->warning('MCP startup timed out; continuing with the tools discovered so far', [
                        'component' => 'mcp', 'event_type' => 'mcp.startup_timeout',
                        'run_id' => $runId, 'session_id' => $runId,
                    ]);
                    break;
                }
                delay(min(0.05, $remaining));
                if (null === $this->catalogs->read($runId)?->startupDeadline) {
                    break;
                }
            }
            if ($token->isCancellationRequested()) {
                return new PlatformInvocationResult(null, stopReason: 'aborted');
            }
        }

        return $this->inner->invoke($request);
    }
}
