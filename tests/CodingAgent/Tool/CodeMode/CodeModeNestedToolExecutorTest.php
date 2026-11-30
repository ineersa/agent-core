<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool\CodeMode;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Domain\Tool\ToolResultText;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeNestedToolExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as ToolboxResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class CodeModeNestedToolExecutorTest extends TestCase
{
    private const array CONTENT = [['type' => 'text', 'text' => 'presentation']];

    public function testProgrammaticValuePreservesNullAndAttachmentShapedData(): void
    {
        foreach ([null, ['attachment_refs' => [['type' => 'image_ref', 'path' => 'opaque-data']]]] as $value) {
            $this->assertSame($value, $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, programmaticResult: [$value]))['structuredContent']);
        }
    }

    public function testStructuredResultIsReturnedAsNativeMap(): void
    {
        foreach ([[], ['value' => [null, false, 42]]] as $map) {
            foreach ([false, true] as $isError) {
                $result = $this->execute(new ToolResult('nested-call', 'fixture', self::CONTENT, ['hint' => 'Try again', 'retryable' => true, 'raw_result' => 'private'], isError: $isError, structuredContent: $map));
                $this->assertSame(['content' => self::CONTENT, 'structuredContent' => $map, 'isError' => $isError, 'details' => ['hint' => 'Try again', 'retryable' => true]], $result);
            }
        }
    }

    public function testNativeArrayIsNotInterpretedAsTypedResult(): void
    {
        $value = ['raw_result' => null, 'isError' => true, 'items' => [1, false]];

        $this->assertSame(['content' => [], 'structuredContent' => $value, 'isError' => false, 'details' => []], $this->execute($value));
    }

    #[DataProvider('rejectedTypedResults')]
    public function testInvalidTypedResultThrowsToolCallException(ToolResult $value, string $message): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage($message);

        $this->execute($value);
    }

    /** @return iterable<string, array{ToolResult, string}> */
    public static function rejectedTypedResults(): iterable
    {
        $identityError = 'Typed tool result identity does not match its invocation.';
        yield 'wrong call id' => [new ToolResult('different-call', 'fixture', self::CONTENT), $identityError];
        yield 'wrong tool name' => [new ToolResult('nested-call', 'different-tool', self::CONTENT), $identityError];
        yield 'empty programmatic slot' => [new ToolResult('nested-call', 'fixture', self::CONTENT, programmaticResult: []), 'Typed tool result has an invalid programmatic value slot.'];
        yield 'wrong programmatic slot key' => [new ToolResult('nested-call', 'fixture', self::CONTENT, programmaticResult: [1 => null]), 'Typed tool result has an invalid programmatic value slot.'];
        yield 'extra programmatic slot value' => [new ToolResult('nested-call', 'fixture', self::CONTENT, programmaticResult: [null, 42]), 'Typed tool result has an invalid programmatic value slot.'];
        yield 'malformed content despite safe programmatic value' => [new ToolResult('nested-call', 'fixture', [['type' => 'text', 'text' => "\xFF"]], programmaticResult: [42]), ToolResultText::FAILURE_MESSAGE];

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
        yield 'opaque programmatic data' => [new ToolResult('nested-call', 'fixture', self::CONTENT, programmaticResult: [$opaque]), ToolResultText::INSPECTION_FAILURE_MESSAGE];
        yield 'opaque details' => [new ToolResult('nested-call', 'fixture', self::CONTENT, ['opaque' => $opaque], programmaticResult: [42]), ToolResultText::INSPECTION_FAILURE_MESSAGE];
    }

    public function testExecutionExceptionPreservesOriginalDiagnostic(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Original handler diagnostic');
        $this->execute(new \RuntimeException('Original handler diagnostic'));
    }

    private function execute(mixed $value): mixed
    {
        $toolbox = $this->createMock(ToolboxInterface::class);
        $toolbox->expects($this->once())->method('execute')->willReturnCallback(
            static fn (ToolCall $call): ToolboxResult => $value instanceof \Throwable
                ? throw ToolExecutionException::executionFailed($call, $value) : new ToolboxResult($call, $value),
        );
        $executor = new CodeModeNestedToolExecutor(
            new StackToolExecutionContextAccessor(),
            new ServiceLocator(['toolbox' => static fn () => $toolbox]),
        );

        return $executor->execute('nested-call', 'fixture', [], null, new NullCancellationToken());
    }
}
