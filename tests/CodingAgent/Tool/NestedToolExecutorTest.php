<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolCallFailure;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeValueCodec;
use Ineersa\CodingAgent\Tool\NestedToolExecutor;
use Ineersa\CodingAgent\Tool\ToolDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as ToolboxResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class NestedToolExecutorTest extends TestCase
{
    private const array CONTENT = [['type' => 'text', 'text' => 'presentation']];

    #[DataProvider('structuredValues')]
    public function testStructuredValueIsReturnedWhateverItsJsonShape(mixed $value): void
    {
        foreach ([false, true] as $isError) {
            $this->assertSame($value, $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, isError: $isError, structuredContent: $value)));
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function structuredValues(): iterable
    {
        yield 'empty map' => [[]];
        yield 'map' => [['value' => [null, false, 42]]];
        yield 'list' => [[1, 'two', ['three' => 3.0]]];
        yield 'scalar' => [42];
        yield 'string' => ['text-shaped value'];
        yield 'attachment-shaped data' => [['attachment_refs' => [['type' => 'image_ref', 'path' => 'opaque-data']]]];
    }

    public function testMcpErrorReturnsCompleteEnvelopeAsEncodableScriptData(): void
    {
        $raw = ['content' => [['type' => 'text', 'text' => 'Not found']], 'isError' => true, 'structuredContent' => (object) ['reason' => 'missing', 'empty' => new \stdClass()], '_meta' => ['not returned']];
        $context = new ToolContext('run', 1, 'nested-call', 'fixture', new NullCancellationToken(), null);
        $mapped = McpResultMapperFixture::create($this->createStub(ToolPayloadStoreInterface::class))->map($raw, $context);
        $value = $this->execute($mapped);

        $this->assertSame(['content' => $raw['content'], 'isError' => true, 'structuredContent' => ['reason' => 'missing', 'empty' => []]], CodeModeValueCodec::assertEncodable($value, 'Nested tool result'));
    }

    public function testNullStructuredValueIsReturnedForToolWithOutputSchema(): void
    {
        $this->assertNull($this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT), outputSchema: []));
    }

    public function testToolWithoutOutputSchemaOrStructuredValueReturnsItsText(): void
    {
        $content = [['type' => 'text', 'text' => 'first'], ['type' => 'image_ref', 'path' => 'ignored'], ['type' => 'text', 'text' => 'second']];

        $this->assertSame("first\nsecond", $this->execute(new ToolResult('nested-call', 'fixture', $content, ['raw_result' => null])));
        $this->assertSame('', $this->execute(new ToolResult('nested-call', 'fixture', [])));
    }

    public function testNativeArrayIsNotInterpretedAsTypedResult(): void
    {
        $value = ['raw_result' => null, 'isError' => true, 'items' => [1, false]];

        $this->assertSame($value, $this->execute($value));
    }

    #[DataProvider('rejectedTypedResults')]
    public function testInvalidTypedResultThrowsToolCallException(ToolResult $value, string $message): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage($message);

        $this->execute($value);
    }

    public function testDeclaredOutputSchemaDoesNotTurnAFailureIntoNull(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('presentation');

        $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, isError: true), ['type' => 'object']);
    }

    /** @return iterable<string, array{ToolResult, string}> */
    public static function rejectedTypedResults(): iterable
    {
        $identityError = 'Typed tool result identity does not match its invocation.';
        yield 'wrong call id' => [new ToolResult('different-call', 'fixture', self::CONTENT), $identityError];
        yield 'wrong tool name' => [new ToolResult('nested-call', 'different-tool', self::CONTENT), $identityError];
        yield 'reported error without structured value' => [new ToolResult('nested-call', 'fixture', self::CONTENT, isError: true), 'presentation'];
        yield 'no diagnostic' => [new ToolResult('nested-call', 'fixture', [], isError: true), 'Nested tool returned an error.'];
        yield 'malformed content despite safe structured value' => [new ToolResult('nested-call', 'fixture', [['type' => 'text', 'text' => "\xFF"]], structuredContent: 42), ToolResultText::FAILURE_MESSAGE];
        yield 'malformed structured value' => [new ToolResult('nested-call', 'fixture', self::CONTENT, structuredContent: ["\xFF"]), ToolResultText::FAILURE_MESSAGE];

        $opaque = new class implements \JsonSerializable, \Stringable {
            public function jsonSerialize(): never
            {
                throw new \LogicException('Opaque tool data must not be serialized.');
            }

            public function __toString(): string
            {
                throw new \LogicException('Opaque tool data must not be stringified.');
            }
        };
        yield 'opaque structured data' => [new ToolResult('nested-call', 'fixture', self::CONTENT, structuredContent: [$opaque]), ToolResultText::INSPECTION_FAILURE_MESSAGE];
        yield 'opaque details' => [new ToolResult('nested-call', 'fixture', self::CONTENT, ['opaque' => $opaque], structuredContent: 42), ToolResultText::INSPECTION_FAILURE_MESSAGE];
    }

    public function testExecutionExceptionReachesTheReplyAsADirectCallFailure(): void
    {
        try {
            $this->execute(new \RuntimeException('Original handler diagnostic'));
            $this->fail('Expected the execution failure.');
        } catch (ToolExecutionException $exception) {
            $this->assertSame(
                ['error' => 'Original handler diagnostic', 'hint' => null, 'retryable' => null, 'error_type' => ToolExecutionException::class],
                ToolCallFailure::describe($exception),
            );
        }
    }

    /**
     * A CLI call gets the value a script gets when the call succeeded: the raw value as the tool returned it
     * (a deferred outcome stays an object its handler refuses), or a typed result's structured content.
     */
    public function testACliCallGetsTheValueOfASuccessfulCall(): void
    {
        $this->assertSame(['a' => 1], $this->execute(['a' => 1], programmatic: false));
        $outcome = new DeferredToolCompletionOutcome('deferred-1');
        $this->assertSame($outcome, $this->execute($outcome, programmatic: false));
        $this->assertSame(['items' => [1]], $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, structuredContent: ['items' => [1]]), programmatic: false));
        $this->assertSame("first\nsecond", $this->execute(new ToolResult('nested-call', 'fixture', [['type' => 'text', 'text' => 'first'], ['type' => 'text', 'text' => 'second']]), programmatic: false));
    }

    /** A failed typed result stays a failure for a CLI call, structured content or not. */
    public function testACliCallOfAFailedResultWithStructuredContentThrows(): void
    {
        $this->expectException(ToolCallException::class);

        $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, isError: true, structuredContent: ['exit' => 1]), programmatic: false);
    }

    private function execute(mixed $value, ?array $outputSchema = null, bool $programmatic = true): mixed
    {
        $registry = $this->createStub(ToolRegistryInterface::class);
        $registry->method('toolDefinition')->willReturn(new ToolDefinitionDTO('fixture', 'Fixture.', new \stdClass(), outputJsonSchema: $outputSchema));
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->expects($this->once())->method('execute')->willReturnCallback(
            static fn (ToolCall $call): ToolboxResult => $value instanceof \Throwable
                ? throw ToolExecutionException::executionFailed($call, $value) : new ToolboxResult($call, $value),
        );
        $executor = new NestedToolExecutor(
            new StackToolExecutionContextAccessor(),
            new ServiceLocator(['toolbox' => static fn () => $toolbox, 'registry' => static fn () => $registry]),
        );

        return $executor->execute('nested-call', 'fixture', [], null, new NullCancellationToken(), $programmatic);
    }
}
