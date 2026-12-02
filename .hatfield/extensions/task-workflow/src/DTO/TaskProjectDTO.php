<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\DTO;

use Ineersa\HatfieldExt\TaskWorkflow\Settings\TaskWorkflowSettings;

final readonly class TaskProjectDTO
{
    public function __construct(
        public string $root,
        public TaskWorkflowSettings $settings,
        public ?string $reference = null,
    ) {
    }
}
