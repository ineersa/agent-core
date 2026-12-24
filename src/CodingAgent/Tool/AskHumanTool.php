<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Domain\Tool\ToolExecutionInterrupt;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\CodingAgent\Tool\AskHuman\AskHumanArgumentsDTO;
use Ineersa\CodingAgent\Tool\AskHuman\AskHumanPayloadFactory;
use Symfony\AI\Agent\Toolbox\Attribute\MapToolArguments;

/**
 * Model-visible ask_human tool — returns an interrupt payload immediately
 * so the AgentCore pipeline pauses the run and waits for human input.
 *
 * Implements HatfieldToolProviderInterface for automatic registration
 * as a permanent tool and the Symfony AI native tool contract (typed DTO arguments).
 *
 * This is a thin non-blocking tool. It does NOT wait for user input;
 * AgentCore's existing WaitingHuman / HumanResponse flow owns pausing
 * and resuming the run. The TUI question overlay is managed by the
 * QuestionCoordinator and TickPollListener downstream.
 *
 * ## Key design
 *
 * - Returns the wrapped `kind=interrupt` payload immediately; no oneshot/blocking path.
 * - Arguments are resolved/validated natively by Symfony AI (DTO + Symfony
 *   Validator); AskHumanPayloadFactory only builds the interrupt payload.
 * - Always generates stable output `question_id` from question/kind/choices/header hash.
 * - Normalizes bare string choices to structured `{label, description}` objects.
 * - Preserves UI metadata: header, kind, choices.
 * - AgentCore does NOT have a defensive fallback for ask_human — it executes
 *   through the normal toolbox path where the handler runs and returns its
 *   interrupt result. AgentCore recognizes the typed ToolExecutionInterrupt,
 *   not the tool or the keys of its payload, and stores the plain payload.
 */
final class AskHumanTool implements HatfieldToolProviderInterface
{
    public const string NAME = 'ask_human';

    public const string DESCRIPTION = 'Request user input and suspend the run until an answer. Default: free text. Cancellation returns "Cancelled by user".';

    public function __construct(
        private readonly AskHumanPayloadFactory $payloadFactory,
    ) {
    }

    /**
     * Execute the ask_human tool.
     *
     * Returns an interrupt payload immediately. The run is paused by
     * AgentCore's existing WaitingHuman / HumanResponse flow.
     */
    public function __invoke(
        #[MapToolArguments]
        AskHumanArgumentsDTO $arguments,
    ): ToolExecutionInterrupt {
        return new ToolExecutionInterrupt($this->payloadFactory->createPayload($arguments));
    }

    /**
     * Tool-definition metadata for automatic registry registration.
     */
    public function definition(): ToolDefinitionDTO
    {
        return new ToolDefinitionDTO(
            name: self::NAME,
            description: self::DESCRIPTION,
            handler: $this,
            promptLine: 'ask_human question [kind] [choices] — ask the user for input, confirmation, a choice, or approval',
            executionMode: ToolExecutionMode::Interrupt,
        );
    }
}
