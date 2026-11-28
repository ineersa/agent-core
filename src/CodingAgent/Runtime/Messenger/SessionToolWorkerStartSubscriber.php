<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\Hatfield\ExtensionApi\Lifecycle\AfterSessionStartHookContextDTO;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

#[AsEventListener(event: WorkerStartedEvent::class)]
final readonly class SessionToolWorkerStartSubscriber
{
    public function __construct(
        private ExtensionHookRegistry $hooks,
        private LoggerInterface $logger,
        #[Autowire('%env(HATFIELD_SESSION_ID)%')] private string $sessionId,
    ) {
    }

    public function __invoke(WorkerStartedEvent $event): void
    {
        // The controller owns one tool worker (slot zero). Other workers and
        // child activities must not start a second owner integration.
        if ('' === $this->sessionId || 'tool-0' !== getenv('HATFIELD_CODE_MODE_REPLY_SLOT')
            || !\in_array('tool', $event->getWorker()->getMetadata()->getTransportNames(), true)) {
            return;
        }
        $context = new AfterSessionStartHookContextDTO($this->sessionId);
        foreach ($this->hooks->sessionToolWorkerStartHooks() as $hook) {
            try {
                $hook->onSessionToolWorkerStart($context);
            } catch (\Throwable $exception) {
                $this->logger->warning('extension.session_tool_worker_start_failed', ['run_id' => $this->sessionId, 'session_id' => $this->sessionId, 'component' => 'extension', 'event_type' => 'session_tool_worker_start_failed', 'exception' => $exception]);
            }
        }
    }
}
