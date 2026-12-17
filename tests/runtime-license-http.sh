# Sourced after the existing commerce/identity tests; preserves their database volume.
export FONITAS_SELFHOSTED_FIXTURE=false
docker compose up -d --force-recreate --no-deps --no-build web
for attempt in $(seq 1 60); do
  if curl --silent --fail --max-time 2 "$base/health/live" >/dev/null; then break; fi
  sleep 2
done
request 200 /health/live
request 503 /health/ready
request 503 /en/
request 503 /en/account
request 503 /en/auth/login -X POST
if docker compose exec -T web php bin/mail-worker.php; then
  echo "Unlicensed worker unexpectedly ran" >&2
  exit 1
fi
count_users() {
  docker compose exec -T web php -r 'require "vendor/autoload.php"; echo Fonitas\Platform\Installation\MySqlConnection::open()->query("SELECT COUNT(*) FROM identity_users")->fetchColumn();'
}
before="$(count_users)"
docker compose exec -T web install -d -m 0700 -o www-data -g www-data /var/www/fonitas/var/runtime-license
# Real HTTPS, exact private credential, and signed issuer/JWT; synthetic central server only.
printf 'fsh_e_%064d\n' 0 | sed 's/0/a/g' | docker compose exec -T --user www-data web php bin/selfhosted-license.php enroll
request 200 /health/ready
request 200 /en/
request 503 /en/ -H 'Host: foreign.example.com'
docker compose exec -T fonitas-fixture sh -c 'printf runtime_suspended > /tmp/fonitas-fixture-mode'
if docker compose exec -T --user www-data web php bin/selfhosted-license.php refresh; then
  echo "Suspended license unexpectedly refreshed" >&2
  exit 1
fi
request 200 /health/live
request 503 /health/ready
request 503 /en/
docker compose exec -T fonitas-fixture sh -c 'printf runtime_offline > /tmp/fonitas-fixture-mode'
if docker compose exec -T --user www-data web php bin/selfhosted-license.php refresh; then
  echo "Offline state after denial unexpectedly enabled" >&2
  exit 1
fi
request 503 /en/
docker compose exec -T fonitas-fixture sh -c 'rm -f /tmp/fonitas-fixture-mode'
docker compose exec -T --user www-data web php bin/selfhosted-license.php refresh
request 200 /health/ready
request 200 /en/
[[ "$(count_users)" == "$before" && "$before" -gt 0 ]]
docker compose exec -T fonitas-fixture sh -c 'printf runtime_offline > /tmp/fonitas-fixture-mode'
docker compose exec -T --user www-data web php bin/selfhosted-license.php refresh
request 200 /en/
docker compose exec -T fonitas-fixture sh -c 'rm -f /tmp/fonitas-fixture-mode'
