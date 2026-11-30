<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ToolResponseAdapterInterface;
use Mcp\Schema\Annotations;
use Mcp\Schema\Content\AudioContent;
use Mcp\Schema\Content\BlobResourceContents;
use Mcp\Schema\Content\EmbeddedResource;
use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\ResourceLink;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Result\CallToolResult;

final class McpToolResponseAdapter implements ToolResponseAdapterInterface
{
    public function responseType(): string
    {
        return 'mcp.call_tool_result';
    }

    public function responseClass(): string
    {
        return CallToolResult::class;
    }

    public function isError(\JsonSerializable $response): bool
    {
        return $this->asCallToolResult($response)->isError;
    }

    public function normalize(\JsonSerializable $response): array
    {
        $data = $this->asCallToolResult($response)->jsonSerialize();
        foreach ($data['content'] as $index => $content) {
            // Invoke only the SDK hooks used by CallToolResult::fromArray().
            // Structured output and metadata are closed JSON, not SDK DTO slots.
            $block = self::serializeSdkObject($content, [TextContent::class, ImageContent::class, AudioContent::class, EmbeddedResource::class, ResourceLink::class]);
            if (isset($block['annotations'])) {
                $block['annotations'] = self::serializeSdkObject($block['annotations'], [Annotations::class]);
            }
            if (isset($block['resource'])) {
                $block['resource'] = self::serializeSdkObject($block['resource'], [TextResourceContents::class, BlobResourceContents::class]);
            }
            $data['content'][$index] = $block;
        }

        return $data;
    }

    public function denormalize(array $data): CallToolResult
    {
        // Only schema-defined map slots need conversion for fromArray().
        // Descendants of _meta and all of structuredContent retain JSON shape.
        $data = self::arrayMaps($data, ['_meta']);
        if (\is_array($data['content'] ?? null)) {
            foreach ($data['content'] as $index => $block) {
                if ($block instanceof \stdClass) {
                    $block = get_object_vars($block);
                }
                if (\is_array($block)) {
                    $block = self::arrayMaps($block, ['annotations', 'resource', '_meta']);
                    if (\is_array($block['resource'] ?? null)) {
                        $block['resource'] = self::arrayMaps($block['resource'], ['_meta']);
                    }
                }
                $data['content'][$index] = $block;
            }
        }

        return CallToolResult::fromArray($data);
    }

    private function asCallToolResult(\JsonSerializable $response): CallToolResult
    {
        if (CallToolResult::class !== $response::class) {
            throw new \InvalidArgumentException('Unsupported MCP tool response: '.$response::class.'.');
        }

        return $response;
    }

    /**
     * @param list<class-string<\JsonSerializable>> $classes
     *
     * @return array<string, mixed>
     */
    private static function serializeSdkObject(mixed $data, array $classes): array
    {
        if (!$data instanceof \JsonSerializable || !\in_array($data::class, $classes, true)) {
            throw new \UnexpectedValueException('Unsupported MCP response object: '.get_debug_type($data).'.');
        }

        return $data->jsonSerialize();
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $fields
     *
     * @return array<string, mixed>
     */
    private static function arrayMaps(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (($data[$field] ?? null) instanceof \stdClass) {
                $data[$field] = get_object_vars($data[$field]);
            }
        }

        return $data;
    }
}
