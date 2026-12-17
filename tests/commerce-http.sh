# Sourced after identity-http.sh; local verified customer and owner session fixture.
app_uuid=11111111-1111-4111-8111-111111111111
paid_offer=33333333-3333-4333-8333-333333333333
free_offer=44444444-4444-4444-8444-444444444444
central_ref=66666666-6666-4666-8666-666666666666
fixture_mode() {
  docker compose exec -T fonitas-fixture sh -c 'printf %s "$1" > /tmp/fonitas-fixture-mode' _ "$1"
}

page 503 /en/shop "$jar"
request 200 /health/ready
denied /var/fonitas-binding.json
printf 'fpk_%064d\n' 0 | sed 's/0/a/g' | docker compose exec -T web php bin/fonitas-connect.php "$app_uuid"
docker compose exec -T web sh -c 'chgrp www-data var/fonitas-binding.json && chmod 0640 var/fonitas-binding.json'
page 200 /en/shop "$jar"
grep -q 'Professional yearly' "$tmp/body"
grep -q '55.00 EUR' "$tmp/body"
grep -q 'Free edition' "$tmp/body"
grep -q 'Trial edition' "$tmp/body"
! grep -q 'Unsupported legacy' "$tmp/body"
page 200 /de/shop "$jar"
grep -q '55,00 EUR' "$tmp/body"
page 303 /en/shop/checkout "$jar" --data-urlencode "offer_id=$paid_offer"
page 200 /en/auth/login "$jar"
post 303 /en/auth/login "$jar" "$(csrf)" --data-urlencode "email=$email" --data-urlencode "password=$new_password"
page 200 /en/shop "$jar"
commerce_csrf="$(csrf)"
page 403 /en/shop/checkout "$jar" --data-urlencode "offer_id=$paid_offer"
page 405 /en/shop/checkout "$jar"
post 404 /en/shop/checkout "$jar" "$commerce_csrf" --data-urlencode 'offer_id=99999999-9999-4999-8999-999999999999'

fixture_mode fail_once
post 503 /en/shop/checkout "$jar" "$commerce_csrf" --data-urlencode "offer_id=$paid_offer"
page 200 /en/account/commerce "$jar"
grep -q 'No central reference saved yet' "$tmp/body"
grep -q 'Check payment status' "$tmp/body"
reconcile_path=/en/account/commerce/reconcile
reconcile_csrf="$(csrf)"
page 403 "$reconcile_path" "$jar" --data-urlencode "offer_id=$paid_offer"
page 405 "$reconcile_path" "$jar"
fixture_mode reconcile_unknown
post 404 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
grep -q 'No matching central checkout available' "$tmp/body"
fixture_mode foreign_catalogue
# Recovery does not depend on the current catalogue and never calls start.
post 200 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer" --data-urlencode 'idempotency_key=attacker' --data-urlencode 'buyer_email=attacker@example.test'
grep -q "$central_ref" "$tmp/body"
grep -q 'Open existing Stripe checkout' "$tmp/body"
grep -q '>Pending<' "$tmp/body"
journal_key="$(docker compose exec -T fonitas-fixture cat "/tmp/fonitas-key-$paid_offer")"
! grep -Fq "$journal_key" "$tmp/body"
unset journal_key
page 200 /en/account/commerce "$jar"
grep -q "$central_ref" "$tmp/body"
fixture_mode ''
post 200 /en/shop/checkout "$jar" "$commerce_csrf" --data-urlencode "offer_id=$paid_offer" --data-urlencode 'buyer_email=attacker@example.test' --data-urlencode 'list_amount=1' --data-urlencode 'application_id=foreign' --data-urlencode 'idempotency_key=attacker'
grep -q "$central_ref" "$tmp/body"
grep -q 'Open secure Stripe checkout' "$tmp/body"
grep -q 'This is not a payment or license confirmation' "$tmp/body"
fixture_mode evil_url
post 503 /en/shop/checkout "$jar" "$commerce_csrf" --data-urlencode "offer_id=$paid_offer"
! grep -q 'evil.example' "$tmp/body"
fixture_mode foreign_catalogue
page 503 /en/shop "$jar"
fixture_mode wrong_binding
page 503 /en/shop "$jar"
fixture_mode revoked
post 503 /en/shop/checkout "$jar" "$commerce_csrf" --data-urlencode "offer_id=$paid_offer"
page 200 /en/account "$jar"
fixture_mode ''
post 200 /en/shop/checkout "$jar" "$commerce_csrf" --data-urlencode "offer_id=$free_offer"
grep -q 'Check your Fonitas email' "$tmp/body"
! grep -q 'Open secure Stripe checkout' "$tmp/body"
page 200 /en/account/commerce "$jar"
grep -q "$central_ref" "$tmp/body"
reconcile_csrf="$(csrf)"
fixture_mode reconcile_paid
post 200 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
grep -q '>Paid<' "$tmp/body"
grep -q '2026-12-01' "$tmp/body"
! grep -q 'checkout.stripe.com' "$tmp/body"
fixture_mode reconcile_no_link
post 200 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
grep -q 'No existing checkout link is available' "$tmp/body"
fixture_mode reconcile_failed
post 200 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
grep -q '>Failed<' "$tmp/body"
! grep -q 'checkout.stripe.com' "$tmp/body"
fixture_mode reconcile_foreign
post 503 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
fixture_mode reconcile_wrong_ref
post 503 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
fixture_mode reconcile_evil
post 503 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid_offer"
! grep -q 'evil.example' "$tmp/body"
fixture_mode ''
post 200 "$reconcile_path" "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$free_offer"
grep -q '>Paid<' "$tmp/body"
! grep -q 'checkout.stripe.com' "$tmp/body"
page 200 /en/account/commerce "$jar"
grep -q "$central_ref" "$tmp/body"
grep -q 'not confirmed purchases, invoices or licenses' "$tmp/body"
! grep -q 'fpi_' "$tmp/body"
! grep -q 'checkout.stripe.com' "$tmp/body"
docker compose exec -T web php -r '
require "vendor/autoload.php";
$p=Fonitas\Platform\Installation\MySqlConnection::open();
if ((int)$p->query("SELECT COUNT(*) FROM commerce_checkout_attempts")->fetchColumn()!==2 || (int)$p->query("SELECT COUNT(*) FROM commerce_checkout_attempts WHERE central_checkout_id IS NOT NULL")->fetchColumn()!==2) exit(1);
'
# A second verified local customer must never see the first customer's history.
docker compose exec -T web php -r '
require "vendor/autoload.php";
$p=Fonitas\Platform\Installation\MySqlConnection::open();
$s=$p->prepare("INSERT INTO identity_users (email,password_hash,verified_at) VALUES (?,?,UTC_TIMESTAMP())");
$s->execute(["other@example.test",password_hash("Other-local-test-password!",PASSWORD_ARGON2ID)]);
'
other="$tmp/other.cookies"
page 200 /en/auth/login "$other"
post 303 /en/auth/login "$other" "$(csrf)" --data-urlencode 'email=other@example.test' --data-urlencode 'password=Other-local-test-password!'
page 200 /en/account/commerce "$other"
grep -q 'No checkout attempts yet' "$tmp/body"
! grep -q "$central_ref" "$tmp/body"
page 200 /en/account "$other"
post 404 "$reconcile_path" "$other" "$(csrf)" --data-urlencode "offer_id=$paid_offer" --data-urlencode 'idempotency_key=attacker'
page 303 "$reconcile_path" "$scanner" --data-urlencode "offer_id=$paid_offer"
# Unauthenticated history remains private.
page 303 /en/account/commerce "$scanner"
echo "Bound catalogue, HTTPS activation, customer checkout, retry, read-only reconciliation, scope and central failure smoke tests passed."
