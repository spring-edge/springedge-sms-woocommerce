#!/usr/bin/env bash
# Bring up the rig, install WordPress + WooCommerce, activate the plugin, point it at the mock.
set -euo pipefail
cd "$(dirname "$0")"
wpcli() { echo "+ wp $*" >&2; docker compose run --rm -T cli wp "$@" 2>&1 | { grep -v -E '^ Container' || true; }; }
docker compose up -d
until curl -s -o /dev/null http://127.0.0.1:${WP_PORT:-8089}/; do sleep 2; done
sleep 5
wpcli core install --url=http://localhost:${WP_PORT:-8089} --title=SmsTest --admin_user=admin --admin_password=admin --admin_email=a@example.test --skip-email
wpcli plugin install woocommerce --activate
# Activate, then check: right after the WooCommerce install the first activation sometimes does not stick.
for i in 1 2 3 4 5; do
  wpcli plugin activate springedge-sms
  docker compose run --rm -T cli wp plugin is-active springedge-sms >/dev/null 2>&1 && break
  sleep 3
done
docker compose run --rm -T cli wp plugin is-active springedge-sms >/dev/null 2>&1 || { echo "springedge-sms did not activate" >&2; exit 1; }
wpcli option update springedge_sms_service_url http://mock:4011
wpcli option update springedge_sms_api_key test-key >/dev/null
wpcli option update springedge_sms_sender_id SPREDG
wpcli option update woocommerce_currency INR >/dev/null
wpcli option update woocommerce_default_country IN:DL >/dev/null
wpcli option update woocommerce_cod_settings '{"enabled":"yes","title":"Cash on delivery"}' --format=json >/dev/null
PID=$(wpcli wc product create --user=admin --name=Mug --type=simple --regular_price=499 --porcelain | tr -d '\r')
CID=$(wpcli post create --post_type=page --post_status=publish --post_title='Classic checkout' --post_content='[woocommerce_checkout]' --porcelain | tr -d '\r')
printf 'PRODUCT_ID=%s\nCLASSIC_PAGE_ID=%s\n' "$PID" "$CID" > .fixtures.env
cat .fixtures.env
echo "ready: http://localhost:${WP_PORT:-8089}/wp-admin (admin/admin); mock log: curl localhost:4011/__log"
