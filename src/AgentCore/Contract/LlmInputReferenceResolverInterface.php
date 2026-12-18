<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract;

use Ineersa\AgentCore\Contract\Exception\LlmInputReferenceRefusedException;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;

/** Rebuilds the exact prepared input of a bound reference from canonical history. */
interface LlmInputReferenceResolverInterface
{
    /**
     * Returns the input only after its digest matched the reference.
     *
     * @throws LlmInputReferenceRefusedException when the input cannot be rebuilt; other exceptions are transient
     */
    public function resolve(ExecuteLlmStepReference $reference): ExecuteLlmStep;
}
