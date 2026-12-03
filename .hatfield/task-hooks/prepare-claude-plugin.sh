#!/usr/bin/env bash
set -euo pipefail
cd .claude-plugin/hatfield-360
# Both hook phases run in their target checkout, including post-merge validation.
if [[ -d node_modules/proper-lockfile ]] && cmp -s package-lock.json node_modules/.hatfield-package-lock.json; then
    exit 0
fi
npm ci --omit=dev --omit=optional --ignore-scripts --no-audit --no-fund --fetch-retries=0
cp package-lock.json node_modules/.hatfield-package-lock.json
