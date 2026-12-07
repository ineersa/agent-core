<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Acp\DTO;

/**
 * Lifecycle of an ACP session: created empty, optionally loading a stored session, then alternating
 * between idle and running until a failure makes it refuse further prompts.
 */
enum AcpSessionStateEnum: string
{
    /** Created by session/new and not prompted yet: no runtime exists for it. */
    case Draft = 'draft';

    /** A stored session is being attached and its history replayed. */
    case Loading = 'loading';

    case Idle = 'idle';

    case Running = 'running';

    /** The runtime failed unrecoverably; every later prompt is refused with the original error. */
    case Failed = 'failed';
}
