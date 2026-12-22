# Fonitas Selfhosted App Platform — Product Roadmap (A to Z)

> **Core Architecture Principle (Edge-First / Host Offloading):**
> All per-application content, media, customer accounts, ticketing, help/docs, marketing emails, website CMS pages, and theme customization live on the **developer's own host** (`fonitas-stcms-app-platform`).
> The central Fonitas backend (`symfony_fonitas`) handles only central bottleneck operations (licensing, payments, OEM app registration, QA testing, store publishing, settlements, and developer-to-Fonitas support) via its existing REST APIs.

## Current Baseline (`main`)

- Installer & Setup Wizard (`install.php` + Runtime License Gate with 24h outage grace)
- Local Identity (Register, Email Verification, Login, Password Reset, Roles: `Customer`, `Support`, `Owner`)
- Storefront, Multi-App OEM Binding, Stripe Guest Checkout, Checkout History & Reconciliation
- Customer Licenses, Billing Summary, Invoice Links, Subscription Status
- Local Image Gallery (name, title, link, description, image upload stored in MySQL with ETag/304)
- Local Support & Ticketing + Support Staff Management + Analytics + Async SMTP Mail Worker
- Local Help / Docs & FAQ + Contact Form & Owner Inbox + Bilingual CMS Static Pages
- Brand Logo + Appearance & Theme Engine (10 Color Palettes + 10 Font Palettes + Custom Themes)

---

## Milestones (Focused, One PR per Milestone)

### Part 1 — 100% Host-Side Developer Platform Capabilities (Completed & Merged)
1. **M1 — Quick-Start Onboarding & Unified Theme UI (`MERGED`, PR #26):**
   - Guided 5-step Post-Install Onboarding Checklist in Owner Dashboard (`/{lang}/admin`).
   - Full Theme Engine (`ThemeContext` + `--fn-*` tokens) unification across all 12 admin & public module templates and responsive polish.
2. **M2 — App Showcase, Install Guides, Platforms & Local Releases (`MERGED`, PR #27):**
   - Dedicated per-app product pages (`/{lang}/apps/{slug}`) with description, supported platforms, system requirements, installation steps, app-scoped gallery, local changelog/releases, and pricing/plans.
3. **M3 — Email Template Designer & Local Marketing Campaigns (`MERGED`, PR #28):**
   - Visual/structured Email Template Editor (`/{lang}/admin/marketing`) for welcome/thank-you emails, release announcements, and hot offers (EN/DE, branded with developer's logo & colors).
   - Local customer campaign & newsletter broadcaster via `bin/mail-worker.php` with unsubscribe compliance (`/{lang}/unsubscribe`) and delivery logs.
4. **M4 — Theme Installer & Custom Template Builder (`MERGED`, PR #29):**
   - Safe ZIP Theme Installer (`/{lang}/admin/themes`) allowing Twig + CSS + `theme.json` only (no arbitrary PHP execution).
   - Built-in Theme Studio to clone `default`, customize colors/fonts/header/footer/CSS variables, live preview, and export ZIP.
- **Official `fonitas-web-license` v1.0.0 Runtime Protocol & PHP SDK (`MERGED`, PR #31, #33, #34):**
  - Adopted `fonitas-web-license` v1.0.0 (`SELFHOSTED_PLATFORM`, `/api/v1/license/web/{activate,refresh,deactivate}`, `alg: Ed25519`, `typ: fonitas-web-license+jwt`, `aud: fonitas-web-platform`) verified in CI against official conformance vectors (`tests/fixtures/web-license/`).
  - Added dedicated `FONITAS_WEB_ISSUER` support (distinct from `API_BASE_URL`), `web_v1` support in `installer/SetupActivation.php` & `installer/BrowserSetup.php`, opaque Stripe checkout URL parity (central PR #87), and M5 `per_page=100` (PR #33).
  - Integrated the standalone `fonitas/web-license` (`1.0.0`, `gemvc/fonitas-web-license-php`) Composer SDK directly into `WebLicenseCertificate` and `WebLicenseAuthority` (PR #34).

### Part 2 — Central Bottleneck Integrations (Consuming Existing `symfony_fonitas` APIs)
5. **M5 — Developer Central Workspace Bridge (`MERGED`, PR #30):**
   - Owner-only central Fonitas sign-in (`/{lang}/admin/fonitas`) via `/api/v1/auth/login` + 2FA (`/auth/mfa/verify`), automatic `/auth/refresh` token rotation in private `0600` server storage, organization selector (`/organizations`), and central applications view (`/applications?page=1&per_page=100`).
6. **M6 — App Creation, Binary Uploads & Pricing/Plans/Discounts (`MERGED`, PR #36):**
   - Create/edit central apps (`/{lang}/admin/fonitas/apps/new`, `/{lang}/admin/fonitas/apps/{appId}` → `/applications`, `/icon`, `/cover`, `/submit`, `/resubmit`, `/archive`), manage versions & upload/delete binary/screenshot artifacts (`/versions`, `/artifacts/upload`), opt into/close Fonitas Gallery (`/gallery/listings`), and activate/deactivate Fonitas Sales Matrix offers/discounts (`/commercial/sales-matrix`, `/commercial/applications/{id}/sales-offers/activate`, `/commercial/sales-offers/{id}/deactivate`).
7. **M7 — App QA Testing Requests & Web Application Publishing (`MERGED`, PR #37):**
   - Submit draft versions for Fonitas QA testing (`/application-versions/{versionId}/submit-for-qa`), open organization tester profiles (`/qa/testers`), assign submitted versions to testers (`/qa/assignments`), and track audit/review history (`/applications/{id}/history`).
   - Full `WEB_APPLICATION` publishing workflow: `WEB`-only domain-licensed subscription offers (`covered_platforms: ['WEB']` + `web_domain_limit`), readiness checklist, and `fonitas/web-license` v1.0.0 SDK config snippet.
8. **M8 — Store Publishing Requests (Apple App Store, Google Play, Microsoft Store) (`MERGED`, PR #37):**
   - List contracts (`/applications/{id}/contracts`), create/list store publishing requests (`/applications/{id}/publishing-requests`), validate pre-submission checklists (`/publishing-requests/{id}/checklist/validate`), submit (`/publishing-requests/{id}/submit`), and monitor status.
9. **M9 — Finance, Sales Analytics & Fonitas Balance / Payouts (`MERGED`, PR #37):**
   - Owner Finance Dashboard (`/{lang}/admin/finance`) consuming `/finance/revenue`, `/finance/refunds`, `/finance/calculations`, `/settlements`, `/settlements/calculate`, `/generate-statement`, `/request-payment`, and `/retry-payment` with exact minor-unit per-currency balance summaries.
10. **M10 — Fonitas Marketing Campaigns & Developer-to-Fonitas Support (`MERGED`, PR #38):**
    - Central marketing hub (`/{lang}/admin/fonitas/marketing`) for requests, campaigns, channels, promotions, discount codes, and influencer attributions (`/marketing/requests`, `/marketing/campaigns`, `/influencer/attributions`).
    - Direct Developer → Fonitas support hub (`/{lang}/admin/fonitas/support`) inside Owner Panel (`/support/workspaces`, `/support/workspaces/{id}/tickets`, `/support/tickets/{id}/messages`).

---

### Part 3 — Engineering Hardening, Security, Docker & Central Panel Staff RBAC (Phases 01–13)
- **Phase 01–03 (`MERGED`, PR #40–#42):** HTTP lifecycle PDO reuse & 1-query runtime readiness (`PERF-01`), Twig sandbox + admin layout isolation + ZIP-bomb/CSS hardening (`SEC-01`, `SEC-05`), and lock-free `RuntimeLicense` reads with 300s throttled heartbeat (`PERF-02`).
- **Phase 04–07 (`MERGED`, PR #43–#46):** `CentralSessionStore` `flock` + `fsync` + concurrent 401 refresh deduplication + login/MFA rate limiting (`SEC-02`, `REL-01`); Mail worker SMTP connection reuse + campaign caching + idempotent queue finalization (`PERF-03`, `REL-02`); Zero-BLOB `304` media serving + RFC 9110 weak ETag + PHP defense-in-depth headers (`PERF-04`, `SEC-03`); Zero-RAM streaming multipart file uploads via `cURL` `CURLFile` (`PERF-05`, `REL-03`).
- **Phase 08 (`MERGED`, PR #47):** Fast `XChaCha20-Poly1305` at-rest encryption (`DataCipher`, migration `024`, key rotation, blind index) for `oem_purchase_grants`, `support_tickets`/`support_messages`, `contact_messages`, `CentralSessionStore`, and `BindingStore` (`SEC-06`).
- **Phase 09–10 (`MERGED`, PR #48–#50):** Centralized Panel Staff RBAC (`PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT` with `ALL_APPS` / `SCOPED_APPS`), Ed25519 `PanelAssertionVerifier` (5m online recheck / 24h offline grace), encrypted `PanelSessionStore`, `PanelAuthClient`, and `PanelGuard` — see [`docs/central-panel-staff-auth.md`](central-panel-staff-auth.md).
- **Phase 11 (`MERGED`, PR #51):** End-to-end `PanelAuthContext` + `PanelGuard` wiring across all 15 self-hosted admin controllers, direct central staff sign-in at `/{lang}/admin/fonitas` (no local account required), per-slot isolated central session stores, and per-app ticket scoping in `SupportController` + `TicketRepository`.
- **Phase 12 (`MERGED`, PR #52):** Production Docker Compose stack (`compose.prod.yml` + `docker/Caddyfile.prod` with automatic Let's Encrypt HTTPS, isolated MySQL 8.4 internal network, 210 MB streaming upload support, `.env.docker.example`) — see [`docs/docker-production.md`](docker-production.md) (paired with Docker-first onboarding on `/selfhosted` in `Fonitas-developer-panel` PR #48).
- **Phase 13 (`MERGED`, PR #53):** Role-aware admin navigation tabs (`templates/admin/_tabs.twig`) with active role/scope badge, plus idempotent zero-downtime key rotation CLI (`src/Security/KeyRotator.php` + `bin/rotate-encryption-key.php`).

