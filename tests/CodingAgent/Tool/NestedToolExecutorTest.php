<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolCallFailure;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionOutcome;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Ineersa\CodingAgent\Tool\NestedToolExecutor;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as ToolboxResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class NestedToolExecutorTest extends TestCase
{
    private const array CONTENT = [['type' => 'text', 'text' => 'presentation']];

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

    public function testAnUnreadableFailureResultKeepsTheOriginalReason(): void
    {
        $result = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \LogicException('Report is not available.');
            }
        };
        $failure = $this->createStub(ToolExecutionExceptionInterface::class);
        $failure->method('getToolCallResult')->willReturn($result);

        $described = ToolCallFailure::describe($failure);

        $this->assertSame(ToolResultText::INSPECTION_FAILURE_MESSAGE.' Report is not available.', $described['error']);
        $this->assertFalse($described['retryable']);
    }

    /**
     * A CLI call gets the value of a successful call: the raw value as the tool returned it
     * (a deferred outcome stays an object its handler refuses), or a successful typed result itself.
     */
    public function testACliCallGetsTheValueOfASuccessfulCall(): void
    {
        $this->assertSame(['a' => 1], $this->execute(['a' => 1]));
        $outcome = new DeferredToolCompletionOutcome('deferred-1');
        $this->assertSame($outcome, $this->execute($outcome));
        // A successful typed result is handed over whole: the CLI prints by where its value came from.
        $result = new ToolResult('nested-call', 'fixture', self::CONTENT, structuredContent: ['items' => [1]]);
        $this->assertSame($result, $this->execute($result));
    }

    /** A failed typed result stays a failure for a CLI call, structured content or not. */
    public function testACliCallOfAFailedResultWithStructuredContentThrows(): void
    {
        $this->expectException(ToolCallException::class);

        $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, isError: true, structuredContent: ['exit' => 1]));
    }

    private function execute(mixed $value, ?array $outputSchema = null): mixed
    {
        $registry = new ToolRegistry();
        $registry->registerTool('fixture', 'Fixture.', new \stdClass(), '', outputJsonSchema: $outputSchema);
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->expects($this->once())->method('execute')->willReturnCallback(
            static fn (ToolCall $call): ToolboxResult => $value instanceof \Throwable
                ? throw ToolExecutionException::executionFailed($call, $value) : new ToolboxResult($call, $value),
        );
        $executor = new NestedToolExecutor(
            new StackToolExecutionContextAccessor(),
            new ServiceLocator(['toolbox' => static fn () => $toolbox, 'registry' => static fn () => $registry]),
        );

        return $executor->execute('nested-call', 'fixture', [], null, new NullCancellationToken());
    }
}
