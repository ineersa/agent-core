<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Worktree;

use function file_get_contents as nativeFileGetContents;

// Loaded only in one isolated test process; unlink precisely before open.
// The alias keeps formatting from turning the builtin call into recursion.
function file_get_contents(string $path): string|false
{
    if ($path === ($GLOBALS['taskWorkflowOwnedRacePath'] ?? null)) {
        unset($GLOBALS['taskWorkflowOwnedRacePath']);
        unlink($path);
    }

    return nativeFileGetContents($path);
}
