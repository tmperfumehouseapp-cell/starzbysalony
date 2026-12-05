#!/usr/bin/env bash
# ONE-TIME setup of the Starz admin on the VPS. Run as the admin site user (CloudPanel site for
# admin.starzbysalony.com, PHP 8.x) AFTER creating an empty MySQL database + user in CloudPanel.
# Passwords are typed here on the server. They never go to chat or GitHub.
set -euo pipefail

REPO_URL="${REPO_URL:-https://github.com/tmperfumehouseapp-cell/starzbysalony.git}"
REPO_DIR="${REPO_DIR:-$HOME/repos/starzbysalony}"
SITE_DIR="${SITE_DIR:-$HOME/htdocs/admin.starzbysalony.com}"
BRANCH="${BRANCH:-main}"
ADMIN_URL="${ADMIN_URL:-https://admin.starzbysalony.com}"
BRAND_NAME="${BRAND_NAME:-Starz by Salony}"

for t in git php mysql rsync flock; do command -v "$t" >/dev/null || { echo "Missing tool: $t"; exit 1; }; done

[ -n "${DB_HOST:-}" ] || DB_HOST=localhost
[ -n "${DB_NAME:-}" ] || read -r -p "Database name: " DB_NAME
[ -n "${DB_USER:-}" ] || read -r -p "Database user: " DB_USER
[ -n "${DB_PASS:-}" ] || { read -r -s -p "Database password (typing is hidden): " DB_PASS; echo; }

echo "1/5 Getting the code..."
mkdir -p "$(dirname "$REPO_DIR")"
[ -d "$REPO_DIR/.git" ] || git clone -q --depth 1 -b "$BRANCH" "$REPO_URL" "$REPO_DIR"

echo "2/5 Copying the admin into $SITE_DIR ..."
mkdir -p "$SITE_DIR"
cp "$REPO_DIR/ops/deploy-admin.sh" "$HOME/deploy-admin.sh"; chmod 700 "$HOME/deploy-admin.sh"
REPO_DIR="$REPO_DIR" SITE_DIR="$SITE_DIR" BRANCH="$BRANCH" "$HOME/deploy-admin.sh"
rm -f "$HOME/.starz-admin-deployed"     # force the first real copy below if the script exited early
REPO_DIR="$REPO_DIR" SITE_DIR="$SITE_DIR" BRANCH="$BRANCH" "$HOME/deploy-admin.sh"
[ -f "$SITE_DIR/admin/login.html" ] || { echo "Copy failed: see ~/deploy-admin.log"; exit 1; }

echo "3/5 Writing the private config (config.php, only this site can read it)..."
CFG="$SITE_DIR/backend/config/config.php"
if [ -f "$CFG" ]; then echo "    config.php already exists, kept."; else
  mkdir -p "$SITE_DIR/backend/config" "$SITE_DIR/backend/storage"
  KEY="$(php -r 'echo bin2hex(random_bytes(20));')"
  DB_HOST="$DB_HOST" DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASS="$DB_PASS" KEY="$KEY" \
  ADMIN_URL="$ADMIN_URL" BRAND_NAME="$BRAND_NAME" CFG="$CFG" SAMPLE="$SITE_DIR/backend/config/config.sample.php" \
  php -r '
    $c = require getenv("SAMPLE");
    $c["app"]["name"] = getenv("BRAND_NAME");
    $c["app"]["url"] = getenv("ADMIN_URL");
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

echo "4/5 Creating the database tables..."
EXISTING="$(MYSQL_PWD="$DB_PASS" mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" -N -e 'SHOW TABLES' | wc -l)"
if [ "$EXISTING" -gt 0 ]; then echo "    database already has $EXISTING tables, left as it is."; else
  MYSQL_PWD="$DB_PASS" mysql -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" < "$SITE_DIR/backend/database/schema.sql"
  echo "    tables created."
fi

echo "5/5 Turning on auto-deploy (every minute)..."
LINE="* * * * * BRANCH=$BRANCH REPO_DIR=$REPO_DIR SITE_DIR=$SITE_DIR $HOME/deploy-admin.sh"
( crontab -l 2>/dev/null | grep -v 'deploy-admin.sh' || true; echo "$LINE" ) | crontab -

echo
echo "DONE."
echo "Open:  $ADMIN_URL/admin/setup.html"
echo "Setup key (one time, to create the owner login):  $(cat "$HOME/.starz-setup-key")"
