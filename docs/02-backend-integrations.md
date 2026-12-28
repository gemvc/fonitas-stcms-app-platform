# Central Backend Integrations, Licensing, Staff SSO & Developer Bridge

This document covers every REST contract between `fonitas-stcms-app-platform` and the central `symfony_fonitas` backend (`/api/v1`). Exact schemas and status codes are governed by `symfony_fonitas/contracts/openapi/fonitas-v1.yaml`.

## 1. Transport, Issuers & Authentication Boundaries

- **Central API Base:** Fixed HTTPS `API_BASE_URL=https://api.fonitas.com/api/v1` in production (the runtime client refuses non-HTTPS or mismatched bases outside the local development fixture).
- **JWKS Issuers:**
  - `web_v1` runtime licensing: `FONITAS_WEB_ISSUER` (default `https://web-license.fonitas.com`) → `/.well-known/jwks.json`
  - `legacy` runtime licensing: `API_BASE_URL` origin (`https://api.fonitas.com`) → `/.well-known/jwks.json`
  - Panel Staff SSO assertions: `FONITAS_PANEL_ISSUER` (defaults to `API_BASE_URL` origin) + `GET /api/v1/developer-panels/oem/jwks`
- **Transport Hardening:** Verified system TLS peer/hostname checks, HTTPS only, no redirect following or client-selected proxies, bounded response sizes and timeouts, and zero central credentials exposed to browser HTML/JS.

| Client / Flow | Auth Mechanism | Server-Side Storage |
| --- | --- | --- |
| Runtime license (`web_v1` / `legacy`) | Enrollment key (activate/enroll) or `Authorization: Bearer <runtime_token>` (refresh/deactivate) | `FONITAS_RUNTIME_LICENSE_DIR` (`0700` dir, `0600` state) |
| Central Panel Staff SSO & Developer Bridge | Central `/auth/login` (+ `/auth/mfa/verify`) → access/refresh JWTs + Ed25519 `fonitas-panel-auth+jwt` | `var/panel-staff-sessions.json` + per-slot `var/panel-central-<slotId>.json` (or `var/developer-central-session.json` for local Owner), `0600`, `flock` + `fsync`, encrypted via `DataCipher` |
| OEM application binding | `Authorization: Bearer <fpi_token>` + configured `Origin` header | `FONITAS_BINDING_FILE` (`var/fonitas-binding.json`, `0600`, encrypted via `DataCipher`) |
| Public catalogue & guest checkout | Configured `Origin` header (no bearer forwarded) | `commerce_checkout_attempts` (local MySQL) |
| Buyer purchase grants & read-only billing | OEM bearer + `Origin` + per-purchase `grant_token` (`fpg_`) in JSON body | `oem_purchase_grants` (local MySQL, encrypted `grant_token`) |

## 2. Runtime Licensing (`src/RuntimeLicense/`)

Two strictly separated protocols (no silent fallback or token mixing):

### `web_v1` (Recommended — `fonitas/web-license` v1.0.0)
Auto-selected when `FONITAS_INSTALLATION_ID=<uuid>` is set (or `FONITAS_LICENSE_PROTOCOL=web_v1`).

| Endpoint (`/api/v1`) | Payload / Auth | Result |
| --- | --- | --- |
| `POST /license/web/activate` | `{purpose: "SELFHOSTED_PLATFORM", installation_id, origin, enrollment_key, runtime_token}` (43-char unpadded base64url 32-byte secret persisted first) | `200` `data.token` (`alg: Ed25519`, `typ: fonitas-web-license+jwt`, `aud: fonitas-web-platform`) |
| `POST /license/web/refresh` | `Bearer <runtime_token>` + `{purpose, installation_id, origin}` | `200` refreshed `fonitas-web-license+jwt` |
| `POST /license/web/deactivate` | `Bearer <runtime_token>` + `{purpose, installation_id, origin}` | `204` local state disabled first, upstream revoked, credential erased |

### `legacy` (Backward Compatibility)
Selected when `FONITAS_INSTALLATION_ID` is unset (or `FONITAS_LICENSE_PROTOCOL=legacy`). Uses `POST /license/selfhosted/enroll` and `POST /license/selfhosted/refresh` with `fsh_e_` / `fsh_r_` credentials, `alg: EdDSA`, `typ: JWT`, and `aud: fonitas-selfhosted-runtime`.

### Verification, Offline Grace & Fail-Closed Rules
- Verified claims: `iss`, `aud`, `purpose` (`SELFHOSTED_PLATFORM`), `sub`/`installation_id`/`organization_id`/`jti`, exact canonical `origin`, `kid`, `generation`, `status` (`TRIAL` | `ACTIVE`), `iat`/`nbf`, `valid_until`, `exp`, `refresh_after` (`web_v1` also checks `v: 1`, `binding: "DOMAIN"`, `tier`, `features`, forbids `application_id`, and rejects duplicate JSON keys and private JWK `d`).
- **Exact cutoff:** `offline_grace_until = exp = min(iat + 86400, valid_until)` and `refresh_after = min(iat + 3600, exp)`.
- **Outage vs. Denial:** Transient network failures and HTTP `429`/`5xx` honor a previously verified certificate until `exp` (no rolling grace). HTTP `401`/`403`/`404`, TLS/signature errors, corrupt/missing state, or clock rollback **fail closed** and persist denial across restarts. No failure path deletes local data.
- **Gate scope:** Covers dynamic HTTP, `/health/ready`, `bin/mail-worker.php`, `bin/install.php`, `bin/grant-owner.php`, and `bin/fonitas-connect.php`. `/health/live`, static assets, and `bin/selfhosted-license.php` recovery commands remain accessible.

## 3. Central Panel Staff SSO & Fine-Grained RBAC (`src/PanelAuth/`)

End-customers sign in locally at `/{lang}/auth/login`. Organization owners and invited Portal Staff sign in directly at `/{lang}/admin/fonitas` via central Fonitas SSO — **no local `identity_users` account is required**.

### Roles & Controller Enforcement (`PanelAuthContext` + `PanelGuard`)

| Role | Allowed Business Portal Desks |
| --- | --- |
| `PANEL_ADMIN` | Full access: `AdminController`, `CentralAppController`, `CentralGrowthSupportController`, `IdentityController` (`owner`), `SupportController` (`staff_*`), plus all Content, Finance & Support desks |
| `PANEL_CONTENT` | `CmsController`, `HelpController`, `GalleryController` (incl. unpublished media preview), `AppShowcaseController`, `AppearanceController`, `ThemeStudioController`, `MarketingController` |
| `PANEL_FINANCE` | `CentralFinanceController` (`/{lang}/admin/finance*`) |
| `PANEL_SUPPORT` (`ALL_APPS`) | `SupportController` (all tickets) and `ContactController` (contact inbox) |
| `PANEL_SUPPORT` (`SCOPED_APPS`) | `SupportController` strictly filtered to `allowed_application_ids` |

Dashboard navigation (`templates/dashboard/_sidebar.twig`) filters automatically by active role. After login, staff land on the role-filtered overview at `/{lang}/admin`.

### Ed25519 Assertion Contract (`fonitas-panel-auth+jwt`)
- **Central Endpoints:** `POST /api/v1/organizations/{organizationId}/panel-staff/assertion` (body `{origin, installation_id}`) and public `GET /api/v1/developer-panels/oem/jwks`. Staff management (`GET/PUT/DELETE /organizations/{id}/panel-staff*`) is operated from `Fonitas-developer-panel` at `/panel-staff` (including per-domain `ALL_DOMAINS`/`SCOPED_DOMAINS` scoping enforced centrally).
- **Header & Claims:** `alg: Ed25519`, `typ: fonitas-panel-auth+jwt`, `kid`; claims `iss`, `aud: "fonitas-panel-auth"`, `sub`, `org_id`, `installation_id`, `origin`, `email`, `name`, `active: true`, `roles[]`, `support_scope`, `allowed_application_ids[]`, `iat`, `nbf`, `recheck_after` (`iat + 300`), `exp` (max `iat + 86400`).
- **5m Online Recheck / 24h Offline Grace:** Zero network calls within 5 minutes; after `recheck_after`, `PanelAuthClient::resolve()` silently refreshes. On `401`/`403`/`404` (revoked/deactivated in Fonitas), access terminates immediately; on `5xx`/outage, the verified Ed25519 assertion remains valid up to `exp` (max 24h).

## 4. OEM Application Binding & Buyer Commerce (`src/FonitasIntegration/`, `src/CustomerDashboard/`)

Each application to be sold is bound via `bin/fonitas-connect.php APPLICATION_UUID` (multi-app `BindingStore` v2).

| Endpoint (`/api/v1`) | Auth / Payload | Purpose |
| --- | --- | --- |
| `POST /developer-panels/oem/activate` | `Origin` + `connection_key` (`fpk_`) | Returns app-bound `installation_token` (`fpi_`) |
| `GET /developer-panels/oem/application` | OEM bearer + `Origin` | Verifies bound `public_id`, `name`, `slug`, `status` |
| `GET /catalog/applications` | `Origin` (no bearer) | Fetches OPEN opted-in eligible EUR licensed offers |
| `POST /payments/checkouts` | `Origin`; `offer_id`, verified `buyer_email`, `EUR`, local 64-hex `idempotency_key` | Starts central Stripe/FREE guest checkout (server-controlled price) |
| `POST /developer-panels/oem/checkouts/reconcile` | OEM bearer + `Origin`; `offer_id`, `buyer_email`, original `idempotency_key` | Read-only status (`PENDING`/`PAID`/`FAILED`) & recorded pending checkout link |
| `POST /developer-panels/oem/purchases/{licenseId}/attach` | OEM bearer + `Origin`; `grant_token` (`fpg_`), `signed_url`, `buyer_email` | `204` attaches buyer's signed purchase link (90-day grant) |
| `POST /developer-panels/oem/purchases/{licenseId}/{view,revoke,billing,invoice,subscription}` | OEM bearer + `Origin`; `grant_token` (+ `invoice_id` for `/invoice`) | Live license validity, grant revoke, read-only billing summary, verified `invoice.stripe.com` link, live Stripe subscription status |

**Strict Commerce Rules:** Never accept browser-supplied prices, currencies, arbitrary app IDs, or idempotency keys. Local DB never stores raw app license keys, Stripe secrets, or hosted invoice URLs. Free purchases have no Stripe invoice/subscription.

## 5. Developer Central Workspace Bridge (M5–M10, `src/DeveloperBridge/`)

All mutating routes require STCMS CSRF; login/MFA routes are rate-limited (`central_login`, `central_mfa`); `CentralApiClient` performs one locked `401` token refresh automatically and streams binary uploads via `CURLFile` (zero-RAM up to 200 MB).

| Milestone & Controller | Local Routes (`/{lang}/...`) | Central APIs (`/api/v1/...`) |
| --- | --- | --- |
| **M5** `DeveloperBridgeController` | `GET /admin/fonitas`; `POST /admin/fonitas/{login,mfa,mfa-cancel,organization,disconnect}` | `POST /auth/{login,mfa/verify,logout}`, `GET /organizations?page=1&per_page=100`, `GET /applications?page=1&per_page=100`. Session organization is pinned to the licensed installation; `POST .../organization` does not switch orgs. |
| **M6** `CentralAppController` | `GET /admin/fonitas/apps/{new,{appId}}`; `POST .../apps/create`, `.../{update,icon,cover,submit,resubmit,archive}`, `.../versions/create`, `.../artifacts/{upload,{id}/delete}`, `.../gallery/{opt-in,{id}/close}`, `.../offers/{activate,{id}/deactivate}` | `/applications*`, `/application-versions/{id}/artifacts*`, `/gallery/listings*`, `/commercial/sales-matrix`, `/commercial/applications/{id}/sales-offers/activate`, `/commercial/sales-offers/{id}/deactivate` |
| **M7** `CentralAppController` (QA & Web Apps) | `POST .../versions/{vId}/submit-for-qa`, `.../qa/{tester,assign}` | `POST /application-versions/{vId}/submit-for-qa`, `POST /qa/{testers,assignments}`, `GET /applications/{id}/history` (plus `WEB_APPLICATION` checklist & `fonitas/web-license` config snippet for `WEB` offers) |
| **Test request** `TestRequestController` | `GET /admin/fonitas/test` | Reads `GET /applications/{id}` when a Fonitas SSO session exists, to check central data practices. Does not call `submit-for-qa` in this build. |
| **M8** `CentralAppController` (Stores) | `POST .../publishing/create`, `.../publishing/{reqId}/{validate,submit}` | `GET /applications/{id}/contracts`, `POST /applications/{id}/publishing-requests`, `POST /publishing-requests/{id}/{checklist/validate,submit}` (`APPLE`, `GOOGLE`, `MICROSOFT`) |
| **M9** `CentralFinanceController` | `GET /admin/finance`; `POST /admin/finance/{calculations/create,refunds/create,settlements/calculate,settlements/{id}/{generate-statement,request-payment,retry-payment}}` | `GET /finance/revenue`, `GET /settlements`, `POST /finance/{calculations,refunds}`, `POST /settlements/{calculate,{id}/generate-statement,{id}/request-payment,{id}/retry-payment}` (exact integer minor-unit summaries) |
| **M10** `CentralGrowthSupportController` | `GET /admin/fonitas/{marketing,support}`; `POST .../marketing/{requests/create,requests/{id}/submit,campaigns/create,campaigns/{id}/{channels,promotions,discount-codes}}`; `POST .../support/{workspaces/{id}/tickets/create,tickets/{id}/messages}` | `/marketing/{requests,campaigns}*`, `/influencer/attributions`, `/support/workspaces*`, `/support/tickets/{id}/messages` |

## 6. Error Handling & Retry Matrix

| HTTP / Transport Outcome | Correct Action |
| --- | --- |
| `200` / `201` / `204` | Validate schema & subject UUIDs; never trust unchecked fields |
| `401` | Central session client refreshes once under `flock`; runtime license & Panel Staff definitive `401` fail closed immediately |
| `403` / `404` | Inspect structured `error.code`; never bypass; runtime/staff denial clears access immediately |
| `409` / `422` | Stale agreement/precondition or validation error; re-read state and fix inputs (never silently mutate idempotent order intent) |
| `429` / `5xx` / timeout | Treat uncertain mutations as unknown (reconcile with same idempotency key); runtime license & Panel Staff use cached Ed25519 validity only until signed `exp` |
| TLS / signature / malformed JSON | Fail closed; never treat as transient outage |
