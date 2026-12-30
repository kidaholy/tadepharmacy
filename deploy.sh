#!/bin/bash
# Copy code from this Git clone to the live website folders.
# Run by cPanel Git Version Control (.cpanel.yml), autodeploy.sh and setup-server.sh.
# Live databases, vault keys and backups in data/ are never overwritten.
set -euo pipefail

REPO_DIR="$(cd "$(dirname "$0")" && pwd)"
chmod +x "$REPO_DIR/deploy.sh" "$REPO_DIR/autodeploy.sh" "$REPO_DIR/setup-server.sh" 2>/dev/null || true
HOME_DIR="${HOME_DIR:-${HOME:-}}"
if [ -z "$HOME_DIR" ]; then
  HOME_DIR="$(getent passwd "$(id -un)" 2>/dev/null | cut -d: -f6 || true)"
fi
[ -n "$HOME_DIR" ] || { echo "ERROR: home folder not found"; exit 1; }

SECOND_SLUG="addis-hiwot"

# Find Tade Pharmacy's live folder (usually public_html).
if [ -z "${TADE_DIR:-}" ]; then
  if [ -f "$HOME_DIR/public_html/index.php" ] || [ -d "$HOME_DIR/public_html/data" ]; then
    TADE_DIR="$HOME_DIR/public_html"
  elif [ -f "$HOME_DIR/tadepharmacy/index.php" ]; then
    TADE_DIR="$HOME_DIR/tadepharmacy"
  else
    TADE_DIR="$HOME_DIR/public_html"
  fi
fi

find_php() {
  local p
  for p in "$(command -v php 2>/dev/null || true)" /usr/local/bin/php /usr/bin/php; do
    [ -n "$p" ] && [ -x "$p" ] && { echo "$p"; return 0; }
  done
  for p in /opt/cpanel/ea-php*/root/usr/bin/php; do
    [ -x "$p" ] && { echo "$p"; return 0; }
  done
  return 1
}

find_uapi() {
  local p
  for p in "$(command -v uapi 2>/dev/null || true)" /usr/local/cpanel/bin/uapi /usr/bin/uapi; do
    [ -n "$p" ] && [ -x "$p" ] && { echo "$p"; return 0; }
  done
  return 1
}

find_rsync() {
  local p
  for p in "$(command -v rsync 2>/dev/null || true)" /usr/bin/rsync /usr/local/bin/rsync /bin/rsync; do
    [ -n "$p" ] && [ -x "$p" ] && { echo "$p"; return 0; }
  done
  return 1
}

# Find the folder that serves the addis-hiwot subdomain (for example
# addis-hiwot.yourdomain.com). It asks cPanel for the real document root.
detect_second_dir() {
  if [ -n "${SECOND_DIR:-}" ]; then
    echo "$SECOND_DIR"
    return 0
  fi

  local uapi php dir c
  uapi="$(find_uapi || true)"
  php="$(find_php || true)"
  if [ -n "$uapi" ] && [ -n "$php" ]; then
    dir="$("$uapi" --output=json SubDomain listsubdomains 2>/dev/null | "$php" -r '
      $j = json_decode(stream_get_contents(STDIN), true);
      if (!is_array($j)) { exit; }
      $rows = $j["result"]["data"] ?? $j["data"] ?? [];
      foreach ($rows as $row) {
        $dom = strtolower((string)($row["domain"] ?? ""));
        if (str_starts_with($dom, "addis-hiwot.") && !empty($row["dir"])) {
          echo rtrim((string)$row["dir"], "/");
          break;
        }
      }' 2>/dev/null || true)"
    if [ -n "$dir" ] && [ -d "$dir" ]; then
      echo "$dir"
      return 0
    fi
  fi

  # Fallback: usual folders where cPanel puts a subdomain document root.
  for c in "$TADE_DIR/$SECOND_SLUG" "$HOME_DIR/$SECOND_SLUG" "$HOME_DIR/$SECOND_SLUG".* "$TADE_DIR/$SECOND_SLUG".*; do
    if [ -d "$c" ]; then
      echo "$c"
      return 0
    fi
  done

  echo "$TADE_DIR/$SECOND_SLUG"
}

SECOND_DIR="$(detect_second_dir)"
RSYNC_BIN="$(find_rsync || true)"
[ -n "$RSYNC_BIN" ] || { echo "ERROR: rsync not found"; exit 1; }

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
  --exclude='setup-server.sh'
  --exclude='config.addis-hiwot.php'
  --exclude='copy-inventory.php'
)

# 1. Tade Pharmacy uses config.php and its existing data/ folder.
"$RSYNC_BIN" -a "${EXCLUDES[@]}" "$REPO_DIR/" "$TADE_DIR/"

# 2. Addis Hiwot Pharmacy (subdomain folder) gets its own config.php and a fresh data/ folder.
if [ "$SECOND_DIR" != "$TADE_DIR" ]; then
  "$RSYNC_BIN" -a "${EXCLUDES[@]}" "$REPO_DIR/" "$SECOND_DIR/"
  cp "$REPO_DIR/config.addis-hiwot.php" "$SECOND_DIR/config.php"
fi

# 3. Addis Hiwot inventory fill: add any missing inventory lists from Tade.
# Runs on every deploy while Addis Hiwot has fewer batches than Tade.
# The erase button writes .inventory-cleared to stop this refill.
PHP_BIN="$(find_php || true)"
CLEARED_MARK="$SECOND_DIR/data/.inventory-cleared"
if [ "$SECOND_DIR" != "$TADE_DIR" ] && [ -n "$PHP_BIN" ] && [ -f "$TADE_DIR/data/pharmacy.db" ] && [ -f "$SECOND_DIR/data/pharmacy.db" ] && [ -f "$REPO_DIR/copy-inventory.php" ] && [ ! -f "$CLEARED_MARK" ]; then
  NEED_COPY="$("$PHP_BIN" -r '
    try {
      $src = new PDO("sqlite:" . $argv[1]);
      $dst = new PDO("sqlite:" . $argv[2]);
      $tables = $dst->query("SELECT name FROM sqlite_master")->fetchAll(PDO::FETCH_COLUMN);
      if (!in_array("medicines", $tables, true) || !in_array("batches", $tables, true)) { echo "0"; exit; }
      $srcB = (int)$src->query("SELECT COUNT(*) FROM batches")->fetchColumn();
      $dstB = (int)$dst->query("SELECT COUNT(*) FROM batches")->fetchColumn();
      echo ($dstB < $srcB) ? "1" : "0";
    } catch (Throwable $e) { echo "0"; }
  ' "$TADE_DIR/data/pharmacy.db" "$SECOND_DIR/data/pharmacy.db" 2>/dev/null || echo "0")"
  if [ "$NEED_COPY" = "1" ]; then
    if "$PHP_BIN" "$REPO_DIR/copy-inventory.php" "$TADE_DIR/data/pharmacy.db" "$SECOND_DIR/data/pharmacy.db"; then
      echo "Addis Hiwot inventory lists topped up from Tade."
    else
      echo "WARN: inventory copy failed; it will run again on the next deploy"
    fi
  fi
fi

echo "$(date '+%F %T') deployed $(git -C "$REPO_DIR" rev-parse --short HEAD 2>/dev/null || echo '?')"
echo "Tade Pharmacy:   $TADE_DIR"
echo "Addis Hiwot:     $SECOND_DIR"
