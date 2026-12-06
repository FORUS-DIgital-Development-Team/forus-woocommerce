#!/usr/bin/env bash
# Run on a disposable Linux Docker host. Only the private Docker network serves the shop.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
plugin="$(cd "$here/../../wordpress/forus-identity" && pwd)"
run=$(mktemp -d)
net="forus-pilot-${RANDOM}-$$"
shop="$net-shop"
idp="$net-idp"
db="$net-db"
native="$net-native"
cleanup() {
  docker rm -fv "$shop" "$idp" "$db" "$native" >/dev/null 2>&1 || true
  docker network rm "$net" >/dev/null 2>&1 || true
  rm -rf "$run"
}
trap cleanup EXIT
docker network create "$net" >/dev/null
wpimage=wordpress:php8.3-apache
kcimage=quay.io/keycloak/keycloak:26.7.0
dbimage=mariadb:11.4
browserimage=mcr.microsoft.com/playwright:v1.65.2-noble
pids=()
for image in "$wpimage" "$kcimage" "$dbimage" "$browserimage"; do docker pull "$image" > /dev/null & pids+=($!); done
for pid in "${pids[@]}"; do wait "$pid"; done
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -keyout "$run/key.pem" -out "$run/cert.pem" -subj /CN=shop.test -addext 'subjectAltName=DNS:shop.test,DNS:identity.test,DNS:pilot.test' >/dev/null 2>&1
secret=$(openssl rand -hex 32)
pw=$(openssl rand -hex 16)
dbpass=$(openssl rand -hex 16)
sed -e "s/CLIENTSECRET/$secret/g" -e "s/SHOPPERPASSWORD/$pw/g" "$here/realm.json" > "$run/realm.json"
docker run -d --name "$db" --network "$net" --network-alias database -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=shop -e MARIADB_USER=shop -e MARIADB_PASSWORD="$dbpass" "$dbimage" >/dev/null
docker create --name "$idp" --network "$net" --network-alias identity.test -e KC_HOSTNAME=https://identity.test:8443 "$kcimage" start-dev --import-realm --https-certificate-file=/tmp/cert.pem --https-certificate-key-file=/tmp/key.pem >/dev/null
chmod 644 "$run/key.pem"
docker cp "$run/key.pem" "$idp:/tmp/key.pem"; docker cp "$run/cert.pem" "$idp:/tmp/cert.pem"
docker cp "$here/import" "$idp:/opt/keycloak/data/"
docker cp "$run/realm.json" "$idp:/opt/keycloak/data/import/forus.json"
docker start "$idp" >/dev/null
docker run -d --name "$shop" --network "$net" --network-alias shop.test -e WORDPRESS_DB_HOST=database -e WORDPRESS_DB_NAME=shop -e WORDPRESS_DB_USER=shop -e WORDPRESS_DB_PASSWORD="$dbpass" -e SHOP_SECRET="$secret" -e WORDPRESS_CONFIG_EXTRA="define('WP_ENVIRONMENT_TYPE','staging'); define('FORUS_WP_DEVICE_SIGNIN',true); define('FORUS_WP_STAGING_ISSUER','https://identity.test:8443/realms/forus'); define('FORUS_WP_CLIENT_ID','pilot-shop'); define('FORUS_WP_CLIENT_SECRET',getenv('SHOP_SECRET')); define('DISABLE_WP_CRON',true);" "$wpimage" >/dev/null
for i in {1..60}; do docker exec "$shop" test -f /var/www/html/wp-config.php && break; sleep 1; done
docker cp "$run/key.pem" "$shop:/etc/ssl/private/ssl-cert-snakeoil.key"; docker cp "$run/cert.pem" "$shop:/etc/ssl/certs/ssl-cert-snakeoil.pem"
docker exec "$shop" sh -ec 'a2enmod ssl rewrite >/dev/null; a2ensite default-ssl >/dev/null; apache2ctl graceful'
docker exec "$shop" mkdir -p /var/www/html/wp-content/mu-plugins
docker cp "$here/tls.php" "$shop:/var/www/html/wp-content/mu-plugins/pilot.php"
docker cp "$plugin" "$shop:/var/www/html/wp-content/plugins/forus-identity"
docker exec "$shop" sh -ec 'curl -fsSL --retry 3 https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /tmp/wp; chmod +x /tmp/wp; php -l wp-content/plugins/forus-identity/device-signin.php'
wp() { docker exec "$shop" php /tmp/wp --allow-root "$@"; }
for i in {1..60}; do docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break; sleep 1; done
wp core install --url=https://shop.test --title='FORUS Pilot Shop' --admin_user=pilotowner --admin_password="$(openssl rand -hex 24)" --admin_email=owner@example.test --skip-email
wp plugin install woocommerce daggerhart-openid-connect-generic --activate
wp --skip-plugins=woocommerce plugin activate forus-identity
wp plugin is-active forus-identity
docker cp "$here/seed.php" "$shop:/tmp/seed.php"
wp eval-file /tmp/seed.php
product=$(wp post list --post_type=product --field=ID | head -1)
checkout=$(wp eval 'echo wc_get_checkout_url();')
printf 'Testing checkout %s, product %s\n' "$checkout" "$product"
member_token=
if [[ -n "${APP_PILOT_SERVICE:-}" ]]; then
  shop_token=$(openssl rand -hex 32)
  member_token=$(openssl rand -hex 32)
  subject='61a076e7-d7c8-4e3f-ad5b-06c21ef0edfa'
  docker create --name "$native" --network "$net" --network-alias pilot.test -e APP_ENV=staging \
    -e FORUS_SHOP_SIGNIN_PILOT=1 -e FORUS_SHOP_PILOT_HOST=shop.test -e FORUS_SHOP_PILOT_SECRET="$shop_token" \
    -e FORUS_SHOP_PILOT_ISSUER=https://identity.test:8443/realms/forus -e FORUS_SHOP_PILOT_SUBJECTS="$subject" \
    -e SYNTHETIC_MEMBER="$member_token" -e PILOT_SUB="$subject" "$browserimage" \
    bash -ec 'cd /tmp; npm install --silent --no-fund --no-audit express@5; node --experimental-strip-types native-fixture.mjs' >/dev/null
  docker cp "$run/key.pem" "$native:/tmp/key.pem"
  docker cp "$run/cert.pem" "$native:/tmp/cert.pem"
  docker cp "$APP_PILOT_SERVICE" "$native:/tmp/shop-signin-pilot.ts"
  docker cp "$here/native-fixture.mjs" "$native:/tmp/native-fixture.mjs"
  docker start "$native" >/dev/null
  wp config set FORUS_WP_APP_SIGNIN_ORIGIN 'https://pilot.test' --quiet
  wp config set FORUS_WP_APP_SIGNIN_SECRET "$shop_token" --quiet
  for i in {1..60}; do
    docker exec "$shop" curl -fsS --cacert /etc/ssl/certs/ssl-cert-snakeoil.pem https://pilot.test/shop-sign-in >/dev/null 2>&1 && break
    sleep 1
  done
  docker exec "$shop" curl -fsS --cacert /etc/ssl/certs/ssl-cert-snakeoil.pem https://pilot.test/shop-sign-in >/dev/null
fi
for i in {1..90}; do
  [[ $(docker inspect --format '{{.State.Running}}' "$idp") = true ]] || break
  docker exec "$shop" curl -fsS --cacert /etc/ssl/certs/ssl-cert-snakeoil.pem https://identity.test:8443/realms/forus/.well-known/openid-configuration >/dev/null 2>&1 && break
  sleep 1
done
docker exec "$shop" curl -fsS --cacert /etc/ssl/certs/ssl-cert-snakeoil.pem https://identity.test:8443/realms/forus/.well-known/openid-configuration >/dev/null || { docker logs --tail 25 "$idp"; exit 1; }
runner=$(docker create --network "$net" --shm-size=1g -e PW="$pw" -e PRODUCT="$product" -e CHECKOUT="$checkout" -e SYNTHETIC_MEMBER="$member_token" "$browserimage" bash -ec 'cd /tmp; npm install --silent --no-audit --no-fund playwright@1.65.2 jsqr@1.4.0 pngjs@7; node pilot.cjs')
docker cp "$here/browser.cjs" "$runner:/tmp/pilot.cjs"
docker start -a "$runner" || true
rc=$(docker inspect --format '{{.State.ExitCode}}' "$runner")
if [[ -n "${PILOT_EVIDENCE:-}" ]]; then
  mkdir -p "$PILOT_EVIDENCE"
  docker cp "$runner:/tmp/evidence/." "$PILOT_EVIDENCE/" || true
fi
docker rm -v "$runner" >/dev/null
test "$rc" = 0
wp eval 'if ( wc_get_orders(array("limit"=>1,"status"=>array("wc-processing","wc-completed","wc-pending","wc-on-hold"))) ) { exit(1); } echo "PASS no order submitted\n";'
