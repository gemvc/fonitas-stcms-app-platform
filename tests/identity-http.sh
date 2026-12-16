# Sourced by the isolated http-smoke.sh suite.
jar="$tmp/customer.cookies"
second="$tmp/reset.cookies"
scanner="$tmp/scanner.cookies"
email="customer@example.test"
password="Local-test-password-2026!"
new_password="New-local-test-password-2026!"

csrf() {
  grep -oE 'name="csrf" value="[a-f0-9]{64}"' "$tmp/body" | head -1 | cut -d '"' -f4
}
page() {
  local expected="$1" path="$2" cookie="$3"
  shift 3
  request "$expected" "$path" -b "$cookie" -c "$cookie" "$@"
}
post() {
  local expected="$1" path="$2" cookie="$3" token="$4"
  shift 4
  page "$expected" "$path" "$cookie" --data-urlencode "csrf=$token" "$@"
}
mail_count() {
  curl -fsS "$mailpit/api/v1/messages" | python3 -c 'import json,sys; print(len(json.load(sys.stdin)["messages"] or []))'
}
latest_token() {
  local id
  id="$(curl -fsS "$mailpit/api/v1/messages" | python3 -c 'import json,sys; print(json.load(sys.stdin)["messages"][0]["ID"])')"
  curl -fsS "$mailpit/api/v1/message/$id" | python3 -c 'import json,sys,re; print(re.search(r"token=([a-f0-9]{64})",json.load(sys.stdin)["Text"]).group(1))'
}
run_worker() { docker compose run --rm worker php bin/mail-worker.php; }
session_id() { awk '$6=="FONITASSESSID" { print $7 }' "$1" | tail -1; }

page 303 /en/account "$jar"
grep -qi '^Location: /en/auth/login' "$tmp/headers"
page 200 /de/auth/register "$jar"
grep -q 'E-Mail-Adresse' "$tmp/body"
page 200 /en/auth/register "$jar"
register_csrf="$(csrf)"
page 403 /en/auth/register "$jar" --data-urlencode "email=$email"
# Extra browser claims are ignored. Pending accounts have no password or privileged role.
post 200 /en/auth/register "$jar" "$register_csrf" --data-urlencode "email=$email" --data-urlencode "role=owner" --data-urlencode "password=attacker-known"
grep -q 'If the address is eligible' "$tmp/body"
[[ "$(mail_count)" == 0 ]]
run_worker
[[ "$(mail_count)" == 1 ]]
verify_token="$(latest_token)"
docker compose exec -T web php -r '
require "vendor/autoload.php";
$p=Fonitas\Platform\Installation\MySqlConnection::open();
$row=$p->query("SELECT u.password_hash,t.token_hash FROM identity_users u JOIN identity_tokens t ON t.user_id=u.id")->fetch(PDO::FETCH_ASSOC);
if ($row["password_hash"]!==null || !hash_equals(hash("sha256",$argv[1]),$row["token_hash"])) {exit(1);}
' "$verify_token"
page 200 /en/auth/login "$jar"
post 401 /en/auth/login "$jar" "$(csrf)" --data-urlencode "email=$email" --data-urlencode "password=$password"

# GET/link scanner does not consume, token staged only in server session and removed from URL.
page 303 "/en/auth/verify?token=$verify_token" "$scanner"
page 303 "/en/auth/verify?token=$verify_token" "$jar"
grep -qi '^Location: /en/auth/verify' "$tmp/headers"
page 200 /en/auth/verify "$jar"
grep -qi '^Referrer-Policy: no-referrer' "$tmp/headers"
if grep -q "$verify_token" "$tmp/body"; then echo "Token leaked into HTML" >&2; exit 1; fi
post 422 /en/auth/verify "$jar" "$(csrf)" --data-urlencode "password=$password" --data-urlencode "confirmation=wrong"
post 200 /en/auth/verify "$jar" "$(csrf)" --data-urlencode "password=$password" --data-urlencode "confirmation=$password"
grep -q 'Your password has been saved' "$tmp/body"
page 200 /en/auth/verify "$scanner"
post 400 /en/auth/verify "$scanner" "$(csrf)" --data-urlencode "password=$password" --data-urlencode "confirmation=$password"
# Verified email requests don't issue a new verification email.
page 200 /en/auth/register "$jar"
post 200 /en/auth/register "$jar" "$(csrf)" --data-urlencode "email=$email"
run_worker
[[ "$(mail_count)" == 1 ]]

page 200 /en/auth/login "$jar"
post 401 /en/auth/login "$jar" "$(csrf)" --data-urlencode "email=$email" --data-urlencode "password=incorrect"
page 200 /en/auth/login "$jar"
old_id="$(session_id "$jar")"
old_csrf="$(csrf)"
post 303 /en/auth/login "$jar" "$old_csrf" --data-urlencode "email=$email" --data-urlencode "password=$password"
new_id="$(session_id "$jar")"
[[ -n "$old_id" && -n "$new_id" && "$old_id" != "$new_id" ]]
grep -qi '^Set-Cookie: FONITASSESSID=.*secure.*HttpOnly.*SameSite=Lax' "$tmp/headers"
page 200 /en/account "$jar"
grep -q "$email" "$tmp/body"
grep -q 'Customer' "$tmp/body"
page 403 /en/account/owner "$jar"
page 405 /en/auth/logout "$jar"
post 403 /en/auth/logout "$jar" "$old_csrf"

# Known and unknown email requests produce the same neutral response and only eligible mail.
page 200 /en/auth/forgot "$second"
post 200 /en/auth/forgot "$second" "$(csrf)" --data-urlencode 'email=unknown@example.test'
grep -q 'If the address is eligible' "$tmp/body"
run_worker
[[ "$(mail_count)" == 1 ]]
page 200 /en/auth/forgot "$second"
post 200 /en/auth/forgot "$second" "$(csrf)" --data-urlencode "email=$email"
run_worker
[[ "$(mail_count)" == 2 ]]
expired_token="$(latest_token)"
# Expire the issued reset token in the disposable fixture and confirm rejection.
docker compose exec -T web php -r 'require "vendor/autoload.php"; Fonitas\Platform\Installation\MySqlConnection::open()->exec("UPDATE identity_tokens SET expires_at=UTC_TIMESTAMP() WHERE purpose=\"reset\"");'
page 303 "/en/auth/reset?token=$expired_token" "$second"
page 200 /en/auth/reset "$second"
post 400 /en/auth/reset "$second" "$(csrf)" --data-urlencode "password=$new_password" --data-urlencode "confirmation=$new_password"
page 200 /en/auth/forgot "$second"
post 200 /en/auth/forgot "$second" "$(csrf)" --data-urlencode "email=$email"
run_worker
[[ "$(mail_count)" == 3 ]]
reset_token="$(latest_token)"
[[ "$reset_token" != "$expired_token" ]]
page 303 "/en/auth/reset?token=$reset_token" "$second"
page 200 /en/auth/reset "$second"
post 200 /en/auth/reset "$second" "$(csrf)" --data-urlencode "password=$new_password" --data-urlencode "confirmation=$new_password"
page 303 /en/account "$jar" # Previously logged-in session revoked by auth_version.
page 200 /en/auth/login "$jar"
post 401 /en/auth/login "$jar" "$(csrf)" --data-urlencode "email=$email" --data-urlencode "password=$password"
page 200 /en/auth/login "$jar"
post 303 /en/auth/login "$jar" "$(csrf)" --data-urlencode "email=$email" --data-urlencode "password=$new_password"
page 200 /en/account "$jar"

# Only the explicit CLI role grant can promote a verified account; it also revokes old sessions.
docker compose run --rm installer php bin/grant-owner.php "$email"
page 303 /en/account "$jar"
page 200 /en/auth/login "$jar"
post 303 /en/auth/login "$jar" "$(csrf)" --data-urlencode "email=$email" --data-urlencode "password=$new_password"
page 200 /en/account/owner "$jar"
grep -q 'Owner access' "$tmp/body"
post 303 /en/auth/logout "$jar" "$(csrf)"
page 303 /en/account "$jar"

# Confirm the per-address login limiter independently of identity existence.
page 200 /en/auth/login "$second"
for attempt in $(seq 1 8); do
  post 401 /en/auth/login "$second" "$(csrf)" --data-urlencode 'email=limited@example.test' --data-urlencode 'password=invalid-password'
done
post 429 /en/auth/login "$second" "$(csrf)" --data-urlencode 'email=limited@example.test' --data-urlencode 'password=invalid-password'

# No email tokens in the built-in access log; the upstream bridge stays disabled.
logs="$(docker compose logs web)"
[[ "$logs" != *"$verify_token"* && "$logs" != *"$reset_token"* && "$logs" != *"$expired_token"* ]]
request 404 /_stcms/session
echo "Local registration, verification, login, reset, owner authorization and mail smoke tests passed."
