#!/usr/bin/env bash
set -euo pipefail
bash .hatfield/task-hooks/prepare-claude-plugin.sh
exec castor check
