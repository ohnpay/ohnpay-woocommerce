#!/bin/sh
# Start a throwaway WordPress with WooCommerce at http://localhost:8099, with a
# small shop in it. `dev/stop.sh` removes everything. Needs only Docker.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
wp="$here/wp.sh"

docker network create ohnpay-woo >/dev/null

docker run -d --name ohnpay-woo-db --network ohnpay-woo \
  -e MARIADB_DATABASE=wordpress -e MARIADB_USER=wordpress -e MARIADB_PASSWORD=wordpress \
  -e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:11 >/dev/null

docker run -d --name ohnpay-woo-web --network ohnpay-woo -p 127.0.0.1:8099:80 \
  --add-host host.docker.internal:host-gateway \
  -v "$here/..":/var/www/html/wp-content/plugins/ohnpay-for-woocommerce \
  -e WORDPRESS_DB_HOST=ohnpay-woo-db -e WORDPRESS_DB_NAME=wordpress \
  -e WORDPRESS_DB_USER=wordpress -e WORDPRESS_DB_PASSWORD=wordpress \
  -e WORDPRESS_DEBUG=1 \
  -e WORDPRESS_CONFIG_EXTRA="define( 'WP_DEBUG_LOG', true ); define( 'WP_DEBUG_DISPLAY', false ); define( 'DISABLE_WP_CRON', true );" \
  wordpress:php8.3-apache >/dev/null

until docker exec ohnpay-woo-db healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do sleep 1; done
until "$wp" core version >/dev/null 2>&1; do sleep 1; done

"$wp" core install --url=http://localhost:8099 --title="OhnPay dev shop" \
  --admin_user=admin --admin_password=admin --admin_email=admin@shop.example --skip-email
"$wp" plugin install woocommerce --activate
"$wp" option update woocommerce_currency THB
"$wp" option update woocommerce_default_country TH:TH-10
"$wp" option update woocommerce_coming_soon no
"$wp" option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
"$wp" wc tool run install_pages --user=admin
"$wp" wc product create --user=admin --name="T-shirt" --type=simple --regular_price=250 \
  --manage_stock=true --stock_quantity=100 --virtual=true
"$wp" rewrite structure '/%postname%/'

# A new WooCommerce sends the next admin request to its setup wizard, and WP-CLI
# would end there without a word: the plugin would stay off and nothing would fail.
"$wp" transient delete _wc_activation_redirect
"$wp" plugin activate ohnpay-for-woocommerce
"$wp" plugin is-active ohnpay-for-woocommerce
