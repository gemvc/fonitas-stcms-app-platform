# Sourced after licenses-http.sh. Exercises multi-app binding, storefront, checkout, reconcile, licenses, and removal.
docker compose exec -T web php -r 'require "vendor/autoload.php"; Fonitas\Platform\Installation\MySqlConnection::open()->exec("DELETE FROM identity_rate_limits");'
app2_uuid=22222222-2222-4222-8222-222222222222
paid2_offer=33333333-3333-4333-8333-333333333334
central_ref2=66666666-6666-4666-8666-666666666667
license2_uuid=bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb
purchase2_url="https://fonitas-fixture/api/v1/license/purchases/$license2_uuid?delivery=fixture&_expiration=9999999999&_hash=synthetic"

# Connect a second application alongside app_uuid.
printf 'fpk_%064d\n' 0 | sed 's/0/c/g' | docker compose exec -T web php bin/fonitas-connect.php "$app2_uuid"
docker compose exec -T web sh -c 'chgrp www-data var/fonitas-binding.json && chmod 0640 var/fonitas-binding.json'
bound_list="$(docker compose exec -T web php bin/fonitas-connect.php --list)"
echo "$bound_list" | grep -q "$app_uuid"
echo "$bound_list" | grep -q "$app2_uuid"

fixture_mode multi_app
# Unified multi-app storefront lists both applications and their offers.
page 200 /en/shop "$jar"
grep -q 'Fixture application' "$tmp/body"
grep -q 'Second studio app' "$tmp/body"
grep -q 'Professional yearly' "$tmp/body"
grep -q 'Second app yearly' "$tmp/body"
grep -q '29.00 EUR' "$tmp/body"
multi_csrf="$(csrf)"

# App-scoped storefront shows only that application; unbound UUID returns 404.
page 200 "/en/shop/$app2_uuid" "$jar"
grep -q 'Second studio app' "$tmp/body"
grep -q 'Second app yearly' "$tmp/body"
! grep -q 'Professional yearly' "$tmp/body"
page 404 /en/shop/99999999-9999-4999-8999-999999999999 "$jar"

# Multi-app checkout requires a valid bound application_id (via route or POST field).
post 404 /en/shop/checkout "$jar" "$multi_csrf" --data-urlencode "offer_id=$paid2_offer"
post 404 /en/shop/checkout "$jar" "$multi_csrf" --data-urlencode 'application_id=99999999-9999-4999-8999-999999999999' --data-urlencode "offer_id=$paid2_offer"
post 200 "/en/shop/$app2_uuid/checkout" "$jar" "$multi_csrf" --data-urlencode "offer_id=$paid2_offer"
grep -q "$central_ref2" "$tmp/body"
grep -q 'Open secure Stripe checkout' "$tmp/body"

# History shows both apps and reconcile uses the exact app2 binding token.
page 200 /en/account/commerce "$jar"
grep -q "$app_uuid" "$tmp/body"
grep -q "$app2_uuid" "$tmp/body"
grep -q "$central_ref2" "$tmp/body"
reconcile_csrf="$(csrf)"
post 404 /en/account/commerce/reconcile "$jar" "$reconcile_csrf" --data-urlencode "offer_id=$paid2_offer"
post 200 /en/account/commerce/reconcile "$jar" "$reconcile_csrf" --data-urlencode "application_id=$app2_uuid" --data-urlencode "offer_id=$paid2_offer"
grep -q "$central_ref2" "$tmp/body"
grep -q '>Pending<' "$tmp/body"

# Multi-app license attach requires application_id and uses app2's exact OEM token.
page 200 /en/account/licenses "$jar"
grep -q "value=\"$app2_uuid\"" "$tmp/body"
grant_csrf="$(csrf)"
post 400 /en/account/licenses/attach "$jar" "$grant_csrf" --data-urlencode "signed_url=$purchase2_url"
post 303 /en/account/licenses/attach "$jar" "$grant_csrf" --data-urlencode "application_id=$app2_uuid" --data-urlencode "signed_url=$purchase2_url"
page 200 "/en/account/licenses/$license2_uuid" "$jar"
grep -q 'ACTIVE' "$tmp/body"
grep -q "$central_ref2" "$tmp/body"
if grep -Eq 'fpg_[a-f0-9]{64}|fpi_[a-f0-9]{64}' "$tmp/body"; then exit 1; fi
grant_csrf="$(csrf)"
post 303 "/en/account/licenses/$license2_uuid/revoke" "$jar" "$grant_csrf"
page 404 "/en/account/licenses/$license2_uuid" "$jar"

# Remove app2 cleanly; app1 remains bound and functional.
docker compose exec -T web php bin/fonitas-connect.php --remove "$app2_uuid"
docker compose exec -T web sh -c 'chgrp www-data var/fonitas-binding.json && chmod 0640 var/fonitas-binding.json'
fixture_mode ''
page 200 /en/shop "$jar"
grep -q 'Fixture application' "$tmp/body"
! grep -q 'Second studio app' "$tmp/body"
echo "Multi-app binding, storefront, checkout, reconciliation, license scoping and removal tests passed."
