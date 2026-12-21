<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Contract;

use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RuntimeExceptionBoundaryTest extends TestCase
{
    #[Test]
    public function captureDisabledRethrowsOriginalExceptionWithoutLogging(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $boundary = new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(captureErrors: false), $logger);

        $original = new \RuntimeException('test error');

        try {
            $boundary->catch($original, 'test.operation');
            $this->fail('Expected exception was not rethrown');
        } catch (\Throwable $caught) {
            $this->assertSame($original, $caught);
        }
    }

    #[Test]
    public function captureEnabledLogsStructuredErrorWithRunIdFromContext(): void
    {
        $exception = new \RuntimeException('test error message');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Runtime exception at boundary', [
                'operation' => 'test.operation',
                'exception' => $exception,
                'run_id' => 'run-abc',
                'context' => ['run_id' => 'run-abc', 'extra' => 'data'],
            ]);
        $boundary = new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(captureErrors: true), $logger);

        $boundary->catch($exception, 'test.operation', ['run_id' => 'run-abc', 'extra' => 'data']);
    }

    #[Test]
    public function captureEnabledLogsNullRunIdWhenContextHasNone(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Runtime exception at boundary', $this->callback(static fn (array $context): bool => null === $context['run_id']));
        $boundary = new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(captureErrors: true), $logger);

        $boundary->catch(new \RuntimeException('no run'), 'test.operation', ['key' => 'value']);
    }
}
