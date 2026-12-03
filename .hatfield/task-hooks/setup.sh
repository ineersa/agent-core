#!/usr/bin/env bash
set -euo pipefail
: "${HATFIELD_PROJECT_ROOT:?}" "${HATFIELD_TASK_WORKTREE:?}" "${HATFIELD_TASK_DATA_DIR:?}"
mkdir -p -- "$HATFIELD_TASK_DATA_DIR"
for tree in vendor .vera; do
    # A failed copy may leave a destination directory. Record completion only
    # after cp succeeds, outside the worktree, so retries finish partial copies.
    if [[ -d "$HATFIELD_PROJECT_ROOT/$tree" && ( ! -f "$HATFIELD_TASK_DATA_DIR/$tree.copied" || ! -d "$HATFIELD_TASK_WORKTREE/$tree" ) ]]; then
        mkdir -p -- "$HATFIELD_TASK_WORKTREE/$tree"
        cp -a -- "$HATFIELD_PROJECT_ROOT/$tree/." "$HATFIELD_TASK_WORKTREE/$tree/"
        touch -- "$HATFIELD_TASK_DATA_DIR/$tree.copied"
    fi
done
bash "$HATFIELD_PROJECT_ROOT/.hatfield/task-hooks/install-dependencies.sh"
php "$HATFIELD_PROJECT_ROOT/.hatfield/task-hooks/idea.php"
