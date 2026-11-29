<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Tool;

use Ineersa\Hatfield\ExtensionApi\Tool\ContextualExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolInvocationContextDTO;

/**
 * An OM tool handler exposing native data to both Hatfield and the MCP bridge.
 * Successful maps use structuredContent; the bridge preserves explicit MCP
 * error reporting and diagnostic text for failed or interrupted outcomes.
 */
interface OmToolHandlerInterface extends ContextualExtensionToolHandlerInterface
{
    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function result(array $arguments, ToolInvocationContextDTO $context): array;
}
