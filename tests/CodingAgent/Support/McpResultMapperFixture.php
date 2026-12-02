<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Support;

use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Mcp\Tool\McpResultMapper;
use Ineersa\CodingAgent\Tool\ImageProcessing\ImageAttachmentProcessor;

final class McpResultMapperFixture
{
    public static function create(ToolPayloadStoreInterface $payloads, ?ImageToolConfig $images = null): McpResultMapper
    {
        $images ??= new ImageToolConfig();

        return new McpResultMapper($payloads, $images, new ImageAttachmentProcessor($images));
    }
}
