<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Schema\SessionConfigOption;
use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SessionConfigSelectOption;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelSelectionService;

/**
 * The session config options of one ACP session: the model it runs on and the reasoning effort it runs at, each
 * with what else it could be.
 *
 * Both are read for the session every time, from its row through the selection the TUI goes by. The models are
 * those of the TUI's picker, favorites first. The efforts are those of the session's model, and the current one
 * is the level the model runs at rather than the level the row names when the model does not have it. So the
 * list is right after a change, and after a model the session stored became unavailable.
 */
final class AcpConfigOptionMapper
{
    /** The ids the Hatfield 360 chat reads. They are not renamed. */
    public const string MODEL = 'model';
    public const string EFFORT = 'effort';

    public function __construct(
        private readonly ModelSelectionService $selection,
    ) {
    }

    /**
     * @return list<SessionConfigOption> The two select options, the model first
     */
    public function for(string $sessionId): array
    {
        $model = $this->selection->getCurrentModel($sessionId);

        return [
            new Select(
                id: self::MODEL,
                name: 'Model',
                currentValue: null !== $model ? $model->toString() : '',
                options: array_map(
                    static fn (AiModelReference $ref): SessionConfigSelectOption => new SessionConfigSelectOption(value: $ref->toString(), name: $ref->toString()),
                    $this->selection->getOrderedModels(),
                ),
                category: SessionConfigOptionCategory::Model,
            ),
            new Select(
                id: self::EFFORT,
                name: 'Reasoning effort',
                currentValue: $this->selection->getDisplayReasoning($sessionId),
                options: array_map(
                    static fn (string $level): SessionConfigSelectOption => new SessionConfigSelectOption(value: $level, name: $level),
                    $this->selection->getSupportedReasoningLevels($sessionId),
                ),
                category: SessionConfigOptionCategory::ThoughtLevel,
            ),
        ];
    }
}
