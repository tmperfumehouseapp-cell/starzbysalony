#!/usr/bin/env bash
# Auto-deploy for the Starz admin. Runs on the VPS as the admin site user, from cron every minute.
# It pulls the repo into its own checkout (NOT inside any web folder) and copies only admin-app/ into the
# admin site folder. It never touches config.php, storage/ (cache, sessions, keys), uploads/ or cdn/.
set -euo pipefail

REPO_DIR="${REPO_DIR:-$HOME/repos/starzbysalony}"
SITE_DIR="${SITE_DIR:-$HOME/htdocs/admin.starzbysalony.com}"
BRANCH="${BRANCH:-main}"
STATE="${STATE:-$HOME/.starz-admin-deployed}"
LOG="${LOG:-$HOME/deploy-admin.log}"

exec 9>"$HOME/.starz-admin-deploy.lock"; flock -n 9 || exit 0     # never run two at once

log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$LOG"; }
command -v rsync >/dev/null || { log "ERROR rsync is not installed"; exit 1; }

cd "$REPO_DIR"
git fetch -q --depth 1 origin "$BRANCH" || { log "ERROR git fetch failed"; exit 1; }
NEW="$(git rev-parse FETCH_HEAD)"
[ "$(cat "$STATE" 2>/dev/null || true)" = "$NEW" ] && exit 0      # nothing new

git reset -q --hard FETCH_HEAD

# a broken PHP file must never go live
bad=0
while IFS= read -r f; do php -l "$f" >/dev/null 2>&1 || { log "SYNTAX ERROR in $f"; bad=1; }; done \
  < <(find admin-app -name '*.php' -not -path '*/config/config.php')
[ "$bad" = 0 ] || { log "deploy of $NEW stopped: syntax error"; exit 1; }

mkdir -p "$SITE_DIR"
rsync -rlc --delete \
  --exclude 'config.php' --exclude '.env' --exclude '*.pem' --exclude '*.key' \
  --exclude 'storage/' --exclude 'uploads/' --exclude 'cdn/' \
  --filter 'P config/***' \
  --chmod=Dug=rwx,Do=rx,Fug=rw,Fo=r \
  admin-app/ "$SITE_DIR/"

find "$SITE_DIR/backend/storage/cache/pages" -name '*.cache' -delete 2>/dev/null || true
echo "$NEW" > "$STATE"
log "deployed ${NEW:0:8} ($BRANCH)"
