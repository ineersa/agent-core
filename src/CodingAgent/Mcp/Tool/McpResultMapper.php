<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Message\ToolResultType;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\CodingAgent\Config\ImageToolConfig;
use Ineersa\CodingAgent\Tool\ImageProcessing\ImageAttachmentProcessor;
use Ineersa\CodingAgent\Tool\ViewImageTool;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use League\MimeTypeDetection\GeneratedExtensionToMimeTypeMap;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final readonly class McpResultMapper
{
    public function __construct(
        private ToolPayloadStoreInterface $payloads,
        private ImageToolConfig $imageConfig,
        private ImageAttachmentProcessor $imageProcessor,
    ) {
    }

    /**
     * @param array{content: list<array<string, mixed>>, isError: bool, structuredContent?: mixed, _meta?: mixed} $rawResult
     * @param array<string, mixed>|null                                                                           $outputSchema
     */
    public function map(array $rawResult, ToolContext $context, ?array $outputSchema = null): ToolResult
    {
        unset($rawResult['_meta']);
        // A server-reported tool error is data, not a successful output subject to its schema.
        if (!$rawResult['isError'] && \array_key_exists('structuredContent', $rawResult) && null !== $outputSchema) {
            $this->validateStructuredContent($rawResult['structuredContent'], $outputSchema);
        }

        $content = [];
        $attachments = [];
        $imageRefs = [];
        foreach ($rawResult['content'] as $index => $block) {
            $type = $block['type'] ?? 'unknown';
            $resource = 'resource' === $type && \is_array($block['resource'] ?? null) ? $block['resource'] : [];
            $text = match ($type) {
                'text' => $block['text'] ?? '',
                'resource_link' => $this->resourceLink($block['uri'] ?? ''),
                'resource' => $resource['text'] ?? (\array_key_exists('blob', $resource) ? null : $this->resourceLink($resource['uri'] ?? '')),
                'image', 'audio' => null,
                default => \sprintf('[MCP content: type="%s"]', $type),
            };
            $image = null;
            if (null === $text) {
                [$text, $attachment, $image, $source] = $this->saveBinary(
                    $type,
                    'resource' === $type ? $resource['blob'] : ($block['data'] ?? null),
                    ('resource' === $type ? $resource : $block)['mimeType'] ?? null,
                    $context,
                );
                if (null !== $attachment) {
                    $attachments[] = $attachment;
                }
                if (null === $source) {
                    $rawResult['content'][$index] = ['type' => 'text', 'text' => $text];
                } elseif ('resource' === $type) {
                    unset($resource['blob']);
                    $rawResult['content'][$index]['resource'] = array_replace($resource, $source);
                } else {
                    unset($block['data']);
                    $rawResult['content'][$index] = array_replace($block, $source);
                }
            }
            $content[] = ['type' => 'text', 'text' => $text];
            if (null !== $image) {
                $imageRefs[] = $image;
                $content[] = $image;
            }
        }

        // The generic model converter uses structured JSON when text is empty.
        // Show the original server value instead of the script envelope or its normalized arrays.
        if (!array_any($content, static fn (array $part): bool => '' !== ($part['text'] ?? ''))) {
            $text = \array_key_exists('structuredContent', $rawResult)
                ? json_encode($rawResult['structuredContent'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR)
                : ($rawResult['isError'] ? 'MCP tool returned an error (no detail available).' : $context->toolName().' completed');
            $content = [['type' => 'text', 'text' => $text]];
        }

        return new ToolResult(
            toolCallId: $context->toolCallId(),
            toolName: $context->toolName(),
            content: $content,
            details: [] !== $attachments ? ['raw_result' => ['attachments' => $attachments, 'attachment_refs' => $imageRefs]] : null,
            isError: $rawResult['isError'],
            // The global serializer converts names; server-owned keys must remain unchanged.
            structuredContent: (new Serializer([new ObjectNormalizer()]))->normalize($rawResult),
        );
    }

    /** @param array<string, mixed> $outputSchema */
    private function validateStructuredContent(mixed $value, array $outputSchema): void
    {
        // Validate the original JSON shape; the SDK's null logger keeps diagnostics private.
        $errors = (new SchemaValidator())->validateAgainstJsonSchema($value, (object) $outputSchema);
        if ([] !== $errors) {
            $message = 'internal' === $errors[0]['keyword']
                ? 'MCP declared output schema could not be applied.'
                : 'MCP structured content does not match the declared output schema.';
            throw new ToolCallException($message, retryable: false);
        }
    }

    /** @return array{string, ?array<string, mixed>, ?array<string, mixed>, ?array{path: string, bytes: int}} */
    private function saveBinary(string $type, mixed $encoded, mixed $claimedMime, ToolContext $context): array
    {
        $bytes = \is_string($encoded) ? base64_decode($encoded, true) : false;
        if (false === $bytes) {
            return [\sprintf('[MCP %s block failed: invalid base64]', $type), null, null, null];
        }

        $size = \strlen($bytes);
        // Only allow syntactically valid media types into presentation and extension lookup.
        $mime = \is_string($claimedMime) ? strtolower(trim(explode(';', $claimedMime, 2)[0])) : '';
        if (1 !== preg_match('~\A[a-z0-9][a-z0-9.+_-]*/[a-z0-9][a-z0-9.+_-]*\z~', $mime)) {
            $mime = 'application/octet-stream';
        }
        $dimensions = false;
        $note = null;
        if ('image' === $type) {
            $mime = (new FinfoMimeTypeDetector())->detectMimeTypeFromBuffer(substr($bytes, 0, 8192)) ?? 'application/octet-stream';
            if ($size > $this->imageConfig->maxBytes) {
                $note = \sprintf('image exceeds maximum allowed size of %d bytes', $this->imageConfig->maxBytes);
            } elseif (!\in_array($mime, ViewImageTool::SUPPORTED_TYPES, true) || false === ($dimensions = @getimagesizefromstring($bytes))) {
                $note = 'unsupported or invalid image; saved as binary';
            } elseif ($dimensions[0] > $this->imageConfig->maxWidth || $dimensions[1] > $this->imageConfig->maxHeight) {
                $note = \sprintf('image dimensions %dx%d exceed maximum allowed %dx%d', $dimensions[0], $dimensions[1], $this->imageConfig->maxWidth, $this->imageConfig->maxHeight);
            }
        }

        $extension = (new GeneratedExtensionToMimeTypeMap())->lookupExtension($mime);
        // The generated map also contains aliases unsuitable for file suffixes.
        if (null === $extension || 1 !== preg_match('/\A[a-z0-9]{1,10}\z/', $extension)) {
            $extension = 'bin';
        }
        $path = $this->payloads->saveAttachment($context->runId(), $context->attachmentOwnerToolCallId(), static function ($handle) use ($bytes, $size): void {
            if ($size !== fwrite($handle, $bytes)) {
                throw new ToolCallException('Failed to write MCP tool attachment.', retryable: false);
            }
        }, $extension);
        $attachment = ['type' => 'mcp_attachment', 'path' => $path, 'media_type' => $mime, 'bytes' => $size];
        $image = null;
        if (false !== $dimensions && null === $note) {
            $processed = $this->imageProcessor->process($path, $mime, $dimensions[0], $dimensions[1]);
            $image = ['type' => ToolResultType::IMAGE_REF] + array_intersect_key($processed, array_flip(['path', 'media_type', 'bytes', 'width', 'height']));
            $attachment = $image + ['source_path' => $path];
            $note = $processed['warning'] ?? null;
        }

        $text = \sprintf('[MCP %s saved: %s (%s, %d bytes)%s]', $type, $path, $mime, $size, null !== $note ? '; '.$note : '');

        return [$text, $attachment, $image, ['path' => $path, 'bytes' => $size]];
    }

    private function resourceLink(string $uri): string
    {
        if (str_starts_with(strtolower(substr($uri, 0, 5)), 'data:')) {
            return '[MCP resource: data URI]';
        }

        $parts = parse_url($uri);
        if (false === $parts || '' === $uri) {
            return '[MCP resource: unknown]';
        }

        // User info, query parameters and fragments can carry signed credentials.
        $prefix = isset($parts['scheme']) ? $parts['scheme'].':' : '';
        if (isset($parts['host']) || str_starts_with($uri, $prefix.'//')) {
            $prefix .= '//'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return '[MCP resource: '.$prefix.($parts['path'] ?? '').']';
    }
}
