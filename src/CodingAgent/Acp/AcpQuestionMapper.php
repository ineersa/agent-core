<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\Boolean;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\StringType;
use Ineersa\AcpSdk\Schema\ElicitationSchema;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;
use Ineersa\AgentCore\Domain\Run\HumanInputContinuationKindEnum;
use Ineersa\CodingAgent\Acp\DTO\AcpPendingQuestion;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;

/**
 * Builds the client request for a human input a session waits for, and the answer for the client's response.
 *
 * Tool approvals (tool-call hooks that require approval) ask for one of the option strings of their
 * question and reverse-map the answer by that exact string, so a permission option id is the option
 * string itself. ask_human questions are asked as a form whose single "answer" property carries the
 * boolean, enum or free-text answer. Declined, cancelled and malformed responses answer the literal
 * the runtime treats as a cancellation, and so does an accepted empty string: the controller refuses an
 * empty answer and applies nothing, so the run would wait for its answer for good. The form asks for at
 * least one character, so a client that goes by its schema never sends one.
 */
final class AcpQuestionMapper
{
    public const string CANCELLED_ANSWER = 'Cancelled by user';

    private const string ANSWER_PROPERTY = 'answer';

    /**
     * The request for a human_input.requested event: null when the event carries no question to answer, and
     * a question without request when no ACP request can carry it (a permission question without options, or
     * an answer schema of another type than boolean and string).
     *
     * The client is asked about the session it knows, and the answer goes to the run of the event: the
     * session's own, or that of a subagent. A subagent's question says which subagent asks where the terminal
     * puts its header, unless the question brings one.
     *
     * @param array<string, mixed> $payload
     */
    public function request(RuntimeEvent $event, array $payload, string $sessionId, ?string $subagentName = null): ?AcpPendingQuestion
    {
        $label = null !== $subagentName ? 'Subagent '.$subagentName.' asks' : null;

        $questionId = $payload['question_id'] ?? null;
        $prompt = $payload['prompt'] ?? null;
        if (!\is_string($questionId) || '' === $questionId || !\is_string($prompt) || '' === $prompt) {
            return null;
        }

        if (HumanInputContinuationKindEnum::ToolCall->value === ($payload['continuation_kind'] ?? null)) {
            $options = $this->permissionOptions($payload['schema'] ?? null);
            if ([] === $options) {
                return new AcpPendingQuestion($questionId, null, $event->runId);
            }

            return new AcpPendingQuestion(
                $questionId,
                new RequestPermissionRequest(
                    sessionId: $sessionId,
                    toolCall: new ToolCallUpdate(
                        toolCallId: $this->toolCallId($payload) ?? $questionId,
                        title: null === $label ? $prompt : $label.': '.$prompt,
                    ),
                    options: $options,
                ),
                $event->runId,
            );
        }

        $header = $payload['header'] ?? null;
        $answer = $this->answerProperty($payload['schema'] ?? null, $prompt);
        if (null === $answer) {
            return new AcpPendingQuestion($questionId, null, $event->runId);
        }
        $header = \is_string($header) && '' !== $header ? $header : $label;

        return new AcpPendingQuestion(
            $questionId,
            new Form(
                message: null === $header ? $prompt : $header."\n\n".$prompt,
                requestedSchema: new ElicitationSchema(
                    type: 'object',
                    properties: [self::ANSWER_PROPERTY => $answer],
                    required: [self::ANSWER_PROPERTY],
                ),
                sessionId: $sessionId,
                toolCallId: $this->toolCallId($payload),
            ),
            $event->runId,
        );
    }

    /**
     * The answer for the answer-human command, or the cancellation literal when the client declined,
     * cancelled, or answered with a value the controller refuses: one of the wrong type, or an empty string.
     *
     * @throws \InvalidArgumentException when the response does not answer the request's kind
     */
    public function answer(AcpPendingQuestion $question, RequestPermissionResponse|CreateElicitationResponse $response): mixed
    {
        $request = $question->request;
        if (null === $request) {
            throw new \InvalidArgumentException(\sprintf('Question "%s" has no request to answer.', $question->questionId));
        }

        if ($request instanceof RequestPermissionRequest) {
            if (!$response instanceof RequestPermissionResponse) {
                throw new \InvalidArgumentException(\sprintf('Expected a permission response for question "%s".', $question->questionId));
            }
            $outcome = $response->outcome;
            if (!$outcome instanceof Selected) {
                return self::CANCELLED_ANSWER;
            }
            foreach ($request->options as $option) {
                if ($option->optionId === $outcome->optionId) {
                    return $option->optionId;
                }
            }

            return self::CANCELLED_ANSWER;
        }

        if (!$response instanceof CreateElicitationResponse) {
            throw new \InvalidArgumentException(\sprintf('Expected a form response for question "%s".', $question->questionId));
        }

        if ($response instanceof CreateElicitationResponse\Accept) {
            // What the content holds decides, not whether it is null: the SDK keeps a null the client wrote apart
            // from an omitted member, and neither carries an answer.
            $content = $response->content ?? [];
            $value = \is_array($content) ? ($content[self::ANSWER_PROPERTY] ?? null) : null;
            $property = $request->requestedSchema->properties[self::ANSWER_PROPERTY] ?? null;
            if ($property instanceof Boolean && \is_bool($value)) {
                return $value;
            }
            if ($property instanceof StringType && \is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return self::CANCELLED_ANSWER;
    }

    /**
     * The ACP option kinds of a tool approval, from the wording of its option strings.
     *
     * @return list<PermissionOption>
     */
    private function permissionOptions(mixed $schema): array
    {
        $values = \is_array($schema) ? ($schema['enum'] ?? null) : null;
        if (!\is_array($values)) {
            return [];
        }

        $options = [];
        foreach ($values as $value) {
            if (!\is_string($value) || '' === $value) {
                continue;
            }
            $wording = strtolower($value);
            $kind = match (true) {
                str_contains($wording, 'always') => PermissionOptionKind::AllowAlways,
                str_contains($wording, 'never') => PermissionOptionKind::RejectAlways,
                str_contains($wording, 'deny'), str_contains($wording, 'reject'), str_contains($wording, 'block') => PermissionOptionKind::RejectOnce,
                str_contains($wording, 'allow') => PermissionOptionKind::AllowOnce,
                default => PermissionOptionKind::AllowOnce,
            };
            $options[] = new PermissionOption(optionId: $value, name: $value, kind: $kind);
        }

        return $options;
    }

    /**
     * The tool call a question is about: the approved call of an approval, or the ask_human call that asks.
     *
     * @param array<string, mixed> $payload
     */
    private function toolCallId(array $payload): ?string
    {
        $toolCallId = $payload['tool_call_id'] ?? null;

        return \is_string($toolCallId) && '' !== $toolCallId ? $toolCallId : null;
    }

    /**
     * The single form property of an ask_human question: its schema is a boolean for a confirmation,
     * a string enum for a choice and a free string otherwise. Null when the schema is of another type.
     */
    private function answerProperty(mixed $schema, string $prompt): Boolean|StringType|null
    {
        $type = \is_array($schema) ? ($schema['type'] ?? null) : null;

        return match ($type) {
            'boolean' => new Boolean(title: $prompt),
            'string' => $this->stringProperty($schema, $prompt),
            default => null,
        };
    }

    /** @param array<string, mixed> $schema */
    private function stringProperty(array $schema, string $prompt): StringType
    {
        $enum = $schema['enum'] ?? null;
        if (\is_array($enum)) {
            $choices = array_values(array_filter($enum, static fn (mixed $value): bool => \is_string($value)));

            return [] === $choices ? new StringType(title: $prompt, minLength: 1) : new StringType(title: $prompt, minLength: 1, enum: $choices);
        }

        return new StringType(title: $prompt, minLength: 1);
    }
}
