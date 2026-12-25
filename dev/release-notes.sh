#!/bin/sh
# Print the notes of a release, with its changes from readme.txt: dev/release-notes.sh 0.1.0
set -eu

root="$(cd "$(dirname "$0")/.." && pwd)"
changes="$(awk -v heading="= $1 =" '$0 == heading { found = 1; next } found && /^=/ { exit } found' "$root/readme.txt")"
if [ -z "$changes" ]; then
  echo "readme.txt has no changelog for $1" >&2
  exit 1
fi

cat <<NOTES
$changes

## Install

Download \`ohnpay-for-woocommerce.zip\` below, not "Source code". In wp-admin, open Plugins > Add New > Upload Plugin, choose the zip without unpacking it, then activate it. To update, upload the new zip the same way.
NOTES
