#!/usr/bin/env bash
# Run from the repository root with a local PHPUnit 13 PHAR.
set -euo pipefail

phar=${1:?Pass the path to phpunit-13.phar}
test -f "$phar"
make appstore
container=$(docker run --rm -d --network none --add-host oauth.example.org:127.0.0.1 \
  --add-host eapi.pcloud.com:127.0.0.1 -e SQLITE_DATABASE=nc \
  -e NEXTCLOUD_ADMIN_USER=review -e NEXTCLOUD_ADMIN_PASSWORD=offline-test nextcloud:35-apache)
trap 'docker stop "$container" >/dev/null' EXIT
occ() { docker exec -u www-data "$container" php occ "$@"; }
for attempt in {1..90}; do
  if occ status 2>/dev/null | grep 'installed: true' >/dev/null; then
    break
  fi
  sleep 2
done
occ status | grep 'installed: true'
app=/var/www/html/custom_apps/externalstoragepcloud
docker cp build/artifacts/externalstoragepcloud.tar.gz "$container:/tmp/app.tar.gz"
docker exec "$container" tar xzf /tmp/app.tar.gz -C /var/www/html/custom_apps
docker cp tests "$container:$app/"
docker cp "$phar" "$container:/tmp/phpunit.phar"
occ app:enable files_external
occ app:enable externalstoragepcloud
occ files_external:backends | grep 'identifier: pcloud$'
# Exercise real admin routes, CSRF and the settings template before the PHPUnit suite.
docker exec "$container" sh -eu -c '
  page=http://localhost/index.php/settings/admin/externalstorages
  endpoint=http://localhost/index.php/apps/externalstoragepcloud/settings/worker
  admin() { curl -fsS -b /tmp/cookies -c /tmp/cookies -u review:offline-test "$@"; }
  admin "$page" >/tmp/settings
  grep -q "pcloud-worker-form" /tmp/settings
  for url in https://oauth.example.org ""; do
    token=$(grep -o "data-requesttoken=\"[^\"]*\"" /tmp/settings | head -1 | cut -d\" -f2)
    test -n "$token"
    admin -H "requesttoken: $token" --data-urlencode "url=$url" "$endpoint" >/dev/null
    admin "$page" >/tmp/settings
    if test -n "$url"; then
      grep -q "https://oauth.example.org/callback" /tmp/settings
      grep -q "/oauth/start" /tmp/settings
      ! grep -q "pcloud-client-secret" /tmp/settings
    else
      grep -q "pcloud-client-secret" /tmp/settings
    fi
  done
  echo "Worker configuration and direct OAuth settings verified"
'
docker exec -u www-data -e PCLOUD_DISPOSABLE_INSTANCE=1 "$container" \
  php /tmp/phpunit.phar -c "$app/tests/phpunit.xml" --display-all-issues
docker exec -e PCLOUD_DISPOSABLE_INSTANCE=1 "$container" bash "$app/tests/pairing.sh"
