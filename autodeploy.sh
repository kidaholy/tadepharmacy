#!/bin/bash
# Run from cPanel Cron Jobs (for example every 5 minutes).
# Pulls main from GitHub and deploys only when there is a new commit.
set -euo pipefail

REPO_DIR="$(cd "$(dirname "$0")" && pwd)"
BRANCH="main"
LOCK="$HOME/.pharmacy-autodeploy.lock"

exec 9>"$LOCK"
flock -n 9 || exit 0

cd "$REPO_DIR"
GIT_BIN="$(command -v git || true)"
[ -n "$GIT_BIN" ] || GIT_BIN="/usr/local/cpanel/3rdparty/bin/git"

"$GIT_BIN" fetch --quiet origin "$BRANCH"
LOCAL="$("$GIT_BIN" rev-parse HEAD)"
REMOTE="$("$GIT_BIN" rev-parse "origin/$BRANCH")"
if [ "$LOCAL" = "$REMOTE" ]; then
  exit 0
fi

"$GIT_BIN" merge --ff-only --quiet "origin/$BRANCH"
/bin/bash "$REPO_DIR/deploy.sh"
