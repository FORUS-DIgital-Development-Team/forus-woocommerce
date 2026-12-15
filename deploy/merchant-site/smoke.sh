#!/usr/bin/env bash
set -Eeuo pipefail
base=${1:-https://shop.forus.digital}
for path in / /wp-login.php /shop/ /cart/ /checkout/; do
  code=$(curl --silent --show-error --location --retry 10 --retry-all-errors --retry-delay 2 --max-time 30 --output /dev/null --write-out '%{http_code}' "$base$path")
  [[ $code == 200 ]] || { echo "FAIL $path HTTP $code"; exit 1; }
  echo "PASS $path"
done
body=$(curl --fail --silent --show-error --max-time 30 "$base/")
grep -q 'Explore FORUS checkout' <<< "$body"
check_referrer() {
  local path=$1 expected=$2 headers policy
  headers=$(curl --silent --show-error --max-time 30 --dump-header - --output /dev/null "$base$path")
  grep -Eq '^HTTP/[^ ]+ (200|410)([[:space:]]|$)' <<< "$headers"
  policy=$(awk 'tolower($1)=="referrer-policy:" {sub(/\r$/, ""); sub(/^[^:]+:[[:space:]]*/, ""); print}' <<< "$headers")
  [[ "$policy" == "$expected" ]] || { echo "FAIL advertising referrer policy"; exit 1; }
}
check_referrer / strict-origin-when-cross-origin
check_referrer '/?forus_product=34' no-referrer
check_referrer '/?forus_click=test.only' no-referrer
check_referrer '/?forus_product=34&forus_shop=disconnected&forus_click=test.only' no-referrer
echo 'PASS advertising links suppress referrers, ordinary pages keep the site policy.'
for path in /wp-config.php /.env /.git/config /xmlrpc.php; do
  code=$(curl --silent --show-error --max-time 30 --output /dev/null --write-out '%{http_code}' "$base$path")
  [[ $code == 404 ]] || { echo "FAIL protected path $path HTTP $code"; exit 1; }
done
echo 'PASS site pages and protected paths. This does not prove provider checkout.'
