#!/usr/bin/env bash
# PHPCS (WordPress-Extra + PHPCompatibilityWP) inside the official wordpress:php8.2-apache image.
set -euo pipefail
cd "$(dirname "$0")/.."
docker run --rm -v "$PWD/springedge-sms:/plugin:ro" wordpress:php8.2-apache bash -c '
  set -e; apt-get update -qq >/dev/null 2>&1 && apt-get install -y -qq unzip git >/dev/null 2>&1
  php -r "copy(\"https://getcomposer.org/installer\",\"/tmp/i.php\");" && php /tmp/i.php --install-dir=/usr/local/bin --filename=composer >/dev/null
  export COMPOSER_ALLOW_SUPERUSER=1
  composer global config --no-plugins allow-plugins.dealerdirect/phpcodesniffer-composer-installer true >/dev/null
  composer global require -q wp-coding-standards/wpcs:"^3.0" dealerdirect/phpcodesniffer-composer-installer phpcompatibility/phpcompatibility-wp >/dev/null 2>&1
  /root/.composer/vendor/bin/phpcs -i
  /root/.composer/vendor/bin/phpcs -p --standard=WordPress-Extra --extensions=php --runtime-set testVersion 7.4- --report=full /plugin || true
  echo "--- text domain / i18n check"
  /root/.composer/vendor/bin/phpcs --standard=WordPress --sniffs=WordPress.WP.I18n --runtime-set text_domain springedge-sms --extensions=php /plugin || true
'
