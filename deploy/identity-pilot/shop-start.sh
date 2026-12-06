#!/usr/bin/env bash
set -eu
cd /var/www/html
if [ ! -f wp-load.php ]; then
  cp -a /usr/src/wordpress/. /var/www/html/
fi
wp() { /usr/local/bin/wp --allow-root "$@"; }
if [ ! -f /var/lib/mysql/mysql/user.frm ]; then
  mariadb-install-db --user=mysql --skip-test-db >/dev/null
fi
mkdir -p /run/mysqld
chown mysql:mysql /run/mysqld
mariadbd --user=mysql --skip-networking --socket=/run/mysqld/mysqld.sock --innodb-buffer-pool-size=64M &
for i in {1..45}; do
  mariadb-admin ping --silent >/dev/null 2>&1 && break
  sleep 1
done
if ! wp core is-installed >/dev/null 2>&1; then
  dbpass=$(openssl rand -hex 24)
  mariadb -e "CREATE DATABASE IF NOT EXISTS shop; CREATE OR REPLACE USER 'shop'@'localhost' IDENTIFIED BY '$dbpass'; GRANT ALL ON shop.* TO 'shop'@'localhost';"
  wp config create --force --dbname=shop --dbuser=shop --dbpass="$dbpass" --dbhost=localhost:/run/mysqld/mysqld.sock --skip-check --extra-php <<'PHP'
$_SERVER['HTTPS'] = 'on';
define('WP_ENVIRONMENT_TYPE', 'staging');
define('FORUS_WP_DEVICE_SIGNIN', true);
define('FORUS_WP_STAGING_ISSUER', getenv('PILOT_ISSUER'));
define('FORUS_WP_CLIENT_ID', 'forus-shop-pilot-wordpress');
define('FORUS_WP_CLIENT_SECRET', getenv('PILOT_CLIENT_SECRET'));
define('FORUS_WP_APP_SIGNIN_ORIGIN', getenv('PILOT_API_ORIGIN'));
define('FORUS_WP_APP_SIGNIN_SECRET', getenv('FORUS_SHOP_PILOT_SECRET'));
define('DISALLOW_FILE_MODS', true);
define('DISABLE_WP_CRON', true);
PHP
  wp core install --url="$PILOT_SHOP_ORIGIN" --title='FORUS Staging Shop' --admin_user=pilot-owner --admin_password="$(openssl rand -hex 32)" --admin_email=owner@example.test --skip-email
  wp plugin activate woocommerce daggerhart-openid-connect-generic
  wp --skip-plugins=woocommerce plugin activate forus-identity
  wp eval-file /opt/seed.php
fi
chown -R www-data:www-data /var/www/html/wp-content/uploads
chmod 640 wp-config.php
chgrp www-data wp-config.php
exec apache2-foreground
