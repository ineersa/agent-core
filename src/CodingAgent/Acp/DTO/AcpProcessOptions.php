<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

use Ineersa\CodingAgent\Config\Ai\AiModelReference;

/**
 * What the options of one `hatfield acp` process mean for every session it creates.
 *
 * The command validates the values before the agent speaks the protocol: an invalid model or reasoning level
 * fails the process on its error output.
 */
final readonly class AcpProcessOptions
{
    public function __construct(
        /** Sessions are temporary: never listed, not resumable, deleted when they end. */
        public readonly bool $temporary = false,
        /** The model a new session starts with; null is the user's default model. */
        public readonly ?AiModelReference $model = null,
        /** The reasoning level a new session starts with, as far as its model supports; null is the user's default. */
        public readonly ?string $reasoning = null,
        /**
         * The process offers isolated sessions (systemPrompt override): it was started with --temporary and
         * --tools=none, so a session it serves is deleted when it ends and its model sees no tool.
         */
        public readonly bool $isolation = false,
    ) {
    }
}
