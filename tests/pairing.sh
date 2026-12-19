#!/usr/bin/env bash
# Run only inside the disposable offline Nextcloud container created by docker.sh.
set -euo pipefail
test "${PCLOUD_DISPOSABLE_INSTANCE:-}" = 1
test -f /.dockerenv
cd /var/www/html
# Test the installed app over HTTPS with a local Worker and pCloud fixture.
mkdir -p /var/www/stub
cat >/var/www/stub/index.php <<'PHP'
<?php
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  exit;
}
$path = $_SERVER['REQUEST_URI'];
$body=json_decode(file_get_contents('php://input'),true);
header('Content-Type: application/json');
$flow=str_repeat('a',64);
if ($path==='/start' && $body['site']==='http://localhost' && isset($body['challenge'])) {
  file_put_contents('/tmp/challenge', $body['challenge']);
  echo json_encode(['flow'=>$flow,'code'=>'ABCD-2345','expires_in'=>300]);
} elseif ($path==='/userinfo' && ($_SERVER['HTTP_AUTHORIZATION']??'')==='Bearer offline-test-token') {
  echo json_encode(['result'=>0,'userid'=>999990060]);
} elseif ($flow===($body['flow']??null) && hash('sha256',$body['verifier'])===file_get_contents('/tmp/challenge')) {
  if ($path==='/cancel') {
    file_put_contents('/tmp/cancelled','yes');
    echo '{"status":"denied"}';
  } else {
    echo file_exists('/tmp/approved') ? '{"status":"connected","locationid":2,"access_token":"offline-test-token"}' : '{"status":"pending"}';
  }
} else http_response_code(400);
PHP
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=oauth.example.org' -addext 'subjectAltName=DNS:oauth.example.org,DNS:eapi.pcloud.com' -keyout /tmp/fixture.key -out /tmp/fixture.crt 2>/dev/null
cat >/etc/apache2/sites-enabled/stub.conf <<'EOF'
<VirtualHost *:443>
DocumentRoot /var/www/stub
ServerName oauth.example.org
ServerAlias eapi.pcloud.com
SSLEngine on
SSLCertificateFile /tmp/fixture.crt
SSLCertificateKeyFile /tmp/fixture.key
FallbackResource /index.php
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
</VirtualHost>
EOF
a2enmod ssl >/dev/null
apachectl graceful
for attempt in {1..15}; do
  if curl -fs --cacert /tmp/fixture.crt -d '{"site":"http://localhost","challenge":"a"}' https://oauth.example.org/start >/dev/null; then
    break
  fi
  sleep 1
done
test -f /tmp/challenge
occ() { su -s /bin/sh www-data -c "php occ $*"; }
occ config:system:set default_certificates_bundle_path --value=/tmp/fixture.crt
occ config:system:set allow_local_remote_servers --value=true --type=boolean
occ config:app:set externalstoragepcloud worker_url --value=https://oauth.example.org

# A regular session is needed to persist the verifier across HTTP requests.
admin() { curl -fsS -b /tmp/admin-session -c /tmp/admin-session "$@"; }
admin http://localhost/login >/tmp/login
token=$(grep -o 'data-requesttoken="[^"]*"' /tmp/login | head -1 | cut -d\" -f2)
test -n "$token"
admin -H 'Origin: http://localhost' -H 'Sec-Fetch-Site: same-origin' -H "requesttoken: $token" --data-urlencode "requesttoken=$token" --data-urlencode "user=review" --data-urlencode "password=offline-test" -o /dev/null http://localhost/login
page=http://localhost/index.php/settings/admin/externalstorages
api=http://localhost/index.php/apps/externalstoragepcloud/oauth
settings() {
  admin "$page" >/tmp/settings
  token=$(grep -o 'data-requesttoken="[^"]*"' /tmp/settings | head -1 | cut -d\" -f2)
  test -n "$token"
}
flow=$(printf 'a%.0s' {1..64})
post() { admin -F "requesttoken=$token" -F "flow=$flow" "$api/$1"; }
settings
post start
settings
grep -q '/js/pairing.js' /tmp/settings
grep -q 'ABCD-2345' /tmp/settings
grep -q "https://oauth.example.org/pair?flow=$flow" /tmp/settings
grep -q 'referrerpolicy="origin"' /tmp/settings
test "$(post poll)" = '{"status":"pending"}'
post cancel
test -f /tmp/cancelled
settings
test "$(post poll)" = '{"status":"stale"}'
post start
settings
touch /tmp/approved
test "$(post poll)" = '{"status":"connected"}'
settings
grep -q '999990060 (EU)' /tmp/settings
if grep -qE 'offline-test-token|ABCD-2345' /tmp/settings; then exit 1; fi
echo 'Pairing page, session polling, cancellation and simulated EU account verified'
