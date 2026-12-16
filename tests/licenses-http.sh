# Sourced after commerce-http.sh. Two separately verified local accounts.
license_uuid=aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa
purchase_url="https://fonitas-fixture/api/v1/license/purchases/$license_uuid?delivery=fixture&_expiration=9999999999&_hash=synthetic"
license_path="/en/account/licenses/$license_uuid"
page 303 /en/account/licenses "$scanner"
page 200 /en/account/licenses "$jar"
grep -q 'No linked purchases yet' "$tmp/body"
grant_csrf="$(csrf)"
page 403 /en/account/licenses/attach "$jar" --data-urlencode "signed_url=$purchase_url"
post 400 /en/account/licenses/attach "$jar" "$grant_csrf" --data-urlencode 'signed_url=https://evil.example/api/v1/license/purchases/aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
page 404 "$license_path" "$jar"
# A different local account with the same signed link cannot attach.
page 200 /en/account/licenses "$other"
post 404 /en/account/licenses/attach "$other" "$(csrf)" --data-urlencode "signed_url=$purchase_url" --data-urlencode "buyer_email=$email"
page 404 "$license_path" "$other"
# Central stores the grant but a lost response must not make us mint another.
fixture_mode grant_lost_response
post 503 /en/account/licenses/attach "$jar" "$grant_csrf" --data-urlencode "signed_url=$purchase_url"
fixture_mode ''
page 200 "$license_path" "$jar"
grep -q 'ACTIVE' "$tmp/body"
grep -q '2027-01-01' "$tmp/body"
grep -q "$central_ref" "$tmp/body"
if grep -Eq 'fpg_[a-f0-9]{64}|fpi_[a-f0-9]{64}|_hash=synthetic' "$tmp/body"; then exit 1; fi
post 303 /en/account/licenses/attach "$jar" "$grant_csrf" --data-urlencode "signed_url=$purchase_url" --data-urlencode 'grant_token=fake'
page 200 /en/account/licenses "$jar"
grep -q 'Linked locally' "$tmp/body"
fixture_mode expired_grant_license
page 200 "$license_path" "$jar"
grep -q 'EXPIRED' "$tmp/body"
fixture_mode foreign_grant
page 503 "$license_path" "$jar"
fixture_mode revoked
page 503 "$license_path" "$jar"
page 200 /en/account "$jar"
fixture_mode ''
page 200 "$license_path" "$jar"
grant_csrf="$(csrf)"
page 403 "$license_path/revoke" "$jar" --data-urlencode 'csrf=invalid'
post 303 "$license_path/revoke" "$jar" "$grant_csrf"
page 404 "$license_path" "$jar"
page 200 /en/account/licenses "$jar"
grep -q 'No linked purchases yet' "$tmp/body"
echo "OEM license proof, local customer separation, lost-response recovery, central validity and revocation tests passed."
