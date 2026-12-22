# fonitas-stcms-app-platform

A self-hosted modular application platform powered by GEMVC and STCMS, integrated with the Fonitas ecosystem.

## Documentation — start here

| Guide | Covers |
| --- | --- |
| [Product roadmap (M1–M10)](docs/roadmap.md) | Complete A-to-Z milestone status across host-side modules and central Fonitas bridge |
| [Developer Workspace Bridge (M5–M10)](docs/developer-workspace-bridge.md) | Central Fonitas sign-in/2FA, app publishing, Web App (`WEB_APPLICATION`) offers, QA, stores, finance & support |
| [System handbook](docs/selfhosted-handbook.md) | Architecture, roles, data ownership, platform license and buyer commerce |
| [Backend integration](docs/selfhosted-backend-api.md) | Central REST contracts, authorization, payloads, errors and retries |
| [Docker deployment (Local Trial & Production Auto-HTTPS)](docs/docker-production.md) | 2-minute local Docker evaluation and production `compose.prod.yml` with Caddy 2 automatic HTTPS |
| [Central Panel Staff Auth & RBAC](docs/central-panel-staff-auth.md) | Ed25519 staff assertions (`PANEL_ADMIN`/`CONTENT`/`FINANCE`/`SUPPORT`), 5m recheck, 24h offline grace |
| [Installation and release operator guide](docs/selfhosted-installation-guide.md) | Central setup, release, installer, MySQL, Apache, SMTP and cutover |
| [Development and operations](docs/selfhosted-development-operations.md) | Local development, source layout, tests, configuration and recovery |
| [Frontend theme contract](docs/frontend-theme-contract.md) | Frontend/backend boundary, 10 color palettes, 10 GDPR-safe font palettes and theme tokens |

## Current milestone

All 10 product roadmap milestones (**M1–M10**) and the official [`fonitas/web-license`](https://github.com/gemvc/fonitas-web-license-php) v1.0.0 PHP SDK are implemented and merged on `main`:

- **Host-side Developer Platform (M1–M4):** Guided owner onboarding, unified Theme Engine (10 color + 10 GDPR-safe font palettes), per-app showcase pages & local releases, Email Template Designer & local marketing broadcaster, and safe ZIP Theme Installer / Theme Studio.
- **Runtime Licensing & Installer (`fonitas/web-license` v1.0.0 + SH-06):** Official Ed25519 `SELFHOSTED_PLATFORM` runtime licensing with exact 24-hour offline grace (`docs/selfhosted-runtime-license.md`), [signed release package](docs/signed-release-package.md), [standalone browser installer](docs/browser-installer.md), and [controlled release workflow](docs/release-distribution.md).
- **Central Developer Workspace Bridge (M5–M10):** Owner-only central Fonitas sign-in with 2FA & automatic token rotation (`/{lang}/admin/fonitas`), central app creation/editing/icon/cover/binary uploads & Sales Matrix offers (M6), QA testing & `WEB_APPLICATION` publishing workflow (M7), Apple/Google/Microsoft store publishing requests (M8), Owner Finance & Payouts dashboard (`/{lang}/admin/finance`, M9), and Central Marketing & Developer-to-Fonitas Support (`/{lang}/admin/fonitas/{marketing,support}`, M10). See [Developer Workspace Bridge](docs/developer-workspace-bridge.md).
- **Buyer Commerce & Multi-App Storefront:** Bound multi-app storefront (`/shop`, `/shop/{applicationId}`), Stripe guest checkout, checkout reconciliation, read-only billing/invoices/subscription status, and local identity/SMTP mail. See [architecture](docs/architecture.md), [local identity](docs/local-identity.md), and [commerce integration](docs/commerce-integration.md).

### Local development installation (isolated fixture)

Requirements: Docker with Compose v2.

```sh
docker compose up -d --build web
docker compose run --rm installer
docker compose up -d worker
```

Open http://localhost:8080/ (English/German site and local secure-cookie accounts). Open the local Mailpit inbox at http://localhost:8025/ to read test email. Check /health/ready for local installation readiness. The Compose file is a disposable local development fixture, not a production deployment.

```sh
bash tests/http-smoke.sh
docker compose down
```

Commerce requires separate operator application binding; without it the website and accounts remain available when the runtime license and local configuration permit. For hosted deployment use the installation guide, not the local fixture. No local payment processing or license issuance. Phase 4B1 and 4B2A require the matching central OEM purchase-grant and scoped billing API deployments; no customer-wide Stripe portal is exposed. Checkout journal reconciliation requires central PR #71. Expired-session replacement and subscription mutations remain pending. The smoke suite uses a synthetic HTTPS central fixture, not production credentials.
