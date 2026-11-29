<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Tests;

use Ineersa\Hatfield\ExtensionApi\Tool\ToolCancellationTokenInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;
use Ineersa\HatfieldExt\ObservationalMemory\Tests\Support\OmTestCase;
use Ineersa\HatfieldExt\ObservationalMemory\Tool\RecallToolHandler;

final class RecallToolHandlerTest extends OmTestCase
{
    public function testIdOnlyValidationAndChildRefusalAreStructured(): void
    {
        $handler = new RecallToolHandler($this->query($this->api(child: true)));
        $this->assertSame('invalid_id', $handler([], new ToolInvocationContextDTO('child'))->structuredContent['error']);
        $this->assertSame('main_only', $handler(['id' => str_repeat('a', 12)], new ToolInvocationContextDTO('child'))->structuredContent['error']);
    }

    public function testCancellationRemainsControlMapNotEncodedText(): void
    {
        $token = $this->createStub(ToolCancellationTokenInterface::class);
        $token->method('isCancellationRequested')->willReturn(true);
        $handler = new RecallToolHandler($this->query($this->api()));
        $this->assertTrue($handler(['id' => str_repeat('a', 12)], new ToolInvocationContextDTO('main', $token))->structuredContent['cancelled']);
    }
}
