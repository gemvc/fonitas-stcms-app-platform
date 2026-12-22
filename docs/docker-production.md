# Docker Deployment Guide (Local Trial & Production Auto-HTTPS)

You do **not** need shared PHP hosting or a pre-created application in Fonitas to run or evaluate the self-hosted panel.

## Option A — 2-Minute Local Trial (No Domain, No Host, No License)

Test the entire platform locally on your laptop with Docker Compose v2:

```bash
docker compose up -d --build web
docker compose --profile tools run --rm installer
docker compose --profile tools up -d worker
```

- **Storefront & Panel:** `http://localhost:8080/`
- **Local Mailpit Inbox:** `http://localhost:8025/`
- **Readiness Check:** `http://localhost:8080/health/ready`
- **Stop & clean up:** `docker compose --profile tools down -v`

## Option B — Production Deployment with Automatic HTTPS (`compose.prod.yml`)

Deploy on any Linux VPS with Docker + Compose v2 and a domain pointing to your server's IP (ports `80` and `443` open). **Caddy 2** automatically provisions and renews Let's Encrypt TLS certificates, and MySQL stays strictly on an isolated internal Docker network.

### Prerequisites in Fonitas Developer Panel
1. Create an **Organization** (no pre-created application is required — you can create and publish apps directly inside your self-hosted panel).
2. Open **Self-Hosted (`/selfhosted`)**, reserve your HTTPS domain (`https://app.example.com`), activate your trial or subscription, and copy your `FONITAS_INSTALLATION_ID`.

### 3-Step Server Launch

```bash
# 1. Configure .env (set APP_DOMAIN, APP_PUBLIC_URL, FONITAS_INSTALLATION_ID, DB_*, MAILER_DSN, APP_ENCRYPTION_KEY)
cp .env.docker.example .env
chmod 600 .env
# Generate a 32-byte XChaCha20-Poly1305 key for APP_ENCRYPTION_KEY:
openssl rand -base64 32

# 2. Build and start Caddy (auto-HTTPS), PHP 8.4 web, MySQL 8.4, and mail worker
docker compose -f compose.prod.yml up -d --build

# 3. Initialize database schema & private runtime-license directory
docker compose -f compose.prod.yml --profile tools run --rm installer
```

### Signing In & Managing Staff
- **Panel Staff & Developer Sign-In:** Open `https://app.example.com/en/admin/fonitas` and sign in with your central Fonitas email, password, and 2FA (see [`docs/central-panel-staff-auth.md`](central-panel-staff-auth.md)).
- **Team Roles (`PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT`):** Assign or deactivate staff anytime in the Fonitas Developer Panel under **Panel Staff (`/panel-staff`)**.
- **End Customers:** Register and sign in locally at `https://app.example.com/en/auth/login` (100% local MySQL, zero central auth traffic per customer login).

## Zero-Downtime Encryption Key Rotation (`APP_ENCRYPTION_KEY`)

Sensitive database columns (`oem_purchase_grants`, `contact_messages`, `support_tickets`, `support_messages`) and private `0600` token files (`var/developer-central-session.json`, `var/panel-central-*.json`, `var/panel-staff-sessions.json`, `var/fonitas-binding.json`) are encrypted at rest with `XChaCha20-Poly1305` (`DataCipher`).

To rotate keys without downtime:

```bash
# 1. In .env: move your current APP_ENCRYPTION_KEY into APP_ENCRYPTION_KEY_PREVIOUS
#    and set a newly generated 32-byte base64 key in APP_ENCRYPTION_KEY:
openssl rand -base64 32

# 2. Reload containers so runtime reads both keys and writes with the new key
docker compose -f compose.prod.yml up -d web worker

# 3. Preview what will be rotated (no writes)
docker compose -f compose.prod.yml exec web php bin/rotate-encryption-key.php --dry-run

# 4. Re-encrypt all database rows and private token files idempotently
docker compose -f compose.prod.yml exec web php bin/rotate-encryption-key.php

# 5. Once a second run reports 0 rotated across all targets, remove APP_ENCRYPTION_KEY_PREVIOUS from .env
#    and restart web + worker.
```

