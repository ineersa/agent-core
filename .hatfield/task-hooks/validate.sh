#!/usr/bin/env bash
set -euo pipefail
bash "$HATFIELD_PROJECT_ROOT/.hatfield/task-hooks/install-dependencies.sh"
exec castor check
