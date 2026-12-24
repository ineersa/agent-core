<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Contract\Hook;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Symfony\AI\Platform\Message\MessageBag;

interface ConvertToLlmHookInterface
{
    /**
     * @param list<AgentMessage> $messages
     * @param string             $modelName Resolved target model identifier for
     *                                      capability-aware hooks (e.g. image gating).
     *                                      Empty string means the model is unknown.
     */
    public function convertToLlm(array $messages, ?CancellationTokenInterface $cancelToken = null, string $modelName = ''): MessageBag;
}
