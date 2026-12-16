# Phase 4A — Bound catalogue and central checkout

Status: implementation in this repository; controlled contract fixture, not a live payment or production security certification. Phase 4 remains **partial**: Phase 4B1 provides buyer-scoped license validity with the corresponding central API; reconciliation, invoice and subscription management remain pending.

## Reviewed interfaces

Reviewed the [Symfony backend at 9981a3ce](https://github.com/gemvc/symfony_fonitas/tree/9981a3ce485b12f52ffdb70e3311b9719b163f2a), [STCMS 2.0.0](https://github.com/gemvc/stcms/tree/2.0.0), and GEMVC HTTP Client 1.3.0. Symfony remains unchanged. This module uses the released STCMS raw ApiClient transport with HTTPS certificate validation, no redirect following, bounded response size and deadlines. No GEMVC Core v6 or new dependency.

| Central operation (relative to /api/v1) | Contract |
| --- | --- |
| POST /developer-panels/oem/activate | One-time connection key; canonical configured Origin |
| GET /developer-panels/oem/application | Installation bearer token + same Origin; exact application UUID |
| GET /catalog/applications | Public listing; Origin scoping independently verified; licensed EUR checkout-ready offers only |
| POST /payments/checkouts | Guest checkout with offer UUID, locally verified email, EUR and stable idempotency key; central price and purchase snapshot |

Installation authentication does **not** authenticate a customer centrally. No token is forwarded to public catalogue/checkout operations. Do not call central buyer purchase, claim, license, subscription or billing APIs with installation credentials. They require a separate central buyer identity and authorization. Local verification of an email is insufficient.

## Deployment and activation

Deploy the app to its own canonical HTTPS origin; configure the installation's local SMTP and MySQL as before. Set API_BASE_URL to https://api.fonitas.com/api/v1 (old installations may have omitted /api/v1); in production this is the only supported central base. Keep STCMS upstream identity disabled. Set APP_PUBLIC_URL to the exact registered canonical scheme/host/port; omit default ports and use lowercase host. The site is locally ready independently of central connectivity.

Back up the DB and invoke the existing installer with migration credentials. The new immutable 006 migration creates commerce_checkout_attempts. Add SELECT, INSERT, UPDATE on this table to the existing runtime grants (no new DDL grants). Existing identity and mail data are unchanged.

Through an authorized central developer account obtain a connection key for the specific registered origin and application. The operator must independently know the application's public UUID. On the self-hosted server:

```bash
# Bash: do not put the key in shell history or the process argument list.
read -rs -p 'Connection key: ' KEY; printf '\n'
printf '%s\n' "$KEY" | php bin/fonitas-connect.php APPLICATION_PUBLIC_UUID
unset KEY
```

The operator must use an existing protected directory outside public/. The default path is var/fonitas-binding.json (container creates var/); an absolute FONITAS_BINDING_FILE can override it. The CLI writes atomically with mode 0600. Set owner/group and mode 0640 so the Apache service group can read it; ensure neither web user nor its group can modify the file or its parent. With containers, mount a durable private directory at /var/www/fonitas/var (or configure an absolute mounted path); do not rely on the disposable container layer. Never commit, copy into public/, or log the credential. Use private backups. Replacement must use the same application and configured origin/base; the operator reruns the CLI with a newly issued key. If activation consumes a key but local validation/save fails, obtain a new key. Revoke compromised credentials centrally; don't delete local checkout history to rotate credentials. Web requests cannot activate/rebind an installation.

## User flow and limits

- /en/shop and /de/shop: show only offers belonging to the configured application. An unbound or unavailable shop fails closed. Foreign listings, invalid contracts and unsupported prices fail closed; legacy caller-priced offers are excluded. EUR base prices use integer minor units, with advertised discount, period, trial and support details; do not calculate final totals/tax.
- A verified local account submits an offer ID with STCMS CSRF. The server independently reloads catalogue and verifies the installation immediately before requesting the central checkout. No browser-specified price, currency, customer, application or idempotency key is accepted. An explicit link to the validated HTTPS Stripe Checkout host is rendered for a pending Stripe session; no server follow or automatic browser redirect. Free/trial references are not entitlements. Central emails and central hosted checkout handle transaction delivery; local authentication mail remains local.
- /en/account/commerce and /de/account/commerce: local checkout attempts, at most 50 for the authenticated customer and bound app. An accepted reference only means a validated central response was recorded. No payment or license status, URL, invoice, or subscription is persisted or invented.
- Before crossing the network, reserve a random stable idempotency key under a unique (customer, application, offer) constraint. Retries reuse it even after response loss. A conflicting central receipt fails closed. MVP allows one logical checkout per user/application/offer; renewal, multiple purchases of the same offer, expired sessions, central price changes, cancellation and recovery of an uncertain order require explicit central reconciliation. Do not mint a fresh key blindly.
- Central's guest checkout is not atomically bound to the local installation validation. Revocation between the verification and the central POST is possible; this never grants local access/entitlement. Edge-level rate limiting/monitoring for public store and distributed abuse mitigation are pilot deployment work.

## Phase 4B1 — scoped purchase grants

Requires the central Symfony [PR #69](https://github.com/gemvc/symfony_fonitas/pull/69) contract and deployment. Use the existing migration installer to apply 007; grant the runtime SELECT, INSERT, UPDATE, DELETE on oem_purchase_grants. The local site keeps all identity and password data local. The buyer submits the direct central signed purchase URI or Fonitas website recovery fragment via a CSRF-protected POST at /en/account/licenses (also /de). The signed link is not fetched, stored or shown again. The server sends it with the verified local email and a fresh random per-purchase grant credential. The installation token alone cannot read a purchase.

The local MySQL table stores the credential server-side, scoped to local account, app and license. A pending attempt is not proof of purchase; the detail route obtains live central validity and reconciles a lost attach response using the same token. Central grants expire after 90 days; a fresh purchase recovery link is necessary for reattachment after expiry or revocation. A fresh signed link is also required to rotate a remote grant to a new credential. Revoking removes only dashboard access. Keep the local DB and private binding outside web root, backups encrypted and restricted: the database stores a sensitive grant token but the separate installation credential is also required. No central account, raw license key, payment status or fake invoice. The view requests exactly one license at a time; the listing uses local references, not cached validity. Before central deployment, these routes fail closed.

## Phase 4B2 — remaining central contract

Design and review the remaining Finance and subscription-management operations with the owner: extend buyer-consented scoped access without making the installation token a buyer credential. Define authoritative invoice and subscription read/management and purchase reconciliation. Never infer ownership by email alone or give the installation token buyer permissions. Establish what customer data leaves the installation, retention and deletion. Implement only after approval and test in a controlled environment with synthetic accounts, including cross-app/customer denials. Phase 4 is not fully complete without this contract.

## Verification

Run bash tests/http-smoke.sh with Docker Compose, OpenSSL, curl and Python 3. It generates an isolated CI CA and TLS endpoint (no public fixture port), and tests activation, bound catalogue, verified local identity, CSRF, checkout field tampering, network failure/retry, malformed URLs, foreign catalogue/binding, token revocation, free checkout and private history. It runs the existing Apache/MySQL/Mailpit lifecycle tests too on PHP 8.4 and 8.5. No real central credentials or payments are used.
