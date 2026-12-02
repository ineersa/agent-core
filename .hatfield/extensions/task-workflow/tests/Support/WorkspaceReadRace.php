<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Worktree;

// Loaded only inside one isolated test process. Reproduce unlink precisely
// between load()'s successful stat and open, without timing or production seams.
function is_file(string $path): bool
{
    $exists = \is_file($path);
    if ($exists && $path === ($GLOBALS['taskWorkflowOwnedRacePath'] ?? null)) {
        unset($GLOBALS['taskWorkflowOwnedRacePath']);
        unlink($path);
    }

    return $exists;
}
