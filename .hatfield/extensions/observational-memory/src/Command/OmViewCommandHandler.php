<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Command;

use Ineersa\Hatfield\ExtensionApi\Command\CommandContextInterface;
use Ineersa\Hatfield\ExtensionApi\Command\ExtensionCommandHandlerInterface;
use Ineersa\HatfieldExt\ObservationalMemory\Query\OmQueryService;
use Ineersa\HatfieldExt\ObservationalMemory\Query\OmSessionContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class OmViewCommandHandler implements ExtensionCommandHandlerInterface
{
    public function __construct(
        private readonly OmQueryService $query,
        private readonly OmSessionContext $sessionContext,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function handle(string $args, CommandContextInterface $context): void
    {
        $runId = null;
        try {
            $runId = $this->sessionContext->requireSessionId();
            // Host adapter maps info/success notify to native markdown transcript style.
            $context->notify($this->query->formatView($runId), 'info');
        } catch (\Throwable $error) {
            // The raw exception text goes to the log, not to the transcript.
            // Capture run_id before try so a throwing lazy getSessionId() cannot rethrow in catch.
            $this->logger->error('om.command.view_failed', [
                'component' => 'observational_memory',
                'event_type' => 'om.command.view_failed',
                'run_id' => $runId,
                'exception_class' => $error::class,
                'error' => $error->getMessage(),
            ]);
            $context->notify('OM view unavailable.', 'error');
        }
    }
}
