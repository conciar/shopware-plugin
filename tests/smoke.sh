#!/usr/bin/env bash
# Installs dist/ConciarShopware.zip in a real Shopware and uses it against a pretended Conciar
# (tests/conciar.php). Needs Docker. Usage: tests/smoke.sh <dockware image>, for example
#   scripts/build.sh v0.0.0 && tests/smoke.sh dockware/shopware:6.7.17.0
set -euo pipefail

cd "$(dirname "$0")/.."
name="conciar-smoke-$$"
docker run -d --name "$name" "$1" >/dev/null
trap 'docker rm -f "$name" >/dev/null' EXIT
shop() { docker exec -u www-data -w /var/www/html "$name" "$@"; }

for _ in $(seq 90); do
    shop curl -fs -o /dev/null http://localhost/admin && shop mysqladmin ping -h127.0.0.1 -uroot -proot --silent >/dev/null 2>&1 && break
    sleep 2
done

docker cp dist/ConciarShopware.zip "$name:/tmp/plugin.zip"
docker cp tests "$name:/tmp/tests"
docker exec "$name" sh -c 'cd /var/www/html/custom/plugins && unzip -q /tmp/plugin.zip && chown -R www-data ConciarShopware && find ConciarShopware -name "*.php" -print0 | xargs -0 -n1 php -l | grep -v "^No syntax" || true'
shop sh -c 'echo "CONCIAR_API_URL=http://127.0.0.1:8095" >> .env; for f in .env .env.local; do [ ! -f "$f" ] || sed -i "s/^APP_ENV=.*/APP_ENV=prod/" "$f"; done; rm -f var/log/*.log'
docker exec -d -u www-data "$name" php -S 127.0.0.1:8095 /tmp/tests/conciar.php

shop php bin/console cache:clear -q
shop php bin/console plugin:refresh -q
shop php bin/console plugin:install --activate --clearCache -n -q ConciarShopware
shop php bin/console --version
shop php /tmp/tests/smoke.php
shop php bin/console plugin:uninstall -n -q ConciarShopware
shop php /tmp/tests/smoke.php gone

if shop sh -c 'cat var/log/*.log 2>/dev/null | grep -E "ConciarShopware|Conciar\\\\" | grep -E "\.(WARNING|ERROR|CRITICAL)"'; then
    echo "The plugin caused messages in the log (above)." >&2
    exit 1
fi
echo OK
