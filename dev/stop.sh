#!/bin/sh
# Remove the development site and everything in it.
docker rm -f -v ohnpay-woo-web ohnpay-woo-db >/dev/null 2>&1
docker network rm ohnpay-woo >/dev/null 2>&1
exit 0
