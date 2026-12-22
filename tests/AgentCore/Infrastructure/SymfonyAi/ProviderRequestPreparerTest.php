<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ResolvedModel;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderRequestPreparedEvent;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\ProviderRequestPreparer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ProviderRequestPreparerTest extends TestCase
{
    public function testRequestPassesThroughWithoutDeclaredFeatures(): void
    {
        $bag = new MessageBag(Message::ofUser('Hi'), new AssistantMessage(new Text('Hello')));
        // Reasoning options alone do not activate the feature.
        $model = new ResolvedModel('some-model', reasoningOptions: ['reasoning_effort' => 'high']);

        $prepared = $this->prepare($model, $bag, ['stream' => true]);

        $this->assertSame('some-model', $prepared['model']);
        $this->assertSame($bag, $prepared['input']);
        $this->assertSame(['stream' => true], $prepared['options']);
        $this->assertSame(['key' => 'value'], $this->prepare($model, ['key' => 'value'])['input']);
    }

    /** @param list<string> $features */
    #[TestWith([['reasoning'], ['stream' => true, 'tool_stream' => 'model', 'thinking' => ['type' => 'enabled', 'clear_thinking' => false]]])]
    #[TestWith([['zai_tool_stream'], ['stream' => true, 'tool_stream' => true]])]
    // The declared order does not matter: reasoning options never replace tool_stream.
    #[TestWith([['zai_tool_stream', 'reasoning'], ['stream' => true, 'tool_stream' => true, 'thinking' => ['type' => 'enabled', 'clear_thinking' => false]]])]
    public function testOptionFeaturesAddOnlyTheirOwnOptions(array $features, array $expected): void
    {
        $model = new ResolvedModel('glm-5.1', compatFeatures: $features, reasoningOptions: [
            'tool_stream' => 'model', 'thinking' => ['type' => 'enabled', 'clear_thinking' => false],
        ]);

        $this->assertSame($expected, $this->prepare($model, new MessageBag(), ['stream' => true])['options']);
    }

    public function testReasoningContentIsAddedOnlyToAssistantMessagesWithoutIt(): void
    {
        $call = new ToolCall('call-1', 'bash', ['command' => 'ls']);
        $plain = new AssistantMessage(new Text('I will run ls'), $call);
        $plain->getMetadata()->add('finish_reason', 'tool_calls');
        $bag = new MessageBag(
            $system = Message::forSystem('You are helpful.'),
            $user = Message::ofUser('Run ls'),
            $thinking = new AssistantMessage(new Thinking('considered', 'signature'), new Text('Already has thinking')),
            $plain,
            $result = new ToolCallMessage($call, new Text('file.txt')),
        );

        $options = ['stream' => true, 'reasoning_effort' => 'high'];
        $prepared = $this->prepare($this->deepseek(), $bag, $options);
        $messages = $prepared['input']->getMessages();

        $this->assertSame($options, $prepared['options']);
        $this->assertCount(5, $messages);
        foreach ([0 => $system, 1 => $user, 2 => $thinking, 4 => $result] as $index => $untouched) {
            $this->assertSame($untouched, $messages[$index]);
        }
        $this->assertInstanceOf(AssistantMessage::class, $messages[3]);
        $this->assertEquals([new Text('I will run ls'), $call, new Thinking('', null)], $messages[3]->getContent());
        $this->assertSame(['finish_reason' => 'tool_calls'], $messages[3]->getMetadata()->all());
        $this->assertFalse($plain->hasThinking(), 'The canonical message is not changed.');
    }

    public function testUnchangedConversationKeepsItsMessageBag(): void
    {
        $bag = new MessageBag(new AssistantMessage(new Thinking('considered'), new Text('Answer')));

        $this->assertSame($bag, $this->prepare($this->deepseek(), $bag)['input']);
        $this->assertSame(['key' => 'value'], $this->prepare($this->deepseek(), ['key' => 'value'])['input']);
    }

    private function deepseek(): ResolvedModel
    {
        return new ResolvedModel('deepseek-v4-pro', compatFeatures: ['requires_reasoning_content_on_assistant']);
    }

    /**
     * @param MessageBag|array<string, mixed> $input
     * @param array<string, mixed>            $options
     *
     * @return array{model: string, input: MessageBag|array<string, mixed>, options: array<string, mixed>}
     */
    private function prepare(ResolvedModel $model, MessageBag|array $input, array $options = []): array
    {
        $events = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ProviderRequestPreparedEvent::class, static function (ProviderRequestPreparedEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $prepared = (new ProviderRequestPreparer($dispatcher))->prepare($model, $input, $options, new ModelInvocationInput('run', 1, 'step'));

        // Observers see exactly what the provider receives.
        $this->assertCount(1, $events);
        $this->assertSame($prepared, ['model' => $events[0]->model, 'input' => $events[0]->input, 'options' => $events[0]->options]);

        return $prepared;
    }
}
