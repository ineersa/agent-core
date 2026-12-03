#!/usr/bin/env bash
set -euo pipefail
# Resolve copied Composer path repositories and install exactly the target checkout's locks.
composer install --no-interaction --no-progress
composer install -d .hatfield/extensions --no-interaction --no-progress
cd .claude-plugin/hatfield-360
# Share the descriptor with PHP so its portable flock stays held by this shell
# through npm ci. Hook test readers hold the matching shared lock until teardown.
exec 9<package-lock.json
php -r 'exit(flock(STDIN, LOCK_EX) ? 0 : 1);' <&9
if [[ -d node_modules/proper-lockfile && -d node_modules/retry && -d node_modules/@anthropic-ai/claude-agent-sdk ]] &&
    cmp -s package-lock.json node_modules/.hatfield-package-lock.json && cmp -s package.json node_modules/.hatfield-package.json; then
    exit 0
fi
npm ci --omit=dev --omit=optional --ignore-scripts --no-audit --no-fund --fetch-retries=0
cp package.json node_modules/.hatfield-package.json
cp package-lock.json node_modules/.hatfield-package-lock.json
