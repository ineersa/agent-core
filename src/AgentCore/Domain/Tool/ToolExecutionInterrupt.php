<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Domain\Tool;

/**
 * Typed toolbox outcome: the call ends by asking the user the question in {@see self::$payload}.
 *
 * Only this type makes a result a question; an array a tool returns bare is data, whatever keys it holds. The
 * executor unwraps it and stores the plain payload, so the wrapper itself never reaches storage.
 */
final readonly class ToolExecutionInterrupt
{
    /**
     * @param array<string, mixed> $payload the question, with `kind` set to `interrupt`
     */
    public function __construct(
        public array $payload,
    ) {
    }
}
