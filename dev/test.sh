#!/bin/sh
# Run the tests in the development site that dev/setup.sh started.
exec docker run --rm --user 33:33 --volumes-from ohnpay-woo-web --network ohnpay-woo \
  -e WORDPRESS_DB_HOST=ohnpay-woo-db -e WORDPRESS_DB_NAME=wordpress \
  -e WORDPRESS_DB_USER=wordpress -e WORDPRESS_DB_PASSWORD=wordpress \
  -w /var/www/html/wp-content/plugins/ohnpay-for-woocommerce \
  wordpress:cli-php8.3 php -d memory_limit=512M vendor/bin/phpunit --do-not-cache-result "$@"
