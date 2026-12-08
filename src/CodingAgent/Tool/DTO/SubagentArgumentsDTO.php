<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\DTO;

use Ineersa\CodingAgent\Tool\Validation\Subagent\EnabledModel;
use Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SubagentArgumentsDTO
{
    public function __construct(
        #[Schema(description: 'Agent definition name.')]
        #[Assert\NotBlank(normalizer: 'trim', message: 'Subagent requires a non-empty "agent" string.')]
        public string $agent,
        #[Schema(description: 'Task text.')]
        #[Assert\NotBlank(normalizer: 'trim', message: 'Subagent requires a non-empty "task" string.')]
        public string $task,
        #[Schema(description: 'Run in the background so you can continue other work without waiting for completion. Default false.')]
        public bool $backgrounded = false,
        #[Schema(description: 'Model as provider/model, overriding the agent definition. Only when the user explicitly asked for a model.')]
        #[EnabledModel]
        public ?string $model = null,
        #[Schema(description: 'Reasoning level (off, minimal, low, medium, high, xhigh, max), overriding the agent definition. Only when the user explicitly asked for a level.')]
        #[Assert\Choice(callback: [ThinkingLevelEnum::class, 'values'], message: 'Reasoning {{ value }} is not a reasoning level. Use one of: {{ choices }}.')]
        public ?string $reasoning = null,
    ) {
    }
}
