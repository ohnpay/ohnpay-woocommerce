#!/bin/sh
# Stop a release whose tag is not on main or does not name the plugin's version:
# dev/check-tag.sh v0.1.0 origin/main
set -eu

root="$(cd "$(dirname "$0")/.." && pwd)"
version="$(sed -n 's/^ \* Version: //p' "$root/ohnpay-for-woocommerce.php")"

if [ "$1" != "v$version" ]; then
  echo "The tag is $1, but the plugin's version is $version" >&2
  exit 1
fi
if ! git -C "$root" merge-base --is-ancestor HEAD "$2"; then
  echo "This commit is not on $2" >&2
  exit 1
fi
