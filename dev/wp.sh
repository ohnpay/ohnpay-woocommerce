#!/bin/sh
# Run WP-CLI in the development site: dev/wp.sh plugin list
exec docker run --rm -i --user 33:33 --volumes-from ohnpay-woo-web --network ohnpay-woo \
  --add-host host.docker.internal:host-gateway \
  -e WORDPRESS_DB_HOST=ohnpay-woo-db -e WORDPRESS_DB_NAME=wordpress \
  -e WORDPRESS_DB_USER=wordpress -e WORDPRESS_DB_PASSWORD=wordpress \
  wordpress:cli-php8.3 php -d memory_limit=512M /usr/local/bin/wp "$@"
