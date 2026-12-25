#!/usr/bin/env bash
# End-to-end test for uptouch-dispatch: a real WordPress on PHP's own server,
# with a stand-in for the Resend API. Sends no email.
# Usage: tests/uptouch-dispatch/run.sh [sqlite|mysql]
# mysql expects an empty database "wp" at 127.0.0.1:3306, user root, password root.
set -euo pipefail

DB="${1:-sqlite}"
WP_TAG="${WP_TAG:-7.1.5}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
HERE="$ROOT/tests/uptouch-dispatch"
WORK="$(mktemp -d)"
trap 'kill $(jobs -p) 2>/dev/null || true; rm -rf "$WORK"' EXIT
cd "$WORK"

git -c advice.detachedHead=false clone -q --depth 1 --branch "$WP_TAG" https://github.com/WordPress/WordPress.git wp
cp "$HERE/router.php" "$HERE/test.py" "$HERE/mock.py" .
cp -r "$ROOT/plugins/uptouch-dispatch" wp/wp-content/plugins/

if [ "$DB" = sqlite ]; then
  git clone -q --depth 1 https://github.com/WordPress/sqlite-database-integration.git sq
  # -L: the plugin links to a sibling package.
  cp -rL sq/packages/plugin-sqlite-database-integration wp/wp-content/plugins/sqlite-database-integration
  cp wp/wp-content/plugins/sqlite-database-integration/db.copy wp/wp-content/db.php
fi

cat > wp/wp-config.php <<'PHP'
<?php
define( 'DB_NAME', 'wp' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', 'root' );
define( 'DB_HOST', '127.0.0.1' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $k ) {
	define( $k, 'test-only' );
}
$table_prefix = 'wp_';
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', '127.0.0.1' );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP
mkdir -p wp/wp-content/mu-plugins
cat > wp/wp-content/mu-plugins/test.php <<'PHP'
<?php
add_filter( 'updp_api_base', function () { return 'http://127.0.0.1:9100'; } );
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'updp_import_pause', '__return_zero' );
// Lets the tests be several visitors, and lower the site-wide limit.
add_filter( 'updp_client_ip', function ( $ip ) { return $_SERVER['HTTP_X_TEST_IP'] ?? $ip; } );
add_filter( 'updp_signup_emails_per_hour', function ( $n ) { return get_option( 'test_site_limit', $n ); } );
PHP
cat > install.php <<'PHP'
<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1:9000';
define( 'WP_INSTALLING', true );
require __DIR__ . '/wp/wp-load.php';
require ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_install( 'FluideMinds', 'admin', 'admin@example.com', true, '', 'testpass123' );
update_option( 'siteurl', 'http://127.0.0.1:9000' );
update_option( 'home', 'http://127.0.0.1:9000' );
update_option( 'timezone_string', 'Africa/Lagos' );
$result = activate_plugin( 'uptouch-dispatch/uptouch-dispatch.php' );
if ( is_wp_error( $result ) ) {
	fwrite( STDERR, $result->get_error_message() . "\n" );
	exit( 1 );
}
PHP
php install.php

python3 mock.py > mock.log 2>&1 &
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:9000 -t wp router.php > php.log 2>&1 &
sleep 2
echo "== WordPress $WP_TAG on $DB, PHP $(php -r 'echo PHP_VERSION;')"
python3 test.py || { grep -v 'wp_version_check\|wp_update_' wp/wp-content/debug.log | tail -20; exit 1; }
if grep -E 'uptouch-dispatch|Fatal error' wp/wp-content/debug.log; then
  echo "FAIL PHP reported the problems above"; exit 1
fi
