# Developer Central Workspace Bridge (M5–M10)

The **Developer Central Workspace Bridge** (`src/DeveloperBridge/`) allows the local platform **Owner** to manage central Fonitas platform operations directly from their self-hosted admin panel without exposing central credentials or JWTs to browser JavaScript.

All customer-facing content, local accounts, local support tickets, help docs, galleries, and local email marketing remain strictly on the developer's host (Edge-First architecture). Only central bottleneck operations are bridged to the central Fonitas REST API (`/api/v1/*`).

---

## 1. Security & Session Architecture (M5 + Phase 09–13 RBAC)

- **Central Panel Staff RBAC (`PanelAuthContext` + `PanelGuard`):**
  - `/{lang}/admin/fonitas` accepts both the local `Owner` and centrally assigned Fonitas Panel Staff (no local `identity_users` account required). On login/MFA/org-switch, `PanelAuthClient::issueAndCache()` verifies and caches an Ed25519 `fonitas-panel-auth+jwt` assertion (5-minute online active/revocation recheck, 24-hour max offline grace). See [`docs/central-panel-staff-auth.md`](central-panel-staff-auth.md).
  - `/{lang}/admin/fonitas/apps*`, `/marketing*`, `/support*` require `PANEL_ADMIN` (`system` capability).
  - `/{lang}/admin/finance*` accepts `PANEL_ADMIN` or `PANEL_FINANCE` (`finance` capability).
  - Local `Customer` accounts receive HTTP `403`.
- **Zero credential retention:** Developer/staff email/password (and optional 6-digit TOTP MFA code) are sent once to `POST /api/v1/auth/login` (and `POST /api/v1/auth/mfa/verify`) and are never persisted locally.
- **Private server-side encrypted token store (`0600`, `flock` + `fsync`, `XChaCha20-Poly1305`):** `CentralSessionStore` writes encrypted tokens outside `public/` with strict `0600` permissions (`var/developer-central-session.json` for local Owner; isolated `var/panel-central-<slotId>.json` per concurrent central staff session). Paths inside `public/` are rejected.
- **Zero token leakage to templates:** `CentralSession::forView()` strips `access_token` and `refresh_token` before passing metadata to Twig templates.
- **Automatic `401` refresh rotation with concurrent deduplication:** Both `CentralApiClient::authenticatedRequest()` and `CentralApiClient::authenticatedMultipartFiles()` (zero-RAM `CURLFile` streaming up to 200 MB) transparently rotate tokens under an exclusive file lock once on HTTP `401`.
- **Strict CSRF, rate limiting & POST allowlisting:** Login/MFA routes are rate-limited (`central_login`, `central_mfa`), every mutating route requires a valid STCMS CSRF token, and POST routes are explicitly allowlisted in `public/index.php` via `Controller::allowsPost($path)`.

---

## 2. Module & Route Map (M5–M10)

Here `{lang}` is `en` or `de`, and all IDs are strictly validated UUIDs.

### M5 — Workspace Sign-In & Organization Selector (`DeveloperBridgeController`)

| Local Route | Method | Central Fonitas API (`/api/v1`) |
| --- | --- | --- |
| `/{lang}/admin/fonitas` | `GET` | `GET /organizations?page=1&per_page=100`, `GET /applications?page=1&per_page=100` |
| `/{lang}/admin/fonitas/login` | `POST` | `POST /auth/login` |
| `/{lang}/admin/fonitas/mfa` | `POST` | `POST /auth/mfa/verify` |
| `/{lang}/admin/fonitas/mfa-cancel` | `POST` | Clears pending MFA challenge |
| `/{lang}/admin/fonitas/organization` | `POST` | Switches active organization in `CentralSessionStore` |
| `/{lang}/admin/fonitas/disconnect` | `POST` | `POST /auth/logout` + clears local session file |

### M6 — Central App Creation, Binaries & Sales Matrix (`CentralAppController` + `CentralAppsClient`)

| Local Route | Method | Central Fonitas API (`/api/v1`) |
| --- | --- | --- |
| `/{lang}/admin/fonitas/apps/new` | `GET` | Renders new central application draft form |
| `/{lang}/admin/fonitas/apps/create` | `POST` | `POST /applications` |
| `/{lang}/admin/fonitas/apps/{appId}` | `GET` | `GET /applications/{id}`, `/versions`, `/artifacts`, `/history`, `/contracts`, `/publishing-requests`, `/commercial/sales-matrix`, `/gallery/listings` |
| `/{lang}/admin/fonitas/apps/{appId}/update` | `POST` | `PATCH /applications/{id}` (when `DRAFT` or `CHANGES_REQUESTED`) |
| `/{lang}/admin/fonitas/apps/{appId}/icon` | `POST` | `POST /applications/{id}/icon` (multipart PNG/ICO, max 5 MB) |
| `/{lang}/admin/fonitas/apps/{appId}/cover` | `POST` | `POST /applications/{id}/cover` (multipart image, max 15 MB) |
| `/{lang}/admin/fonitas/apps/{appId}/{submit,resubmit,archive}` | `POST` | `POST /applications/{id}/{submit,resubmit,archive}` |
| `/{lang}/admin/fonitas/apps/{appId}/versions/create` | `POST` | `POST /applications/{id}/versions` |
| `/{lang}/admin/fonitas/apps/{appId}/versions/{versionId}/artifacts/upload` | `POST` | `POST /application-versions/{versionId}/artifacts/upload` (`BINARY` ≤ 200 MB / `SCREENSHOT` ≤ 15 MB) |
| `/{lang}/admin/fonitas/apps/{appId}/versions/{versionId}/artifacts/{artifactId}/delete` | `POST` | `DELETE /application-versions/{versionId}/artifacts/{artifactId}` |
| `/{lang}/admin/fonitas/apps/{appId}/gallery/opt-in` | `POST` | `POST /gallery/listings` |
| `/{lang}/admin/fonitas/apps/{appId}/gallery/{listingId}/close` | `POST` | `POST /gallery/listings/{listingId}/close` |
| `/{lang}/admin/fonitas/apps/{appId}/offers/activate` | `POST` | `POST /commercial/applications/{id}/sales-offers/activate` |
| `/{lang}/admin/fonitas/apps/{appId}/offers/{offerId}/deactivate` | `POST` | `POST /commercial/sales-offers/{offerId}/deactivate` |

### M7 — QA Testing Requests & Web Application Publishing (`WEB_APPLICATION`)

| Local Route | Method | Central Fonitas API (`/api/v1`) |
| --- | --- | --- |
| `/{lang}/admin/fonitas/apps/{appId}/versions/{versionId}/submit-for-qa` | `POST` | `POST /application-versions/{versionId}/submit-for-qa` |
| `/{lang}/admin/fonitas/apps/{appId}/qa/tester` | `POST` | `POST /qa/testers` |
| `/{lang}/admin/fonitas/apps/{appId}/qa/assign` | `POST` | `POST /qa/assignments` |

**Web Application (`WEB_APPLICATION`) Publishing:**
- Declare `WEB` in the application's `platforms[]`.
- Opt the application into the Fonitas Gallery (`OPEN`).
- Activate a **paid subscription** Sales Matrix offer with `covered_platforms: ["WEB"]` (enforced via `web_app_mode`) and `web_domain_limit` (`1..10000`). Non-`WEB` platform combinations with `web_domain_limit` are rejected before calling the central API (`web_offer_invalid`).
- When `WEB` is declared on an application, `templates/developer_bridge/app_detail.twig` displays a 3-step Web Application readiness checklist and a pre-filled `fonitas/web-license:^1.0` (`purpose: WEB_APPLICATION`) configuration snippet with the exact `application_id`.

### M8 — Store Publishing Requests (Apple App Store, Google Play, Microsoft Store)

| Local Route | Method | Central Fonitas API (`/api/v1`) |
| --- | --- | --- |
| `/{lang}/admin/fonitas/apps/{appId}/publishing/create` | `POST` | `POST /applications/{id}/publishing-requests` (`APPLE`, `GOOGLE`, `MICROSOFT`) |
| `/{lang}/admin/fonitas/apps/{appId}/publishing/{requestId}/validate` | `POST` | `POST /publishing-requests/{requestId}/checklist/validate` (`STORE_LISTING`, `ASSETS`, `BUILD`, `QA`) |
| `/{lang}/admin/fonitas/apps/{appId}/publishing/{requestId}/submit` | `POST` | `POST /publishing-requests/{requestId}/submit` |

### M9 — Finance, Sales Analytics & Payouts (`CentralFinanceController` + `CentralFinanceClient`)

| Local Route | Method | Central Fonitas API (`/api/v1`) |
| --- | --- | --- |
| `/{lang}/admin/finance` | `GET` | `GET /finance/revenue` (optional `?application_id={uuid}`), `GET /settlements` |
| `/{lang}/admin/finance/calculations/create` | `POST` | `POST /finance/calculations` |
| `/{lang}/admin/finance/refunds/create` | `POST` | `POST /finance/refunds` |
| `/{lang}/admin/finance/settlements/calculate` | `POST` | `POST /settlements/calculate` |
| `/{lang}/admin/finance/settlements/{settlementId}/generate-statement` | `POST` | `POST /settlements/{id}/generate-statement` |
| `/{lang}/admin/finance/settlements/{settlementId}/request-payment` | `POST` | `POST /settlements/{id}/request-payment` (`BANK_TRANSFER`) |
| `/{lang}/admin/finance/settlements/{settlementId}/retry-payment` | `POST` | `POST /settlements/{id}/retry-payment` |

Per-currency balance summaries (`gross_total`, `owner_share_total`, `paid_total`, `pending_payout_total`) are aggregated using exact integer minor-unit arithmetic (never `float`).

### M10 — Central Marketing & Developer-to-Fonitas Support (`CentralGrowthSupportController` + `CentralGrowthSupportClient`)

| Local Route | Method | Central Fonitas API (`/api/v1`) |
| --- | --- | --- |
| `/{lang}/admin/fonitas/marketing` | `GET` | `GET /marketing/requests`, `GET /marketing/campaigns`, `GET /influencer/attributions` |
| `/{lang}/admin/fonitas/marketing/requests/create` | `POST` | `POST /marketing/requests` |
| `/{lang}/admin/fonitas/marketing/requests/{requestId}/submit` | `POST` | `POST /marketing/requests/{id}/submit` |
| `/{lang}/admin/fonitas/marketing/campaigns/create` | `POST` | `POST /marketing/campaigns` |
| `/{lang}/admin/fonitas/marketing/campaigns/{campaignId}/{channels,promotions,discount-codes}` | `POST` | `POST /marketing/campaigns/{id}/{channels,promotions,discount-codes}` |
| `/{lang}/admin/fonitas/support` | `GET` | `GET /support/workspaces`, `GET /support/workspaces/{id}/tickets`, `GET /support/tickets/{id}/messages` |
| `/{lang}/admin/fonitas/support/workspaces/{workspaceId}/tickets/create` | `POST` | `POST /support/workspaces/{id}/tickets` |
| `/{lang}/admin/fonitas/support/tickets/{ticketId}/messages` | `POST` | `POST /support/tickets/{id}/messages` |

---

## 3. Unit Tests (CI-Verified on PHP 8.4 & 8.5)

```bash
php tests/developer-bridge-unit.php
php tests/central-app-m6-unit.php
php tests/central-qa-m7-unit.php
php tests/central-publishing-m8-unit.php
php tests/central-finance-m9-unit.php
php tests/central-growth-support-m10-unit.php
```
