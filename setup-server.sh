#!/bin/bash
# One-time server setup, run in cPanel Terminal:
#   bash <(wget -qO- https://raw.githubusercontent.com/kidaholy/tadepharmacy/main/setup-server.sh)
# It clones the GitHub repo, creates the addis-hiwot subdomain (if needed),
# deploys the code to the live folders (data/ is never touched), and installs
# the cron job that pulls new commits every 5 minutes.
set -euo pipefail

REPO_URL="https://github.com/kidaholy/tadepharmacy.git"
REPO_DIR="$HOME/repositories/tadepharmacy"
BRANCH="main"
LOG_DIR="$HOME/logs"
SUB_SLUG="addis-hiwot"

find_git() {
  local p
  for p in "$(command -v git 2>/dev/null || true)" /usr/local/cpanel/3rdparty/bin/git; do
    [ -n "$p" ] && [ -x "$p" ] && { echo "$p"; return 0; }
  done
  return 1
}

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

GIT_BIN="$(find_git || true)"
[ -n "$GIT_BIN" ] || { echo "ERROR: git not found"; exit 1; }

mkdir -p "$(dirname "$REPO_DIR")" "$LOG_DIR"

if [ -d "$REPO_DIR/.git" ]; then
  echo "Repository already exists: $REPO_DIR"
  "$GIT_BIN" -C "$REPO_DIR" fetch --quiet origin "$BRANCH"
  "$GIT_BIN" -C "$REPO_DIR" merge --ff-only --quiet "origin/$BRANCH"
else
  "$GIT_BIN" clone --quiet --branch "$BRANCH" "$REPO_URL" "$REPO_DIR"
fi

# Create the addis-hiwot subdomain through cPanel if it does not exist yet.
UAPI="$(find_uapi || true)"
PHP_BIN="$(find_php || true)"
SUBDOMAIN_URL=""
if [ -n "$UAPI" ] && [ -n "$PHP_BIN" ]; then
  SUB_EXISTS="$("$UAPI" --output=json SubDomain listsubdomains 2>/dev/null | "$PHP_BIN" -r '
    $j = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($j)) { exit; }
    $rows = $j["result"]["data"] ?? $j["data"] ?? [];
    foreach ($rows as $row) {
      if (str_starts_with(strtolower((string)($row["domain"] ?? "")), "addis-hiwot.")) { echo "1"; break; }
    }' 2>/dev/null || true)"
  if [ "$SUB_EXISTS" != "1" ]; then
    MAIN_DOMAIN="$("$UAPI" --output=json DomainInfo list_domains 2>/dev/null | "$PHP_BIN" -r '
      $j = json_decode(stream_get_contents(STDIN), true);
      if (!is_array($j)) { exit; }
      $d = $j["result"]["data"] ?? $j["data"] ?? [];
      if (!empty($d["main_domain"])) { echo $d["main_domain"]; }' 2>/dev/null || true)"
    if [ -n "$MAIN_DOMAIN" ]; then
      if "$UAPI" --output=json SubDomain addsubdomain domain="$SUB_SLUG" rootdomain="$MAIN_DOMAIN" dir="/public_html/$SUB_SLUG" >/dev/null 2>&1; then
        echo "Created subdomain: $SUB_SLUG.$MAIN_DOMAIN"
      else
        echo "NOTE: could not create the subdomain automatically."
        echo "      In cPanel open Domains -> Create A New Domain -> subdomain '$SUB_SLUG'."
      fi
    fi
  fi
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
echo "Second pharmacy: https://$SUB_SLUG.<your domain>/  (sign in with admin / admin123)"
