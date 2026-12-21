#!/usr/bin/env bash
# Install Composer dependencies in a fresh worktree.
# Called by bin/worktree.sh after a new worktree is created.
# The RabbitMQ container is not started here: ./run-e2e.sh does it.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

# A worktree shares the clone's tags. bin/check-api-signature.php compares src/
# with the newest release tag, so bring the tags up to date for every worktree (#1093).
if ! git fetch --tags --force --quiet origin; then
    echo "worktree-setup: could not fetch the tags from origin; run 'git fetch --tags --force origin' before bin/lint.sh" >&2
fi

composer install --no-interaction --prefer-dist
