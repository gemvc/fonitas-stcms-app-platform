# Working with the Fonitas backend

This integration guide accompanies the [system handbook](selfhosted-handbook.md). It documents the current REST surface used by the Developer Panel and self-hosted application. For complete schemas, type/nullability rules, rate limits and authorization, use the [central OpenAPI contract](https://github.com/gemvc/symfony_fonitas/blob/main/contracts/openapi/fonitas-v1.yaml), [SH-01–SH-04 design and implementation boundaries](https://github.com/gemvc/symfony_fonitas/blob/main/docs/design/selfhosted-subscription-installation.md), and [Developer Panel SH-05 source](https://github.com/gemvc/Fonitas-developer-panel/blob/main/src/app/publisher/selfhosted-api.ts). Endpoint presence in source does not prove deployment to a particular environment. Verify release and migrations before integration testing.

## 1. Transport and authentication

Production local integration uses the fixed base `https://api.fonitas.com/api/v1`. Its certificate issuer is `https://api.fonitas.com`; central `DEFAULT_URI` must match this origin. JWKS is at the issuer root, `https://api.fonitas.com/.well-known/jwks.json`, outside the API prefix. For CI, configure the isolated HTTPS fixture explicitly and only under development. The runtime production client refuses a different API base.

All route paths below are relative to /api/v1 unless explicitly marked. JSON requests use Content-Type application/json and Accept application/json. Successful resources generally have a data envelope and may include meta; 204 has no body. Do not assume every response has meta. Preserve UUIDs exactly as returned, use UTC timestamps and integer EUR minor units for platform plans. Never infer authorization from a UUID, price or status submitted by a browser.

| Actor | Authentication | Request handling |
| --- | --- | --- |
| Hosted Developer Panel | Existing central secure cookie/session, credentials included; mutating requests carry X-CSRF-Token from GET /auth/csrf | Existing session client refreshes on eligible 401 once using POST /auth/refresh; CSRF_INVALID gets one fresh CSRF retry. No central token copied to local browser |
| Authorized service client for administrative API | Central bearer authentication only where contract allows it | Respect organization membership, profile and role restrictions; use protected in-memory credentials |
| Enrollment machine | Body enrollment key and generated runtime token | No cookie, no Origin header required; exact canonical origin in body |
| Runtime refresh machine | Authorization Bearer of fsh_r_ credential | JSON exact origin; no cookies, no browser token |
| Public catalogue/guest checkout | No installation bearer forwarded; configured Origin header for app scope | Validate app binding on server before requesting checkout |
| OEM installation machine | Authorization Bearer of separate app-bound installation token plus canonical Origin header | Used on exact OEM routes only; buyer grant/idempotency proof also required for scoped operations |

The [Developer Panel session client](https://github.com/gemvc/Fonitas-developer-panel/blob/main/src/services/axios.ts) implements cookie handling and CSRF. Do not use central cookie sessions from the installed site for local login. The self-hosted application has its own local server session and CSRF token. Never expose the runtime, OEM or buyer grant credentials in JavaScript, query strings, HTML, shell arguments or logs.

Transport boundaries are explicit. The runtime license client is a narrow cURL adapter with TLS peer and hostname verification, HTTPS only, no redirects/proxy, bounded 65,536-byte response, 3-second connect and 8-second total timeout. It distinguishes validated retryable outages from definitive denial and verifies signed claims. The commerce client uses STCMS's raw ApiClient transport with bounded server-side responses and fixed upstream. No generic client-controlled proxy, URL or dynamic upstream negotiation is implemented. GEMVC/STCMS are released dependencies; no Core v6 work is required.

### Safe read-only connectivity checks

From an authorized operator machine, the public read operations can establish DNS/TLS and response format without credentials or mutations:

```bash
curl -fsS https://api.fonitas.com/.well-known/jwks.json
curl -fsS 'https://api.fonitas.com/api/v1/catalog/applications?page=1&per_page=1'
```

These checks do not prove entitlement or depict actual deployment acceptance. For authenticated developer actions use the existing typed client in Developer Panel, for example read `selfhostedApi.installations(orgId)`, select the returned public_id and call `installationApi(orgId, id).entitlement()`. Use its agreement/accept/trial/order/enrollment methods only from the user's deliberate authorized UI actions. Never fetch central cookies or long-lived credentials from inside the installed customer's browser.

## 2. Administrative setup and enrollment API

Prerequisites are an active verified central developer identity, an active organization, ORG_ADMIN membership and active developer profile. The server enforces tenant scope on every request. A SUPER_ADMIN must publish the reviewed platform agreement before users can accept any offer. The Developer Panel route /selfhosted already implements the reservation, agreement, trial/order and license controls. It does not generate or deliver the new standalone installer at this baseline.

For readability, define these two literal path prefixes. Substitute IDs from authorized responses, never from untrusted tenant claims.

- `O = /organizations/{organizationId}/selfhosted-installations`
- `I = /organizations/{organizationId}/selfhosted-installations/{installationId}`

| Method and route | Actor | Body / important response |
| --- | --- | --- |
| POST /contracts/selfhosted/agreements | SUPER_ADMIN | version_label, terms_text; 201 published immutable version |
| GET /commercial/selfhosted/plans | Eligible authenticated actor | data.service_key SELFHOSTED, data.plans including code, price_amount, currency, trial_days |
| GET O | Eligible org admin | data.installations |
| POST O | Eligible org admin | origin; 201 new or 200 existing reservation, data.public_id, origin, status, created_at |
| GET I/agreement/{plan} | Eligible org admin | Current exact version, text, hashes, plan quote and acceptance if present |
| POST I/agreement/{plan} | Eligible org admin | version_id, offer_sha256, accepted true, signature_name; 201 or immutable 200 receipt |
| GET I/agreement/receipts/{receiptId} | Eligible org admin | Historical exact agreement and receipt |
| GET I/entitlement | Eligible org admin | organization_id, installation_id, origin, status, valid_until, trial_receipt_id |
| POST I/trial | Eligible org admin | receipt_id; 201 trial or idempotent 200 |
| POST I/orders | Eligible org admin | plan_code, receipt_id, payment_method, idempotency_key; 201 pending order or 200 retry |
| GET I/orders/{orderId} | Eligible org admin | Exact order with status, fulfilled, payment_available |
| GET I/license | Eligible org admin | license_id, verified, suspended, credential_active, generation; not-found if not issued |
| POST I/license/enrollment | Eligible org admin with active entitlement | Issue/rotate, no additional body; 201 enrollment fields below |
| POST I/license/suspend | Eligible org admin | 204; suspend certificate issuance without deleting data |
| POST I/license/resume | Eligible org admin | 204; lift suspension without extending commercial term |

Use the API paths as specified, including the uppercase plan codes TRIAL, MONTHLY and YEARLY. Current Developer Panel keeps an issued enrollment key/DNS proof in component memory only, hides them on switching organization/installations or expiration, and warns before rotation. Paid order history/listing is not yet available; retain the returned order ID for a scoped lookup. The panel retains its idempotency key for in-form retries; a new form is a new intent.

### Example sequence (illustrative data only)

The code blocks show request bodies, never actual credentials. Use the existing authenticated frontend API client. Do not execute writes against a production organization until the owner authorizes them.

**Reservation**

```http
POST /api/v1/organizations/{organizationId}/selfhosted-installations
Content-Type: application/json
```

```json
{"origin":"https://app.example.com"}
```

Read `data.public_id` as installationId. The reservation record remains PENDING; inspect I/entitlement and I/license separately for the commercial and runtime state. A canonical origin is scheme + lowercase DNS hostname + optional non-default port, no path, trailing slash in stored canonical value, query, userinfo, fragment or wildcard. Distinct origins are not interchangeable. The central policy ultimately decides eligible origins.

**Agreement**

Get `I/agreement/TRIAL`, render exact plain terms, version and plan quote, then explicitly submit the observed current version and offer hash.

```json
{
  "version_id": "<returned version UUID>",
  "offer_sha256": "<returned 64 lowercase hex offer hash>",
  "accepted": true,
  "signature_name": "<authorized signer's typed name>"
}
```

The receipt's public_id is the receipt_id for the next operation. If version/hash changed (409), fetch the new terms and obtain fresh explicit acceptance; never replay a previous signature against different terms. No publication/signing of actual terms is implied by these examples. Original receipt preserves user/organization/install/session evidence, UTC timestamp and exact terms/quote.

**Trial**

```json
{"receipt_id":"<TRIAL receipt UUID>"}
```

POST I/trial. Retry with same receipt if response lost, never create a second trial. Read I/entitlement to inspect server authority. The term starts here; prepare hosting/release readiness before consuming trial time.

**Paid order**

Accept the current MONTHLY or YEARLY agreement separately, then POST I/orders.

```json
{
  "plan_code":"YEARLY",
  "receipt_id":"<YEARLY receipt UUID>",
  "payment_method":"PAYPAL",
  "idempotency_key":"<cryptographically random 32–64 lowercase hex characters>"
}
```

Server status is PENDING or PAID and fulfilled indicates delivery. Currently `payment_available: false`; no checkout URL is returned and no provider charge occurs. BANK, CRYPTO and PAYPAL are recorded choices. Price and period are server-owned. Reuse an existing scoped idempotency key only for the exact same request. A different quote/method requires a new intent and matching receipt. Never submit paid status, caller price or a provider transaction as client proof.

The backend's internal `VerifiedSelfhostedSettlement` application fact is reserved for eventual authenticated provider verifiers. It is not a public HTTP route. `fonitas:selfhosted:retry-delivery` only retries already verified fulfillment; it cannot mark a pending order paid. Refer to the backend runbook before any operational command.

**Issue enrollment**

POST I/license/enrollment. The response data includes `license_id`, `enrollment_key`, `dns_name`, `dns_value`, `expires_at`. Key and challenge are valid for one hour. Use the exact returned TXT record name/value at the registered domain's DNS provider. Preserve that proof until enrollment succeeds. Issuing another key invalidates earlier enrollment/runtime credentials and advances generation. It does not add commercial validity. A disconnected previously signed certificate may still operate until its own cutoff.

## 3. Machine runtime API — no application ID

The generated installer/runtime already implement these calls. Operators normally use the browser wizard or protected CLI instead of manually calling the endpoints. The examples describe contracts for engineering and tests.

| Request | Authentication and fields | Result |
| --- | --- | --- |
| POST /license/web/activate (`web_v1`, recommended) | `purpose: SELFHOSTED_PLATFORM`, `installation_id` (UUID), `origin`, `enrollment_key`, `runtime_token` (43-char unpadded base64url 32-byte secret persisted first) | 200 `data.token` (`alg: Ed25519`, `typ: fonitas-web-license+jwt`, `aud: fonitas-web-platform`) |
| POST /license/web/refresh (`web_v1`) | Authorization Bearer `runtime_token`, body `{purpose, installation_id, origin}` | 200 new signed `fonitas-web-license+jwt` |
| POST /license/web/deactivate (`web_v1`) | Authorization Bearer `runtime_token`, body `{purpose, installation_id, origin}` | 204 runtime bearer revoked |
| POST /license/selfhosted/enroll (`legacy`) | enrollment_key `fsh_e_` + 64 hex, exact origin, runtime_token `fsh_r_` + 64 hex generated and persisted by the installation first | 200 data.token (signed JWT) and data.claims |
| POST /license/selfhosted/refresh (`legacy`) | Authorization Bearer runtime credential, body origin | 200 new signed JWT and companion claims |
| GET /.well-known/jwks.json (issuer root, no /api/v1) | Public over verified TLS | Ed25519 OKP JWK set (`alg: Ed25519` for `web_v1`, `alg: EdDSA` for `legacy`) |

Illustrative enrollment body:

```json
{
  "enrollment_key":"<one-time central enrollment key>",
  "origin":"https://app.example.com",
  "runtime_token":"<persisted randomly generated runtime credential>"
}
```

Illustrative refresh body:

```json
{"origin":"https://app.example.com"}
```

Use the same persisted credential after a response is lost. A consumed key cannot be reused with a new randomly generated bearer. Reissuing rotates, requires explicit operator action, and invalidates the old bearer. Do not log, disclose or duplicate either credential. Local state is private with an atomic lock, not a browser cookie.

Verify the signature on data.token. Do not authorize from unsigned data.claims. Signed fields include:

| Claim | Rule |
| --- | --- |
| iss | Expected fixed central HTTPS issuer |
| aud / purpose | fonitas-selfhosted-runtime / SELFHOSTED_PLATFORM |
| sub / installation_id / organization_id / jti | Valid UUIDs, expected subject consistency |
| origin | Exact local canonical HTTPS origin |
| kid / generation | Matching Ed25519 JWK key ID and valid credential generation |
| status | TRIAL or ACTIVE |
| iat / nbf | Server issue time; nbf equals iat, no future issuance |
| valid_until | Absolute commercial cutoff |
| exp / offline_grace_until | Equal to min(iat + 86400, valid_until) |
| refresh_after | min(iat + 3600, exp) |

JWKS uses kty OKP, crv Ed25519, alg EdDSA, use sig and a base64url raw public key x. Key ID is the first 16 hex characters of SHA-256 of the raw key. The local verifier rejects incorrect/ambiguous key IDs, algorithm or subject, unexpected lifetime, and clock rollback. Central key distribution uses verified issuer TLS and cached verified public key for offline validation, separate from the independently pinned release signing key.

Authentication denials (401/403 etc.) or invalid/malformed/TLS-invalid response disable operation; 429/5xx and ordinary connection outages permit only previously verified signed validity until the exact cutoff. Source of truth is the runtime manager. Do not implement a separate local entitlement counter.

## 4. Optional application commerce integration

In addition to a valid runtime license, obtain an authorized origin/application-specific OEM connection key through the Developer Panel Custom Domains flow for each application to be sold on this installation. Use `bin/fonitas-connect.php APPLICATION_PUBLIC_UUID` with the key via stdin as described in the [installation guide](selfhosted-installation-guide.md) (repeat for additional applications, or use `--list` / `--remove`). This operation upserts the app-bound private credential into the binding store and verifies the returned application. It does not activate the platform subscription. Automatic association with the standalone installation reservation is not implemented; the existing OEM mechanism is intentionally separate.

| Method and API path | Authentication / payload | Result / purpose |
| --- | --- | --- |
| POST /developer-panels/oem/activate | Exact Origin; `connection_key` (`fpk_` + 64 hex) | data.installation_token (`fpi_` + 64 hex); store on server, verify bound application |
| GET /developer-panels/oem/application | OEM bearer + Origin | data.application with public_id, name, slug, status; verify before use |
| GET /catalog/applications | Origin, optional pagination; no bearer | Public OPEN opted-in eligible catalogue and licensed offers, origin scoped |
| POST /payments/checkouts | Origin; offer_id, buyer_email, currency EUR, idempotency_key | 201/new or 200/existing central checkout |
| POST /developer-panels/oem/checkouts/reconcile | OEM bearer + Origin; offer_id, buyer_email, original 64-hex idempotency_key | Existing checkout status and recorded pending hosted link; read-only |

For checkout, only the offer ID is accepted from a verified local customer. The server independently loads the authoritative offer, verified local email and durable journal key. Do not pass caller prices, subscription terms, arbitrary currency or unrelated application IDs. Central supports legacy list_amount in its wider contract, but the local storefront intentionally excludes caller-priced legacy offers. The hosted link must match the validated Stripe Checkout HTTPS host. A browser completes the central payment; local code never processes card details or confirms the checkout with a provider. The guest checkout is not atomically bound to installation validation; central remains authoritative and a revocation race cannot grant local entitlement.

A logical checkout is unique for local customer/application/offer in the MVP. If the central response is lost, reuse the exact same secret key or query the existing record. Reconciliation returns checkout_id, application_id, offer_id, status PENDING/PAID/FAILED, provider STRIPE/FREE, paid_at and possible pending checkout_url. This is recorded status, not a live Stripe eligibility/expiration check or fulfillment proof. Do not mint a fresh key or call checkout confirm to repair a lost response.

### Buyer-scoped licenses and billing

Use the signed purchase link from Fonitas plus the verified local customer email and a fresh random `fpg_` grant credential. The installation token alone cannot access purchases. The purchase link is parsed/validated and sent to central; it is not fetched, re-rendered or retained locally. A purchase record is scoped to the current local account, exact application, license ID and grant.

All routes below are POST, use the OEM bearer and exact Origin, and include grant_token in their JSON body. Substitute a central license UUID for id.

| API path | Additional request fields | Response / behavior |
| --- | --- | --- |
| /developer-panels/oem/purchases/{id}/attach | signed_url, buyer_email | 204 attach/reconcile existing grant |
| /developer-panels/oem/purchases/{id}/view | None | 200 exact live validity, billing_model, issued_at, identifiers |
| /developer-panels/oem/purchases/{id}/revoke | None | 204 revoke dashboard grant only |
| /developer-panels/oem/purchases/{id}/billing | None | 200 purchase status, provider, EUR checkout net amount, paid date, paid period, up to 100 recorded invoice references, has_subscription |
| /developer-panels/oem/purchases/{id}/invoice | invoice_id (exact recorded identifier) | 200 exact verified paid invoice URL on invoice.stripe.com |
| /developer-panels/oem/purchases/{id}/subscription | None | 200 exact live Stripe subscription status plus cancel_at_period_end |

The 90-day grant expiry is separate from application license validity. A new signed recovery link is necessary after expiry/revocation or when rotating grant credentials. The local server never stores a raw application license key, Stripe secret, central customer-wide payment history or hosted invoice URL. It returns an explicit validated invoice link only in a private no-store/no-referrer response. Invoice totals and tax are authoritative at the provider/central backend; checkout net amount is not the final invoice total. Free purchases have no Stripe invoice/subscription. Subscription management, cancellation, replacements and device management remain outside this read-only scope.

## 5. Error handling and retry matrix

| Result | Meaning / correct action |
| --- | --- |
| 200 | Successful read or existing idempotent result; still validate resource subject and schema |
| 201 | New authoritative record; preserve returned ID |
| 204 | Successful action with no body; refresh scoped status rather than invent a resource |
| 401 | Missing/expired/invalid authentication; central session client may refresh once; runtime definitive denial disables normal operation |
| 403 | Incorrect role, tenant, CSRF, entitlement, or authorization; inspect structured error and resolve authority; never bypass |
| 404 | Unknown or unauthorized scoped record; panel may represent absent license as not issued |
| 409 | Conflict, stale agreement, domain proof, or entitlement/order precondition; re-read state, correct condition, obtain new consent if necessary |
| 422 | Input/contract validation; fix fields; conflicting retry must not silently change order intent |
| 429 | Rate-limited; back off. Runtime uses eligible cached validity only before signed cutoff |
| 5xx / transport timeout | Treat uncertain mutations as unknown; use same idempotency key and read-only recovery. No additional free runtime time |
| Malformed response, TLS/signature failure | Fail closed; do not treat as transient authorization |

The Developer Panel API client inspects structured error.code, error.message, field details/violations and request_id when supplied. For operations, log correlation identifiers and error classes without secrets, personal details, signed links or request bodies. Keep request budgets bounded.

## 6. Backend development and change process

Central docs and operations are located in the [backend documentation index](https://github.com/gemvc/symfony_fonitas/blob/main/docs/README.md). Local backend development uses its own Docker Compose, Symfony and PostgreSQL domains, with local liveness at http://localhost:8080/health/live. Follow its README and CI/CD, database and production runbooks. The 19 domain boundaries and DB roles are owned by central; do not change them from the installable app. Central security-sensitive settings (issuer, signing keys, CORS for developer portal, session and settlement providers) belong to central deployment, not customer .env files.

For an integration change:

1. Locate and read exact OpenAPI path and schema and the responsible domain application handler/use case.
2. Keep the existing identity/organization scope and domain-owned data. Extend a narrow typed API adapter, not a generic proxy. Cross-domain references use UUID contracts, not cross-database joins or imported entities.
3. Add/adjust central contract tests first and update OpenAPI in the same PR. Central quality runs PHPStan level 9, PHPUnit across domains, module boundary tests and coverage.
4. Qualify against controlled HTTPS fixtures and then an authorized sandbox. Do not target production for development tests. Preserve every existing credential boundary and idempotency rule.
5. Update local API mapping and documentation only after verifying the exact contract; coordinate backend deployment before enabling local dependent routes.

Existing checkout tests use fixtures. Backend PR #72 added an isolated Stripe sandbox checkout E2E workflow for application purchases. The sandbox and platform order adapters are separate workstreams. No real money, production provider keys or live customer data is needed for routine tests.
