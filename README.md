# fonitas-stcms-app-platform

The installable **Fonitas Business Portal** (`0.7.2`) — a modular PHP application platform built on **GEMVC** and **STCMS** for developers to host their own white-label website, app showcase, storefront, customer portal, support desk, help center, gallery, and email marketing on cPanel/Apache hosting or a Linux VPS.

## Documentation

| Guide | Covers |
| --- | --- |
| [Ecosystem Architecture](ECOSYSTEM_ARCHITECTURE.md) | Canonical 3-pillar boundaries (`symfony_fonitas`, `Fonitas-developer-panel`, `fonitas-stcms-app-platform`) and central SSO authority |
| [01 — Architecture, Modules & Frontend](docs/01-architecture.md) | Stack, data ownership, 4 authorization layers, `src/` module map, local identity, at-rest encryption, Theme Engine & Theme Studio |
| [02 — Central Backend Integrations](docs/02-backend-integrations.md) | Central REST contracts, `fonitas/web-license` v1.0.0 runtime licensing, Panel Staff Ed25519 SSO/RBAC, OEM buyer commerce, and Developer Bridge (M5–M10) |
| [03 — Installation & Deployment](docs/03-installation-and-deployment.md) | Local Docker trial, VPS production (`compose.prod.yml` + Caddy auto-HTTPS), cPanel/Apache `install.php`, MySQL grants, and signed releases |
| [04 — Development & Operations](docs/04-development-and-operations.md) | Local route map, all 25 migrations (`001`–`025`), environment variables, CLI & key-rotation procedures, CI tests, and troubleshooting |

## Composer package install

```sh
composer require gemvc/fonitas-stcms-app-platform
php vendor/bin/fonitas-site-init.php
```

If `.env` is missing, open the site and complete the `/install` wizard. Copy the installation ID from [developerpannel.fonitas.com/selfhosted](https://developerpannel.fonitas.com/selfhosted).

After init, the site root only needs OEM folders: `templates/`, `pages/`, `components/`, `assets/`, `public/`, `public/files/`, `applications/`, `email-templates/`, and `AI.md`. Platform PHP stays in `vendor/`.

## Quick Start (Local Development Fixture)

Requirements: Docker with Compose v2.

```sh
docker compose up -d --build web
docker compose --profile tools run --rm installer
docker compose --profile tools up -d worker
```

- **Site (EN/DE):** `http://localhost:8080/`
- **Mailpit Inbox:** `http://localhost:8025/`
- **Readiness:** `http://localhost:8080/health/ready`

Run the isolated HTTP smoke suite:

```sh
bash tests/http-smoke.sh
docker compose --profile tools down
```
