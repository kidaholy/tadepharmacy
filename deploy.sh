#!/bin/bash
# Copy code from this Git clone to the live website folders.
# Run by cPanel Git Version Control (.cpanel.yml) and by autodeploy.sh.
# Live databases, vault keys and backups in data/ are never overwritten.
set -euo pipefail

REPO_DIR="$(cd "$(dirname "$0")" && pwd)"
HOME_DIR="/home/tadehpjd"
TADE_DIR="$HOME_DIR/public_html"
SECOND_DIR="$TADE_DIR/addis-hiwot"

mkdir -p "$TADE_DIR" "$SECOND_DIR" "$SECOND_DIR/data"
chmod 755 "$SECOND_DIR/data" 2>/dev/null || true

EXCLUDES=(
  --exclude='.git/'
  --exclude='.github/'
  --exclude='.cpanel.yml'
  --exclude='.gitignore'
  --exclude='.freebuff/'
  --exclude='.cloud-attachments/'
  --exclude='data/'
  --exclude='tmp/'
  --exclude='deploy.sh'
  --exclude='autodeploy.sh'
  --exclude='config.addis-hiwot.php'
  --exclude='setup-server.sh'
)

# 1. Tade Pharmacy uses config.php and its existing data/ folder.
/usr/bin/rsync -a "${EXCLUDES[@]}" "$REPO_DIR/" "$TADE_DIR/"

# 2. Addis Hiwot Pharmacy runs in its own folder with its own empty data/ folder.
/usr/bin/rsync -a "${EXCLUDES[@]}" "$REPO_DIR/" "$SECOND_DIR/"
/bin/cp "$REPO_DIR/config.addis-hiwot.php" "$SECOND_DIR/config.php"

echo "$(date '+%F %T') deployed $(git -C "$REPO_DIR" rev-parse --short HEAD 2>/dev/null || echo '?')"
