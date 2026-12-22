<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ResolvedModel;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Finishes Hatfield request preparation before the Symfony AI provider boundary.
 *
 * CodingAgent resolves the compat features and the reasoning options from its
 * model catalog; this class only applies them.
 */
final readonly class ProviderRequestPreparer
{
    /** Merges the pre-computed reasoning options into the request options. */
    public const string REASONING_FEATURE = 'reasoning';
    /** The provider rejects assistant messages without reasoning content (DeepSeek). */
    public const string REASONING_CONTENT_FEATURE = 'requires_reasoning_content_on_assistant';
    /** z.ai models that support streaming tool-call deltas. */
    public const string ZAI_TOOL_STREAM_FEATURE = 'zai_tool_stream';

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @param MessageBag|array<string, mixed> $input
     * @param array<string, mixed>            $options provider-facing options only
     *
     * @return array{model: string, input: MessageBag|array<string, mixed>, options: array<string, mixed>}
     */
    public function prepare(
        ResolvedModel $resolvedModel,
        MessageBag|array $input,
        array $options,
        ModelInvocationInput $invocationInput,
    ): array {
        $features = $resolvedModel->compatFeatures;

        if (\in_array(self::REASONING_FEATURE, $features, true)) {
            $options = array_merge($options, $resolvedModel->reasoningOptions);
        }
        if ($input instanceof MessageBag && \in_array(self::REASONING_CONTENT_FEATURE, $features, true)) {
            $input = $this->withReasoningContent($input);
        }
        if (\in_array(self::ZAI_TOOL_STREAM_FEATURE, $features, true)) {
            $options['tool_stream'] = true;
        }

        $this->eventDispatcher->dispatch(new ProviderRequestPreparedEvent(
            $invocationInput,
            $resolvedModel,
            $resolvedModel->model,
            $input,
            $options,
        ));

        return [
            'model' => $resolvedModel->model,
            'input' => $input,
            'options' => $options,
        ];
    }

    /** Adds an empty thinking block to every assistant message that has none. */
    private function withReasoningContent(MessageBag $bag): MessageBag
    {
        $modified = false;
        $messages = [];

        foreach ($bag->getMessages() as $message) {
            if ($message instanceof AssistantMessage && !$message->hasThinking()) {
                $replacement = new AssistantMessage(...[...$message->getContent(), new Thinking('', null)]);

                // Preserve metadata from the original message.
                foreach ($message->getMetadata()->all() as $key => $value) {
                    $replacement->getMetadata()->add($key, $value);
                }

                $message = $replacement;
                $modified = true;
            }

            $messages[] = $message;
        }

        return $modified ? new MessageBag(...$messages) : $bag;
    }
}
