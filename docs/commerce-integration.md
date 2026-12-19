# Phase 4A — Bound catalogue and central checkout

Status: implementation in this repository; controlled contract fixture, not a live payment or production security certification. Phase 4 remains **partial**: Phase 4B1 provides buyer-scoped license validity; Phase 4B2A adds read-only billing for that purchase with the corresponding central APIs. Phase 4B2B1 reconciles an existing checkout via the retry journal; expired/new sessions and subscription mutations remain pending.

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

Deploy the app to its own canonical HTTPS origin; configure the installation's local SMTP and MySQL as before. Set API_BASE_URL to https://api.fonitas.com/api/v1 (old installations may have omitted /api/v1); in production this is the only supported central base. Keep STCMS upstream identity disabled. Set APP_PUBLIC_URL to the exact registered canonical scheme/host/port; omit default ports and use lowercase host. The local site's production runtime requires a valid installation certificate. Ordinary central communication outages may use only the permitted signed offline window; storefront operations still require their central contracts to be available. See [runtime license](selfhosted-runtime-license.md).

Back up the DB and invoke the existing installer with migration credentials. The new immutable 006 migration creates commerce_checkout_attempts. Add SELECT, INSERT, UPDATE on this table to the existing runtime grants (no new DDL grants). Existing identity and mail data are unchanged.

Through an authorized central developer account obtain a connection key for the specific registered origin and application. The operator must independently know the application's public UUID. On the self-hosted server:

```bash
# Bash: do not put the key in shell history or the process argument list.
read -rs -p 'Connection key: ' KEY; printf '\n'
printf '%s\n' "$KEY" | php bin/fonitas-connect.php APPLICATION_PUBLIC_UUID
unset KEY

# List bound application UUIDs or remove one without deleting local DB history:
php bin/fonitas-connect.php --list
php bin/fonitas-connect.php --remove APPLICATION_PUBLIC_UUID
```

The operator must use an existing protected directory outside public/. The default path is var/fonitas-binding.json (container creates var/); an absolute FONITAS_BINDING_FILE can override it. The store uses version 2 JSON to hold one or more `(application_id, token)` bindings for the same configured origin/API base (while remaining backward-compatible when reading legacy single-application v1 files). Running `bin/fonitas-connect.php` with a new application UUID adds that application; running it with an already-bound UUID rotates its token without affecting other bound applications. The CLI writes atomically with mode 0600. Set owner/group and mode 0640 so the Apache service group can read it; ensure neither web user nor its group can modify the file or its parent. With containers, mount a durable private directory at /var/www/fonitas/var (or configure an absolute mounted path); do not rely on the disposable container layer. Never commit, copy into public/, or log credentials. Use private backups. If activation consumes a key but local validation/save fails, obtain a new key. Revoke compromised credentials centrally; don't delete local checkout history to rotate or remove credentials. Web requests cannot activate, add, or remove application bindings.

## User flow and limits

- /en/shop and /de/shop: show only offers belonging to the installation's bound application(s). When one application is bound, `/en/shop` renders its catalogue directly; when multiple applications are bound, `/en/shop` lists all bound applications and each application is also available at `/{lang}/shop/{application_id}`. An unbound or unavailable shop fails closed. Foreign listings outside the installation's bound application IDs, invalid contracts and unsupported prices fail closed; legacy caller-priced offers are excluded. EUR base prices use integer minor units, with advertised discount, period, trial and support details; do not calculate final totals/tax.
- A verified local account submits an offer ID (and, in multi-app mode, a server-bound `application_id` via `POST /{lang}/shop/checkout` or `POST /{lang}/shop/{application_id}/checkout`) with STCMS CSRF. The server independently reloads catalogue and verifies the exact application binding immediately before requesting the central checkout. No browser-specified price, currency, customer, arbitrary unbound application or idempotency key is accepted. An explicit link to the validated HTTPS Stripe Checkout host is rendered for a pending Stripe session; no server follow or automatic browser redirect. Free/trial references are not entitlements. Central emails and central hosted checkout handle transaction delivery; local authentication mail remains local.
- /en/account/commerce and /de/account/commerce: local checkout attempts across bound applications, at most 50 for the authenticated customer. An accepted reference only means a validated central response was recorded. No payment or license status, URL, invoice, or subscription is persisted or invented.
- Before crossing the network, reserve a random stable idempotency key under a unique (customer, application, offer) constraint. Retries reuse it even after response loss. A conflicting central receipt fails closed. MVP allows one logical checkout per user/application/offer; renewal, multiple purchases of the same offer, expired sessions, central price changes, cancellation and expired-session replacement require separate central contracts; see 4B2B1 for recovery of recorded checkout state. Do not mint a fresh key blindly.
- Central's guest checkout is not atomically bound to the local installation validation. Revocation between the verification and the central POST is possible; this never grants local access/entitlement. Edge-level rate limiting/monitoring for public store and distributed abuse mitigation are pilot deployment work.

## Phase 4B1 — scoped purchase grants

Requires the central Symfony [PR #69](https://github.com/gemvc/symfony_fonitas/pull/69) contract and deployment. Use the existing migration installer to apply 007; grant the runtime SELECT, INSERT, UPDATE, DELETE on oem_purchase_grants. The local site keeps all identity and password data local. The buyer submits the direct central signed purchase URI or Fonitas website recovery fragment via a CSRF-protected POST at /en/account/licenses (also /de). The signed link is not fetched, stored or shown again. The server sends it with the verified local email and a fresh random per-purchase grant credential. The installation token alone cannot read a purchase.

The local MySQL table stores the credential server-side, scoped to local account, app and license. A pending attempt is not proof of purchase; the detail route obtains live central validity and reconciles a lost attach response using the same token. Central grants expire after 90 days; a fresh purchase recovery link is necessary for reattachment after expiry or revocation. A fresh signed link is also required to rotate a remote grant to a new credential. Revoking removes only dashboard access. Keep the local DB and private binding outside web root, backups encrypted and restricted: the database stores a sensitive grant token but the separate installation credential is also required. No central account or raw license key. The license view is not payment confirmation or an invoice. The view requests exactly one license at a time; the listing uses local references, not cached validity. Before central deployment, these routes fail closed.

## Phase 4B2A — read-only purchase billing

Requires deployment of central Symfony [PR #70](https://github.com/gemvc/symfony_fonitas/pull/70), after PR #69. No new local migration. Under the existing verified local session, bound application and per-purchase grant, call these installation-authenticated POST endpoints with the grant token in the JSON body:

| Endpoint suffix (after /developer-panels/oem/purchases/{license-id}) | Read |
| --- | --- |
| /billing | Exact purchase checkout status, original net checkout amount (not tax-inclusive invoice total), paid date, recorded paid period, up to 100 invoice references, whether a Stripe subscription exists |
| /invoice | Exact recorded invoice ID; centrally verified paid EUR invoice and hosted invoice URL |
| /subscription | Live status and cancel-at-period-end flag for the exact central Stripe subscription |

The customer navigates from license details to /{en,de}/account/licenses/{license-id}/billing. Opening an invoice uses a CSRF-protected POST and displays an explicit HTTPS link on invoice.stripe.com, never a redirect or server-side fetch. The subscription page is read-only. Errors fail closed; no provider credentials, customer-wide data, grant token, customer or subscription IDs, or hosted invoice URL are persisted or logged. The URL is delivered only in the private, no-store, no-referrer response and should be treated as sensitive. The payment state, paid period and live subscription status do not determine license validity. The central Payment module remains authoritative; the Finance ledger is not used as a substitute for buyer invoices. Free purchases have no Stripe invoice or subscription. Older invoices may be unavailable if their recorded provider references or ownership metadata cannot be verified.

The local HTTP suite uses a synthetic HTTPS central fixture, including denial of cross-customer reads, wrong application responses, unknown invoice IDs, unsafe URLs and revoked grants; it does not send money or use live Stripe credentials.

## Phase 4B2B1 — checkout journal reconciliation

Requires central Symfony [PR #71](https://github.com/gemvc/symfony_fonitas/pull/71) and deployment. No local or central migration. The verified local customer selects **Check payment status** (EN/DE) on their own checkout history. The CSRF-protected POST /{en,de}/account/commerce/reconcile takes only the offer reference. The server requires the matching existing journal row under the current customer and bound app, reads its original random 256-bit idempotency key and verified local email, and sends those with the offer ID, installation bearer and canonical Origin to POST /developer-panels/oem/checkouts/reconcile. A browser cannot provide the capability or override the buyer/application reference. Local rate limits and central rate limits apply. The actual checkout must match app, offer, email and key; the installation credential, checkout UUID or email alone is insufficient. Guest checkouts do not record originating installation IDs, so the existing key is the order-specific proof in addition to the application-bound installation. Protect it like a secret; do not expose it in the browser or logs.

This endpoint retrieves only an existing checkout. It never calls checkout start/confirm, payment delivery or Stripe, creates a new key, or changes the state. It works independently of the current catalogue and offers, and the platform verifies the returned app and offer, exact immutable checkout reference and provider, status and paid-date consistency. It compare-and-records an initially lost receipt; mismatched existing IDs/providers fail closed. No financial status or hosted link is persisted. The page shows central recorded PENDING, PAID or FAILED (not license delivery confirmation); a pending Stripe checkout may display its previously recorded, origin-validated hosted link. The link can already be expired. If no row/link is found, the user may explicitly retry the same offer through the existing start flow using the same key. No replacement Stripe session or fresh key is automatically minted; reconciliation does not resolve a webhook that has not yet been received or processed. Successful payment still requires the separate signed purchase link for entitlement and billing.

Controlled smoke tests cover lost response, missing reference, no current catalogue, customer isolation, paid/failed/pending states, free checkout, absent/unsafe links, conflicting reference and wrong application. No live payment or real Stripe credential is used.

## Phase 4B2B2 — remaining separate contracts

Define expired-session replacement and multiple purchases of the same offer, and separately approved subscription mutations. Do not silently extend the existing read grant to allow cancellation, renewal changes or customer-wide billing portal access. No email-only ownership checks or central customer-wide portal links. Establish consent, app-specific write authorization, retention and deletion before implementation. Phase 4 remains partial until the owner-approved remaining contract and production pilot.
