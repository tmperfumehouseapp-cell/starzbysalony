#!/usr/bin/env bash
# Auto-deploy for Starz by Salony (website + admin in ONE site folder: / is the shop, /admin/ is the admin).
# Runs on the VPS as the site user, from cron every minute. The git checkout lives OUTSIDE the web folder.
#   website files at the repo root  -> site root        (index.html, collection.html, style.css, common.js, config.js, assets/, data/)
#   admin-app/{admin,backend,public} -> site root /admin /backend /public
# Never touched: config.php, storage/ (cache, sessions, keys), uploads/, cdn/.
set -euo pipefail

REPO_DIR="${REPO_DIR:-$HOME/repos/starzbysalony}"
SITE_DIR="${SITE_DIR:-$HOME/htdocs/www.starzbysalony.com}"
BRANCH="${BRANCH:-main}"
STATE="${STATE:-$HOME/.starz-deployed}"
LOG="${LOG:-$HOME/deploy.log}"

exec 9>"$HOME/.starz-deploy.lock"; flock -n 9 || exit 0      # never run two at once
log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$LOG"; }
command -v rsync >/dev/null || { log "ERROR rsync is not installed"; exit 1; }

cd "$REPO_DIR"
git fetch -q --depth 1 origin "$BRANCH" || { log "ERROR git fetch failed"; exit 1; }
NEW="$(git rev-parse FETCH_HEAD)"
[ "$(cat "$STATE" 2>/dev/null || true)" = "$NEW" ] && exit 0  # nothing new
git reset -q --hard FETCH_HEAD

# a broken PHP file must never go live
bad=0
if [ -d admin-app ]; then
  while IFS= read -r f; do php -l "$f" >/dev/null 2>&1 || { log "SYNTAX ERROR in $f"; bad=1; }; done \
    < <(find admin-app -name '*.php' -not -path '*/config/config.php')
fi
[ "$bad" = 0 ] || { log "deploy of $NEW stopped: syntax error"; exit 1; }

mkdir -p "$SITE_DIR"
CH="--chmod=Dug=rwx,Do=rx,Fug=rw,Fo=r"

# 1) the website (only these names; no --delete at the root, so /admin and /backend are never removed)
rsync -rlc $CH \
  --include='/*.html' --include='/style.css' --include='/common.js' --include='/config.js' \
  --include='/assets/' --include='/assets/***' --include='/data/' --include='/data/***' \
  --exclude='*' ./ "$SITE_DIR/"

# 2) the admin
if [ -d admin-app ]; then
  for d in admin backend public; do
    [ -d "admin-app/$d" ] || continue
    rsync -rlc --delete $CH \
      --exclude 'config.php' --exclude '.env' --exclude '*.pem' --exclude '*.key' \
      --exclude 'storage/' --exclude 'uploads/' --exclude 'cdn/' --filter 'P config/***' \
      "admin-app/$d/" "$SITE_DIR/$d/"
  done
  find "$SITE_DIR/backend/storage/cache/pages" -name '*.cache' -delete 2>/dev/null || true
fi

echo "$NEW" > "$STATE"
log "deployed ${NEW:0:8} ($BRANCH)"
