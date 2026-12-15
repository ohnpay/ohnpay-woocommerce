#!/bin/sh
# Build dist/ohnpay-for-woocommerce.zip, ready to install. Needs only Docker and
# a `composer install`: the zip gets the copy of the SDK that is in vendor/.
set -eu

root="$(cd "$(dirname "$0")/.." && pwd)"
mkdir -p "$root/dist"
rm -f "$root/dist/ohnpay-for-woocommerce.zip"

docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer \
  -v "$root":/plugin:ro -v "$root/dist":/dist composer:2 php /plugin/dev/build.php /plugin /dist

# The oldest PHP the plugin supports must be able to read every file.
docker run --rm -v "$root/dist":/dist:ro php:7.4-cli-alpine sh -c \
  'cd /tmp && unzip -q /dist/ohnpay-for-woocommerce.zip && find . -name "*.php" -print0 | xargs -0 -n1 php -l >/dev/null'

echo "Built dist/ohnpay-for-woocommerce.zip"
