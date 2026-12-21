<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Contract;

use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;

/**
 * Transient sink for runtime events produced during LLM streaming.
 *
 * Consumer workers write the events as JSONL to stdout, which the
 * controller reads and forwards to its front-end.
 *
 * Events emitted through this sink are EPHEMERAL by default. They
 * are not persisted to canonical AgentCore event stores unless a
 * downstream consumer (e.g., RuntimeEventPoller) chooses to do so.
 */
interface RuntimeEventSinkInterface
{
    public function emit(RuntimeEvent $event): void;
}
