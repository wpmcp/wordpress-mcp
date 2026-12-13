#!/usr/bin/env bash
#
# Glama build step: turns the cloned repo (/app) into a throwaway WordPress
# site with WPMCP active, so `wp mcp-stdio serve` can answer MCP over stdio.
# Used only by Glama's builder (glama.ai/mcp/servers/wpmcp/wordpress-mcp);
# nothing in the plugin, its tests or its release depends on it.
#
# Site: WordPress at /wp on SQLite (no database server to start), admin user
# "admin" with a random password nobody needs, no network service exposed.
set -euo pipefail

APP="$(cd "$(dirname "$0")/.." && pwd)"
WP_PATH="${WP_PATH:-/wp}"

export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends \
	php-cli php-sqlite3 php-mbstring php-xml php-curl php-zip php-intl \
	composer unzip ca-certificates curl
rm -rf /var/lib/apt/lists/*

# Plugin dependencies (vendor/ is not committed). The private pro/ submodule
# is absent in a plain clone; the free tree boots without it.
cd "$APP"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress

curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
chmod +x /usr/local/bin/wp
wp() { command wp --allow-root --path="$WP_PATH" "$@"; }

wp core download --skip-content
mkdir -p "$WP_PATH/wp-content/plugins"

# SQLite drop-in from the WordPress.org plugin of the same name.
curl -fsSL -o /tmp/sqlite.zip https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
unzip -q /tmp/sqlite.zip -d "$WP_PATH/wp-content/plugins"
rm /tmp/sqlite.zip
SQLITE_DIR="$WP_PATH/wp-content/plugins/sqlite-database-integration"
sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQLITE_DIR#" \
	-e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
	"$SQLITE_DIR/db.copy" > "$WP_PATH/wp-content/db.php"

wp config create --dbname=wordpress --dbuser=unused --dbpass=unused --skip-check
wp core install --url=http://localhost --title="WPMCP on Glama" \
	--admin_user=admin --admin_password="$(head -c 24 /dev/urandom | base64)" \
	--admin_email=admin@example.com --skip-email

ln -s "$APP" "$WP_PATH/wp-content/plugins/wpmcp"
wp plugin activate wpmcp

# Smoke check at build time: the command must exist.
wp help mcp-stdio serve > /dev/null
