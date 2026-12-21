<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp;

use Ineersa\AcpSdk\Schema\SessionConfigOption;
use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionConfigOptionCategory;
use Ineersa\AcpSdk\Schema\SessionConfigSelectOption;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Config\ModelSelectionService;

/**
 * The session config options of one ACP session: the model it runs on and the reasoning effort it runs at, each
 * with what else it could be.
 *
 * Both are read for the session every time, from its row through the selection the TUI goes by. The models are
 * those of the TUI's picker, favorites first. The efforts are those a client can set the session to, the levels
 * the runtime keeps for the session's model, and the current one is the level the model request is given, so it
 * is always one of them: the option shows what the session runs at. The list is right after a change, and after a
 * model the session stored became unavailable.
 */
final class AcpConfigOptionMapper
{
    /** The ids the Hatfield 360 chat reads. They are not renamed. */
    public const string MODEL = 'model';
    public const string EFFORT = 'effort';

    public function __construct(
        private readonly ModelSelectionService $selection,
        private readonly ModelResolver $resolver,
    ) {
    }

    /**
     * @return list<SessionConfigOption> The two select options, the model first
     */
    public function for(string $sessionId): array
    {
        $model = $this->resolver->getCurrentModel($sessionId);
        // The levels the runtime keeps for that model, and the stored level as the runtime keeps it: one of them.
        $efforts = $this->resolver->getSettableReasoningLevels($sessionId);
        $effort = $this->resolver->getDisplayReasoning($sessionId);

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
                currentValue: $effort,
                options: array_map(
                    static fn (string $level): SessionConfigSelectOption => new SessionConfigSelectOption(value: $level, name: $level),
                    $efforts,
                ),
                category: SessionConfigOptionCategory::ThoughtLevel,
            ),
        ];
    }
}
