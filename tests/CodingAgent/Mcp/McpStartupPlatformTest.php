<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp;

use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\Model\PlatformInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Model\ModelInvocationInput;
use Ineersa\AgentCore\Domain\Model\ModelInvocationRequest;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\McpStartupPlatform;
use PHPUnit\Framework\TestCase;

final class McpStartupPlatformTest extends TestCase
{
    public function testPartialCatalogDoesNotReleaseTheFirstRequest(): void
    {
        $catalogs = $this->createMock(McpToolCatalogStoreInterface::class);
        $pending = new McpToolCatalogDTO('1', 2, startupDeadline: hrtime(true) / 1e9 + 30);
        $catalogs->expects($this->exactly(3))->method('read')->with('1')->willReturn($pending, $pending, McpToolCatalogDTO::empty('1', 2));
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects($this->once())->method('invoke')->willReturn(new PlatformInvocationResult(null));
        $logger = new TestLogger();
        $platform = new McpStartupPlatform($inner, $catalogs, $this->createStub(RunOperationalStatusReaderInterface::class), $logger);
        $platform->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: '1')));
        $this->assertSame([], $logger->records);
    }

    public function testExpiredDeadlineProceedsWithWarningOncePerRun(): void
    {
        $catalogs = $this->createStub(McpToolCatalogStoreInterface::class);
        $catalogs->method('read')->willReturnCallback(static fn (string $runId): McpToolCatalogDTO => new McpToolCatalogDTO($runId, 2, startupDeadline: 0.0));
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects($this->exactly(3))->method('invoke')->willReturn(new PlatformInvocationResult(null));
        $logger = new TestLogger();
        $platform = new McpStartupPlatform($inner, $catalogs, $this->createStub(RunOperationalStatusReaderInterface::class), $logger);
        $platform->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: '1')));
        $platform->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: '1')));
        $platform->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: '2')));
        $this->assertSame(['1', '2'], array_column(array_column($logger->records, 'context'), 'run_id'));
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertSame('mcp.startup_timeout', $logger->records[0]['context']['event_type']);
    }

    public function testCancellationDuringDiscoveryNeverReachesTheProvider(): void
    {
        $catalogs = $this->createStub(McpToolCatalogStoreInterface::class);
        $catalogs->method('read')->willReturn(new McpToolCatalogDTO('1', 2, startupDeadline: hrtime(true) / 1e9 + 30));
        $inner = $this->createMock(PlatformInterface::class);
        $inner->expects($this->never())->method('invoke');
        $statuses = $this->createStub(RunOperationalStatusReaderInterface::class);
        $statuses->method('findOperationalStatus')->willReturn(null, new RunOperationalStatusDTO(RunStatus::Cancelling, 1));
        $platform = new McpStartupPlatform($inner, $catalogs, $statuses, new TestLogger());
        $result = $platform->invoke(new ModelInvocationRequest('', new ModelInvocationInput(runId: '1')));
        $this->assertSame('aborted', $result->stopReason);
    }
}
