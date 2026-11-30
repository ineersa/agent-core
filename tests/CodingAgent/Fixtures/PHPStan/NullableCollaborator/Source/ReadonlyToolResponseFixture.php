<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Fixtures\PHPStan\NullableCollaborator\Source;

use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Psr\Log\LoggerInterface;

final readonly class ReadonlyToolResponseFixture
{
    public function __construct(
        public ToolResult|\JsonSerializable|null $response = null,
        public ?LoggerInterface $optionalService = null,
        public LoggerInterface|\JsonSerializable|null $mixedService = null,
    ) {
    }
}
