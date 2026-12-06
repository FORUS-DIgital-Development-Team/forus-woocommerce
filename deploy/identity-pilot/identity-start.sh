#!/usr/bin/env bash
set -eu
mkdir -p /opt/keycloak/data/import
# All three replacements are generated hexadecimal or a fixed HTTPS hostname.
[[ "$PILOT_PASSWORD" =~ ^[a-f0-9]{32}$ && "$PILOT_CLIENT_SECRET" =~ ^[a-f0-9]{64}$ ]]
[[ "$PILOT_SHOP_ORIGIN" =~ ^https://[a-z0-9.-]+$ ]]
sed -e "s/PILOTPASSWORD/$PILOT_PASSWORD/g" -e "s/PILOTCLIENTSECRET/$PILOT_CLIENT_SECRET/g" \
    -e "s#PILOTSHOPORIGIN#$PILOT_SHOP_ORIGIN#g" /opt/keycloak/pilot-realm.json > /opt/keycloak/data/import/forus.json
exec /opt/keycloak/bin/kc.sh start --http-enabled=true --http-port="${PORT:-8080}" --proxy-headers=xforwarded --db=dev-file --import-realm
