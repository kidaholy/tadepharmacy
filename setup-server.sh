#!/bin/bash
# One-time server setup, run in cPanel Terminal:
#   bash <(wget -qO- https://raw.githubusercontent.com/kidaholy/tadepharmacy/main/setup-server.sh)
# It clones the GitHub repo, deploys the code to the live folders (data/ is
# never touched), and installs the cron job that pulls new commits every 5 minutes.
set -euo pipefail

REPO_URL="https://github.com/kidaholy/tadepharmacy.git"
REPO_DIR="$HOME/repositories/tadepharmacy"
BRANCH="main"
LOG_DIR="$HOME/logs"

GIT_BIN="$(command -v git || true)"
[ -n "$GIT_BIN" ] || GIT_BIN="/usr/local/cpanel/3rdparty/bin/git"

mkdir -p "$(dirname "$REPO_DIR")" "$LOG_DIR"

if [ -d "$REPO_DIR/.git" ]; then
  echo "Repository already exists: $REPO_DIR"
  "$GIT_BIN" -C "$REPO_DIR" fetch --quiet origin "$BRANCH"
  "$GIT_BIN" -C "$REPO_DIR" merge --ff-only --quiet "origin/$BRANCH"
else
  "$GIT_BIN" clone --quiet --branch "$BRANCH" "$REPO_URL" "$REPO_DIR"
fi

bash "$REPO_DIR/deploy.sh"

CRON_LINE="*/5 * * * * /bin/bash $REPO_DIR/autodeploy.sh >> $LOG_DIR/autodeploy.log 2>&1"
CURRENT="$(crontab -l 2>/dev/null || true)"
if printf '%s\n' "$CURRENT" | grep -Fq "$REPO_DIR/autodeploy.sh"; then
  echo "Cron job already installed."
else
  { printf '%s\n' "$CURRENT"; printf '%s\n' "$CRON_LINE"; } | sed '/^[[:space:]]*$/d' | crontab -
  echo "Cron job installed (every 5 minutes)."
fi

echo "DONE."
echo "Tade Pharmacy:   $HOME/public_html"
echo "Second pharmacy: $HOME/public_html/addis-hiwot"
echo "Open https://yourdomain.com/addis-hiwot/ and sign in with admin / admin123."
