#!/bin/sh
# Builds dist/springedge-sms-<version>.zip, the same zip that is uploaded to WordPress.org.
set -e
cd "$(dirname "$0")"
VERSION=$(sed -n 's/^ \* Version:[[:space:]]*//p' springedge-sms/springedge-sms.php | head -1)
rm -rf dist && mkdir -p dist
zip -qrX "dist/springedge-sms-$VERSION.zip" springedge-sms -x '*.DS_Store'
unzip -l "dist/springedge-sms-$VERSION.zip"
