#!/usr/bin/env bash
# ONE-TIME setup on the VPS. Run as the SITE user of starzbysalony.com (the CloudPanel PHP site), AFTER creating
# an empty MySQL database + user for it in CloudPanel. Passwords are typed here, never in chat or GitHub.
# It also replaces the old "git pull" cron: after this, ops/deploy.sh puts website + admin live every minute.
set -euo pipefail

REPO_URL="${REPO_URL:-https://github.com/tmperfumehouseapp-cell/starzbysalony.git}"
REPO_DIR="${REPO_DIR:-$HOME/repos/starzbysalony}"
SITE_DIR="${SITE_DIR:-$HOME/htdocs/www.starzbysalony.com}"
BRANCH="${BRANCH:-main}"
SITE_URL="${SITE_URL:-https://www.starzbysalony.com}"
BRAND_NAME="${BRAND_NAME:-Starz by Salony}"

for t in git php mysql rsync flock; do command -v "$t" >/dev/null || { echo "Missing tool: $t"; exit 1; }; done
[ -n "${DB_HOST:-}" ] || DB_HOST=localhost
[ -n "${DB_NAME:-}" ] || read -r -p "Database name: " DB_NAME
[ -n "${DB_USER:-}" ] || read -r -p "Database user: " DB_USER
[ -n "${DB_PASS:-}" ] || { read -r -s -p "Database password (typing is hidden): " DB_PASS; echo; }

# check the database details NOW, before anything is written (a typo here must not leave a wrong config behind)
case "$DB_NAME$DB_USER" in *[!A-Za-z0-9_.-]*) echo "The database name/user may only have letters, numbers, _ . -  (looks like a wrong paste). Run again."; exit 1;; esac
MYSQL_PWD="$DB_PASS" mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" -e 'SELECT 1' >/dev/null 2>&1 \
  || { echo "Cannot open database '$DB_NAME' with user '$DB_USER'. Check the name, user and password in CloudPanel > Databases, then run again."; exit 1; }
echo "Database OK."

echo "1/6 Getting the code (outside the web folder)..."
mkdir -p "$(dirname "$REPO_DIR")"
[ -d "$REPO_DIR/.git" ] || git clone -q --depth 1 -b "$BRANCH" "$REPO_URL" "$REPO_DIR"
[ -f "$REPO_DIR/ops/deploy.sh" ] || { echo "ops/deploy.sh is not on branch $BRANCH yet."; exit 1; }

echo "2/6 Moving the old git copy out of the web folder (files stay)..."
mkdir -p "$SITE_DIR"
if [ -d "$SITE_DIR/.git" ]; then mv "$SITE_DIR/.git" "$HOME/old-website-git-$(date +%Y%m%d%H%M%S)"; echo "    done."; else echo "    nothing to move."; fi

echo "3/6 Copying website + admin into $SITE_DIR ..."
cp "$REPO_DIR/ops/deploy.sh" "$HOME/deploy.sh"; chmod 700 "$HOME/deploy.sh"
REPO_DIR="$REPO_DIR" SITE_DIR="$SITE_DIR" BRANCH="$BRANCH" "$HOME/deploy.sh"
[ -f "$SITE_DIR/admin/login.html" ] || { echo "Copy failed: see ~/deploy.log"; exit 1; }

echo "4/6 Writing the private config (config.php, readable only by this site)..."
CFG="$SITE_DIR/backend/config/config.php"
if [ -f "$CFG" ]; then echo "    config.php already exists, kept."; else
  mkdir -p "$SITE_DIR/backend/config" "$SITE_DIR/backend/storage"
  KEY="$(php -r 'echo bin2hex(random_bytes(20));')"
  DB_HOST="$DB_HOST" DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" KEY="$KEY" \
  SITE_URL="$SITE_URL" BRAND_NAME="$BRAND_NAME" CFG="$CFG" SAMPLE="$SITE_DIR/backend/config/config.sample.php" \
  php -r '
    $c = require getenv("SAMPLE");
    $c["app"]["name"] = getenv("BRAND_NAME");
    $c["app"]["url"] = getenv("SITE_URL");
    $c["app"]["debug"] = false;
    $c["app"]["noindex"] = true;
    $c["app"]["health_key"] = getenv("KEY");
    $c["db"]["host"] = getenv("DB_HOST");
    $c["db"]["name"] = getenv("DB_NAME");
    $c["db"]["user"] = getenv("DB_USER");
    $c["db"]["pass"] = getenv("DB_PASS");
    file_put_contents(getenv("CFG"), "<?php\nreturn " . var_export($c, true) . ";\n");'
  chmod 600 "$CFG"
  echo "$KEY" > "$HOME/.starz-setup-key"; chmod 600 "$HOME/.starz-setup-key"
fi

echo "5/6 Creating the database tables..."
EXISTING="$(MYSQL_PWD="$DB_PASS" mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" -N -e 'SHOW TABLES' | wc -l)"
if [ "$EXISTING" -gt 0 ]; then echo "    database already has $EXISTING tables, left as it is."; else
  MYSQL_PWD="$DB_PASS" mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" < "$SITE_DIR/backend/database/schema.sql"
  echo "    tables created."
fi

echo "6/6 Auto-deploy every minute (replaces the old git pull)..."
LINE="* * * * * BRANCH=$BRANCH REPO_DIR=$REPO_DIR SITE_DIR=$SITE_DIR $HOME/deploy.sh"
( crontab -l 2>/dev/null | grep -v 'deploy.sh' | grep -v 'git pull' || true; echo "$LINE" ) | crontab -

echo
echo "DONE."
echo "Admin login setup:  $SITE_URL/admin/setup.html"
echo "Setup key (one time, to create the owner login):  $(cat "$HOME/.starz-setup-key")"
