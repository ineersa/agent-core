<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Mcp\Client\McpClientInterruptedException;
use Ineersa\CodingAgent\Mcp\Client\McpClientInvocationException;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Mcp\Client\Exception\RequestException;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpToolInvokerTest extends TestCase
{
    public function testServerErrorReturnsItsCompleteResultWithoutSuccessSchemaValidation(): void
    {
        $raw = CallToolResult::fromArray([
            'content' => [['type' => 'text', 'text' => 'Original server diagnostic', 'annotations' => ['priority' => 0.5]]],
            'isError' => true,
            'structuredContent' => null,
            '_meta' => ['server.example/trace' => 'example'],
        ]);
        $manager = $this->createStub(McpConnectionManagerInterface::class);
        $manager->method('callTool')->willReturn($raw);
        $accessor = new StackToolExecutionContextAccessor();
        $invoker = new McpToolInvoker($manager, $accessor, new TestLogger());

        $result = $accessor->with(
            new ToolContext('run', 1, 'call', 'fixture_tool', new NullCancellationToken(), null),
            static fn () => $invoker->invoke('fixture', 'tool', []),
        );

        $this->assertSame($raw, $result);
    }

    public function testStructuredNullKeepsOriginalPresentationAndInvocationIdentity(): void
    {
        $manager = $this->createStub(McpConnectionManagerInterface::class);
        $raw = CallToolResult::fromArray(['content' => [['type' => 'text', 'text' => 'original presentation']], 'structuredContent' => null]);
        $manager->method('callTool')->willReturn($raw);
        $accessor = new StackToolExecutionContextAccessor();
        $invoker = new McpToolInvoker($manager, $accessor, new TestLogger());
        $result = $accessor->with(
            new ToolContext('run', 1, 'call', 'fixture_tool', new NullCancellationToken(), null),
            static fn () => $invoker->invoke('fixture', 'tool', []),
        );

        $this->assertSame($raw, $result);
        $this->assertTrue($result->hasStructuredContent());
    }

    public function testInvokePropagatesTokenBudgetAndMapsInterruption(): void
    {
        $token = new class implements CancellationTokenInterface {
            public function isCancellationRequested(): bool
            {
                return false;
            }
        };
        $manager = new class implements McpConnectionManagerInterface {
            public ?string $runId = null;
            public ?string $serverName = null;
            public ?string $toolName = null;
            /** @var array<string, mixed> */
            public array $arguments = [];
            public mixed $cancellationToken = null;
            public ?int $timeoutSeconds = null;

            public function discover(string $runId, ?callable $onServerDiscovered = null): array
            {
                return [];
            }

            public function disconnectAll(string $runId): void
            {
            }

            public function callTool(string $runId, string $serverName, string $toolName, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): CallToolResult
            {
                $this->runId = $runId;
                $this->serverName = $serverName;
                $this->toolName = $toolName;
                $this->arguments = $arguments;
                $this->cancellationToken = $cancellationToken;
                $this->timeoutSeconds = $timeoutSeconds;

                throw new McpClientInterruptedException('The client cancelled the request.');
            }
        };

        $accessor = new StackToolExecutionContextAccessor();
        $invoker = new McpToolInvoker($manager, $accessor, new TestLogger());

        try {
            $accessor->with(
                new ToolContext('run-cancel', 1, 'tc-1', 'fixture_slow', $token, 7),
                static fn () => $invoker->invoke('fixture', 'slow', ['value' => 1]),
            );
            $this->fail('Interrupted MCP calls must become non-retryable ToolCallException.');
        } catch (ToolCallException $e) {
            $this->assertSame('The client cancelled the request.', $e->getMessage());
            $this->assertFalse($e->retryable());
            $this->assertSame('The MCP tool call was cancelled or timed out.', $e->hint());
            $this->assertInstanceOf(McpClientInterruptedException::class, $e->getPrevious());
        }

        $this->assertSame('run-cancel', $manager->runId);
        $this->assertSame('fixture', $manager->serverName);
        $this->assertSame('slow', $manager->toolName);
        $this->assertSame(['value' => 1], $manager->arguments);
        $this->assertSame($token, $manager->cancellationToken);
        $this->assertSame(7, $manager->timeoutSeconds);
    }

    #[DataProvider('remoteRequestErrors')]
    public function testRemoteRequestErrorRemainsRetryable(string $message): void
    {
        $error = RequestException::fromError(Error::forInvalidRequest($message, 1));
        $manager = $this->createStub(McpConnectionManagerInterface::class);
        $manager->method('callTool')->willThrowException($error);
        $this->assertActionableFailure($manager, 'tool.invoke_failed', RequestException::class.': '.$message, $error, retryable: true);
    }

    public static function remoteRequestErrors(): iterable
    {
        yield 'established HTTP 503 represented as an SDK request error' => ['Server answered with HTTP 503 Service Unavailable.'];
        yield 'remote JSON-RPC invalid request' => ['Invalid request.'];
    }

    public function testRequestExceptionDoesNotMakeWrappedProgrammingErrorRetryable(): void
    {
        $wrapped = new RequestException('Request wrapper', previous: new \TypeError('Invalid reply type'));
        $manager = $this->createStub(McpConnectionManagerInterface::class);
        $manager->method('callTool')->willThrowException($wrapped);
        $this->assertActionableFailure($manager, 'tool.invoke_failed', 'TypeError: Invalid reply type', $wrapped);
    }

    public function testInvocationPreservesProgrammingErrorWrappedByConnectionLayer(): void
    {
        $source = new \TypeError('Invalid reply type');
        $wrapped = new McpClientInvocationException('Connection wrapper', previous: $source);
        $manager = $this->createStub(McpConnectionManagerInterface::class);
        $manager->method('callTool')->willThrowException($wrapped);
        $this->assertActionableFailure($manager, 'tool.invoke_failed', 'TypeError: Invalid reply type', $wrapped);
    }

    public function testInvokeKeepsInvocationFailuresRetryable(): void
    {
        $manager = new class implements McpConnectionManagerInterface {
            public function discover(string $runId, ?callable $onServerDiscovered = null): array
            {
                return [];
            }

            public function disconnectAll(string $runId): void
            {
            }

            public function callTool(string $runId, string $serverName, string $toolName, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): CallToolResult
            {
                throw new McpClientInvocationException('MCP server dropped the connection.');
            }
        };

        $accessor = new StackToolExecutionContextAccessor();
        $invoker = new McpToolInvoker($manager, $accessor, new TestLogger());
        $token = new class implements CancellationTokenInterface {
            public function isCancellationRequested(): bool
            {
                return false;
            }
        };

        try {
            $accessor->with(
                new ToolContext('run-fail', 1, 'tc-2', 'fixture_slow', $token, null),
                static fn () => $invoker->invoke('fixture', 'slow', []),
            );
            $this->fail('Generic MCP invocation failures must become retryable ToolCallException.');
        } catch (ToolCallException $e) {
            $this->assertSame(McpClientInvocationException::class.': MCP server dropped the connection.', $e->getMessage());
            $this->assertTrue($e->retryable());
            $this->assertInstanceOf(McpClientInvocationException::class, $e->getPrevious());
        }
    }

    private function assertActionableFailure(McpConnectionManagerInterface $manager, string $event, string $message, ?\Throwable $original = null, bool $retryable = false): void
    {
        $accessor = new StackToolExecutionContextAccessor();
        $logger = new TestLogger();
        $invoker = new McpToolInvoker($manager, $accessor, $logger);
        try {
            $accessor->with(
                new ToolContext('run-fail', 1, 'call-fail', 'fixture_tool', new NullCancellationToken(), null),
                static fn () => $invoker->invoke('fixture', 'tool', []),
            );
            $this->fail('Expected a failed tool invocation.');
        } catch (ToolCallException $e) {
            $this->assertStringStartsWith($message, $e->getMessage());
            $this->assertSame($retryable, $e->retryable());
            $this->assertSame($retryable ? 'If the operation is safe to repeat, retry the MCP tool call after the connection recovers.' : null, $e->hint());
            $cause = $e->getPrevious();
            if (null !== $original) {
                $this->assertSame($original, $cause);
            } else {
                $this->assertInstanceOf(\TypeError::class, $cause);
            }
            $log = $logger->records[0]['context'];
            $this->assertSame($event, $log['event_type']);
            $this->assertSame('run-fail', $log['session_id']);
            $this->assertSame('call-fail', $log['tool_call_id']);
            $this->assertSame($cause->getFile(), $log['exception_chain'][0]['file']);
            $this->assertSame($cause->getLine(), $log['exception_chain'][0]['line']);
        }
    }
}
