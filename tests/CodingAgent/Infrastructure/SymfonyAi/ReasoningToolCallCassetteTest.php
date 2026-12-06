<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Infrastructure\SymfonyAi;

use Ineersa\AgentCore\Domain\Message\AgentMessageNormalizer;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\AssistantStreamMessageBuilder;
use Ineersa\CodingAgent\Config\Ai\AiConfig;
use Ineersa\CodingAgent\Config\Ai\HatfieldModelCatalog;
use Ineersa\CodingAgent\Config\AppConfig;
use Ineersa\CodingAgent\Config\LoggingConfig;
use Ineersa\CodingAgent\Config\TuiConfig;
use Ineersa\CodingAgent\Infrastructure\SymfonyAi\SymfonyAiProviderFactory;
use Ineersa\CodingAgent\Tests\Support\ExtensionAgentCassetteConnection;
use Ineersa\CodingAgent\Tests\Support\ProviderCassetteHttpClientFactory;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\Factory as GenericProviderFactory;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Test\Replay\CassetteHttpClient;
use Symfony\AI\Platform\Test\Replay\HttpCassette;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Replays a recorded llama_cpp/flash stream whose reasoning is followed by a tool call and no
 * visible text: the shape that stored the reasoning twice in assistant messages.
 */
final class ReasoningToolCallCassetteTest extends TestCase
{
    private const string SCENARIO = 'reasoning-tool-call';
    private const string PROMPT = 'Call the echo tool exactly once with text "cassette-ping". Do not reply with plain text.';

    public function testReasoningBeforeAToolCallIsStoredOnce(): void
    {
        $scenario = ExtensionAgentCassetteConnection::scenarioProviderForEnvironment();
        $factory = new SymfonyAiProviderFactory(
            new AppConfig(
                tui: new TuiConfig(theme: 'cyberpunk'),
                logging: new LoggingConfig(),
                catalog: new HatfieldModelCatalog(AiConfig::fromArray(['providers' => ['llama_cpp' => $scenario]])),
            ),
            $this->createStub(EventDispatcherInterface::class),
            httpClient: $this->projectHttpClient($scenario),
        );
        $result = $factory->createProvider('llama_cpp', 60)->invoke('flash', self::input(), self::options())->getResult();
        $this->assertInstanceOf(StreamResult::class, $result);

        // Capture mode has just written the cassette; replay reads the promoted one.
        $recorded = $this->recordedStream();
        $builder = new AssistantStreamMessageBuilder();
        /** @var list<string> $kinds */
        $kinds = [];
        foreach ($result->getContent() as $delta) {
            if (!$delta instanceof DeltaInterface) {
                continue;
            }
            $builder->accumulate($delta);
            $kinds = self::withKind($kinds, $delta);
        }
        $message = $builder->getAssistantMessage();
        $this->assertInstanceOf(AssistantMessage::class, $message);
        $content = $message->getContent();

        $this->assertCount(2, $content, 'The reasoning is stored once, before the tool call.');
        $this->assertInstanceOf(Thinking::class, $content[0]);
        $this->assertInstanceOf(ToolCall::class, $content[1]);
        $this->assertSame($recorded['reasoning'], $content[0]->getContent());
        $this->assertSame($recorded['toolCall']['name'], $content[1]->getName());
        $this->assertSame($recorded['toolCall']['arguments'], $content[1]->getArguments());

        // The payload LlmStepResultHandler stores as llm_step_completed.payload.assistant_message.
        $payload = (new AgentMessageNormalizer())->assistantMessagePayload($message);
        $this->assertSame(['thinking' => $recorded['reasoning']], $payload['details'] ?? null);
        $this->assertSame(1, \count(array_filter($payload['content'], static fn (array $part): bool => 'thinking' === $part['type'])));

        // The cause: the reasoning segment completes before the tool-call deltas, so the listener
        // cannot have closed it when ToolCallStart arrives and reopen it for a late ThinkingComplete.
        $this->assertSame(['ThinkingDelta', 'ThinkingComplete', 'ToolCallStart', 'ToolCallComplete'], $kinds);
    }

    /**
     * Characterizes an upstream defect in symfony/ai-generic-platform v1.0.0-BETA1 (see composer.lock).
     * CompletionsConversionTrait::convertStream() completes pending reasoning only on a content delta
     * and otherwise after the loop, so for reasoning followed by a tool call it emits ThinkingComplete
     * after ToolCallStart and ToolCallComplete. AssistantMessageStreamListener closes the open thinking
     * part on ToolCallStart, so the late ThinkingComplete opens a second part that repeats the reasoning.
     * DurableResultConverter completes the reasoning before the tool-call deltas, which is why the
     * project path stores it once. A failure after a Symfony AI upgrade means upstream changed:
     * re-check whether the override's reasoning handling is still needed.
     */
    public function testUpstreamConverterRepeatsReasoningAfterAToolCall(): void
    {
        $recorded = $this->recordedStream();
        // The unmodified vendor factory: its own result converter and message stream listener.
        $provider = GenericProviderFactory::createProvider(
            baseUrl: ExtensionAgentCassetteConnection::REPLAY_BASE_URL,
            apiKey: 'cassette',
            httpClient: ProviderCassetteHttpClientFactory::offline(self::SCENARIO),
            supportsEmbeddings: false,
            completionsPath: '/chat/completions',
        );
        $result = $provider->invoke('flash', self::input(), self::options())->getResult();
        $this->assertInstanceOf(StreamResult::class, $result);

        /** @var list<string> $kinds */
        $kinds = [];
        foreach ($result->getContent() as $delta) {
            if ($delta instanceof DeltaInterface) {
                $kinds = self::withKind($kinds, $delta);
            }
        }

        $content = $result->getAssistantMessage()->getContent();

        $this->assertCount(3, $content);
        $this->assertInstanceOf(Thinking::class, $content[0]);
        $this->assertInstanceOf(ToolCall::class, $content[1]);
        $this->assertInstanceOf(Thinking::class, $content[2]);
        $this->assertSame($recorded['reasoning'], $content[0]->getContent());
        $this->assertSame($recorded['reasoning'], $content[2]->getContent());

        // The cause: ThinkingComplete only arrives after the tool call is complete.
        $this->assertSame(['ThinkingDelta', 'ToolCallStart', 'ToolCallComplete', 'ThinkingComplete'], $kinds);
    }

    /**
     * Replay by default. While `castor llm:cassette:record --reasoning` exports a private capture
     * directory, the project path makes the scenario's single live call and records it.
     *
     * @param array<string, mixed> $scenario
     */
    private function projectHttpClient(array $scenario): CassetteHttpClient
    {
        $capture = getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        if (false === $capture || '' === $capture) {
            return ProviderCassetteHttpClientFactory::offline(self::SCENARIO);
        }

        return new CassetteHttpClient(
            new HttpCassette($capture.'/'.self::SCENARIO.'.json', [$scenario['base_url'] => ExtensionAgentCassetteConnection::REPLAY_BASE_URL]),
            HttpClient::create(),
            record: true,
        );
    }

    /**
     * The recorded stream is the oracle: the stored reasoning must equal every reasoning delta, once.
     * It also pins the scenario: reasoning, then one tool call, and no visible text around either.
     *
     * @return array{reasoning: string, toolCall: array{name: string, arguments: array<string, mixed>}}
     */
    private function recordedStream(): array
    {
        $capture = getenv('HATFIELD_PRIVATE_CASSETTE_DIR');
        $path = false !== $capture && '' !== $capture
            ? $capture.'/'.self::SCENARIO.'.json'
            : \dirname(__DIR__, 2).'/Fixtures/cassettes/'.self::SCENARIO.'.json';
        $cassette = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $cassette['interactions'], 'The scenario is one provider request.');
        $this->assertSame(200, $cassette['interactions'][0]['response']['status']);

        $reasoning = '';
        $toolCalls = [];
        foreach (explode("\n", $cassette['interactions'][0]['response']['body']) as $line) {
            if (!str_starts_with($line, 'data:')) {
                continue;
            }
            $data = trim(substr($line, 5));
            if ('[DONE]' === $data) {
                continue;
            }
            $choice = json_decode($data, true, flags: \JSON_THROW_ON_ERROR)['choices'][0] ?? null;
            if (null === $choice) {
                continue;
            }

            $delta = $choice['delta'] ?? [];
            $this->assertSame('', $delta['content'] ?? '', 'Visible text would complete the reasoning before the tool call and hide the defect.');
            $reasoningDelta = $delta['reasoning_content'] ?? $delta['reasoning'] ?? null;
            if (null !== $reasoningDelta && '' !== $reasoningDelta) {
                $this->assertSame([], $toolCalls, 'The reasoning must precede the tool call.');
                $reasoning .= $reasoningDelta;
            }
            foreach ($delta['tool_calls'] ?? [] as $toolCall) {
                $index = $toolCall['index'] ?? 0;
                $toolCalls[$index] ??= ['name' => '', 'arguments' => ''];
                $toolCalls[$index]['name'] .= $toolCall['function']['name'] ?? '';
                $toolCalls[$index]['arguments'] .= $toolCall['function']['arguments'] ?? '';
            }
            if (null !== ($choice['finish_reason'] ?? null)) {
                $this->assertSame('tool_calls', $choice['finish_reason'], 'The scenario ends in the tool call.');
            }
        }

        $this->assertNotSame('', $reasoning, 'The model must reason before the tool call.');
        $this->assertCount(1, $toolCalls);
        $this->assertSame('echo', $toolCalls[0]['name']);
        $arguments = json_decode($toolCalls[0]['arguments'], true, flags: \JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('text', $arguments);

        return [
            'reasoning' => $reasoning,
            'toolCall' => ['name' => $toolCalls[0]['name'], 'arguments' => $arguments],
        ];
    }

    private static function input(): MessageBag
    {
        return new MessageBag(Message::ofUser(self::PROMPT));
    }

    /** @return array<string, mixed> */
    private static function options(): array
    {
        return [
            'stream' => true,
            'reasoning_effort' => 'low',
            'tools' => [new Tool(
                reference: new ExecutionReference(self::class),
                name: 'echo',
                description: 'Returns the given text unchanged.',
                parameters: [
                    'type' => 'object',
                    'properties' => ['text' => ['type' => 'string', 'description' => 'Text to return.']],
                    'required' => ['text'],
                    'additionalProperties' => false,
                ],
            )],
        ];
    }

    /**
     * The delta kinds that order the stored parts, by short class name. Argument deltas stay inside
     * their tool call and usage or metadata deltas are merged into the result, so none moves a part.
     * Consecutive repeats collapse, as one reasoning segment arrives as many deltas.
     *
     * @param list<string> $kinds
     *
     * @return list<string>
     */
    private static function withKind(array $kinds, DeltaInterface $delta): array
    {
        $kind = substr($delta::class, (int) strrpos($delta::class, '\\') + 1);
        if (!\in_array($kind, ['ThinkingDelta', 'ThinkingComplete', 'ToolCallStart', 'ToolCallComplete'], true) || end($kinds) === $kind) {
            return $kinds;
        }

        return [...$kinds, $kind];
    }
}
