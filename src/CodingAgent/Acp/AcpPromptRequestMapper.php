<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ContentBlock;
use Ineersa\AcpSdk\Schema\ContentBlock\ResourceLink;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\ContentBlock\UnknownContentBlock;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;

/**
 * Reduces an ACP prompt to the text sent to the runtime.
 *
 * Text blocks are joined by newlines. A resource link becomes its path, relative to the project when
 * it lies inside it, or its URI when it is not a file path. Other block types are refused.
 */
final class AcpPromptRequestMapper
{
    /** @param list<ContentBlock> $prompt */
    public function text(array $prompt): string
    {
        $parts = [];
        foreach ($prompt as $position => $block) {
            $parts[] = match (true) {
                $block instanceof Text => $block->text,
                $block instanceof ResourceLink => $this->resourcePath($block->uri),
                default => throw new JsonRpcException(new Error(ErrorCode::InvalidParams, \sprintf('Unsupported prompt block type "%s" at position %d.', self::type($block), $position))),
            };
        }

        return implode("\n", array_filter($parts, static fn (string $part): bool => '' !== $part));
    }

    /** The type name of a content block, for the messages that refuse one. */
    public static function type(ContentBlock $block): string
    {
        if ($block instanceof UnknownContentBlock) {
            $type = $block->data['type'] ?? null;

            return \is_string($type) ? $type : 'unknown';
        }

        return strtolower((new \ReflectionClass($block))->getShortName());
    }

    private function resourcePath(string $uri): string
    {
        $scheme = parse_url($uri, \PHP_URL_SCHEME);
        if (null === $scheme) {
            $path = $uri;
        } elseif ('file' === strtolower($scheme)) {
            $path = rawurldecode((string) parse_url($uri, \PHP_URL_PATH));
        } else {
            return $uri;
        }

        $project = realpath(getcwd());
        if (false !== $project) {
            $prefix = rtrim($project, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;
            if (str_starts_with($path, $prefix)) {
                return substr($path, \strlen($prefix));
            }
        }

        return $path;
    }
}
