# Installation, Hosting & Release Distribution Guide

Choose the deployment path that matches your environment:
- **Composer package:** `composer require gemvc/fonitas-stcms-app-platform` then `php vendor/bin/fonitas-site-init.php`. The site root keeps OEM folders only; platform PHP stays in `vendor/`. If `.env` is missing, opening the site shows `/install` and `templates/install.twig` walks through site URL, Developer Panel installation ID (`https://developerpannel.fonitas.com/selfhosted`), database, and mail, then writes `.env`. After `composer update`, run `php vendor/bin/fonitas-site-init.php` again so the platform front controller and prebuilt `public/assets/build/` stay current. Owner templates and pages are left unchanged.
- **Option A — Local Development / Evaluation:** Docker Compose (`compose.yaml`) with Mailpit and loopback fixture bypass.
- **Option B — Linux VPS Production (Docker + Auto-HTTPS):** `compose.prod.yml` with Caddy 2 Let's Encrypt TLS, PHP 8.4/Apache, MySQL 8.4, and background mail worker.
- **Option C — cPanel / Apache 2.4 + MySQL 8.4 Hosting:** Signed release bundle + standalone browser installer (`install.php`) or manual CLI installation.

---

## Option A — Local Development Trial (2 Minutes)

Requires Docker with Compose v2 (no domain, no license, disposable local MySQL & Mailpit):

```bash
docker compose up -d --build web
docker compose --profile tools run --rm installer
docker compose --profile tools up -d worker
curl -fsS http://localhost:8080/health/live
curl -fsS http://localhost:8080/health/ready
```

- **Site:** `http://localhost:8080/` (`/en/`, `/de/`) · **Mailpit:** `http://localhost:8025/`
- **PHP 8.5:** prefix commands with `PHP_VERSION=8.5`. Override ports with `FONITAS_PORT` / `MAILPIT_PORT`.
- **Smoke test:** `bash tests/http-smoke.sh` (isolated project & disposable volume).
- **Stop:** `docker compose --profile tools down` (add `-v` only when discarding disposable local DB).

---

## Option B — Linux VPS Production (Pre-Built GHCR Image + Caddy 2 Auto-HTTPS)

Requires Docker + Compose v2, ports `80` and `443` open, and a domain pointing to your server IP. The official multi-arch (`linux/amd64`, `linux/arm64`) image `ghcr.io/gemvc/fonitas-business-portal:latest` includes PHP 8.4, Apache, `pdo_sqlite`, `pdo_mysql`, `pdo_pgsql`, `zip`, locked `vendor/`, and prebuilt Vite assets.

Choose either:
- **`compose.sqlite.yml` (Recommended for fast single-VPS setup):** Caddy 2 auto-HTTPS + app + worker using SQLite (`/var/www/fonitas/var/database.sqlite`), zero DB container required.
- **`compose.prod.yml` (MySQL 8.4):** Caddy 2 auto-HTTPS + app + worker + MySQL 8.4 connected over an isolated private Unix socket (`mysql-socket:/run/mysqld`, `DB_HOST=localhost`).

1. **In Fonitas Developer Panel (`/selfhosted`):** Reserve your canonical HTTPS origin (`https://app.example.com`), accept the agreement, activate your 14-day trial or subscription, and copy your `FONITAS_INSTALLATION_ID`.
2. **Configure `.env` on the VPS:**
   ```bash
   cp .env.docker.example .env
   chmod 600 .env
   openssl rand -base64 32   # use as APP_ENCRYPTION_KEY
   ```
   Fill in `APP_DOMAIN`, `APP_PUBLIC_URL`, `FONITAS_INSTALLATION_ID`, `MAIL_FROM`, `MAILER_DSN` (`smtps://...`), `APP_ENCRYPTION_KEY` (plus `DB_PASSWORD` & `MYSQL_ROOT_PASSWORD` when using `compose.prod.yml`).
3. **Launch & initialize (SQLite or MySQL):**
   ```bash
   # SQLite (zero DB container):
   docker compose -f compose.sqlite.yml up -d
   docker compose -f compose.sqlite.yml --profile tools run --rm installer

   # OR MySQL 8.4 (private Unix socket):
   docker compose -f compose.prod.yml up -d
   docker compose -f compose.prod.yml --profile tools run --rm installer
   ```
4. **Sign in:** Open `https://app.example.com/en/admin/fonitas` with your Fonitas account (or manage staff at `/panel-staff` in Developer Panel).

---

## Option C — cPanel / Apache 2.4 + MySQL 8.4 Hosting (`install.php`)

### 1. Hosting Prerequisites
- **Server:** Apache 2.4 (`mod_rewrite`, `mod_headers`) + PHP 8.4 or 8.5 (`curl`, `pdo`, at least one of `pdo_sqlite`/`pdo_mysql`/`pdo_pgsql`, `session`, `sodium`, `zip`, Argon2id). CLI and web PHP must match.
- **Filesystem:** Dedicated initially empty DocumentRoot for `install.php` (`HTTPS=on` for production domains; plain HTTP allowed strictly on loopback `http://localhost[:port]` / `http://127.0.0.1[:port]` for local developer trials such as XAMPP/MAMP), plus a writable `0700` private sibling directory outside **every** publicly served web root. Final DocumentRoot must point to `<private-app>/public/`.
- **Database:** Choose **SQLite** (zero-config file DB at `var/database.sqlite`, ideal for local trials or lightweight VPS), **MySQL 8.4 LTS**, **MariaDB 10.6+**, or **PostgreSQL**. Server databases require two distinct non-root accounts (runtime DML + migration DDL).
- **Mail & Network:** Owner-authorized `MAIL_FROM` + implicit TLS `smtps://` DSN in production (optional on local loopback trials, defaulting to `null://null`), cron for `bin/mail-worker.php`, direct trusted outbound HTTPS, and accurate UTC clock.

### 2. Central Setup in Fonitas Developer Panel
1. Open `/selfhosted` in Developer Panel, reserve your exact canonical HTTPS origin (no path/query/trailing slash), accept the exact agreement, and start your trial (`€0`, 14 days) or paid plan (`€12/mo` or `€99/yr`).
2. Issue a one-time enrollment key and publish the exact returned DNS `TXT` record (`dig +short TXT "$returned_dns_name"`). Both expire in 1 hour.

### 3. Prepare MySQL Accounts & Privilege Narrowing
Provision the empty schema and two non-root users:

```sql
CREATE DATABASE fonitas_app_example CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'example_runtime'@'localhost' IDENTIFIED BY 'STRONG_RUNTIME_PASSWORD';
CREATE USER 'example_migrator'@'localhost' IDENTIFIED BY 'DIFFERENT_STRONG_MIGRATION_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.* TO 'example_runtime'@'localhost';
GRANT ALL PRIVILEGES ON fonitas_app_example.* TO 'example_migrator'@'localhost';
```

After first-install migrations (`001`–`025`) complete and before public cutover, narrow runtime grants to the exact 22 runtime tables (no access to `platform_setup_reservation`, no DDL):

```sql
GRANT SELECT ON fonitas_app_example.platform_installation TO 'example_runtime'@'localhost';
GRANT SELECT ON fonitas_app_example.platform_schema_migrations TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_users TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_tokens TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_rate_limits TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_mail_jobs TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE ON fonitas_app_example.commerce_checkout_attempts TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.oem_purchase_grants TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE ON fonitas_app_example.admin_site_settings TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.gallery_items TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.support_tickets TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.support_messages TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.support_mail_jobs TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.help_articles TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.contact_messages TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.contact_mail_jobs TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.cms_pages TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE ON fonitas_app_example.site_appearance TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.app_showcases TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.app_releases TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.marketing_email_templates TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.marketing_campaigns TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.marketing_mail_jobs TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.marketing_unsubscribes TO 'example_runtime'@'localhost';
REVOKE SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.* FROM 'example_runtime'@'localhost';
```

### 4. Generate & Run the Standalone Browser Installer (`install.php`)
From a trusted operator checkout matching the signed release commit:

```bash
umask 077
read -rs -p 'Private 64-hex setup token: ' setup_token; printf '\n'
printf '%s\n' "$setup_token" | php tools/build-installer.php \
  "$site_origin" "$release_base" "$release_version" "$release_commit" \
  "$release_public_key" "$output_dir/install.php"
unset setup_token
```

Upload `install.php` to the dedicated HTTPS bootstrap DocumentRoot (`HTTPS=on`, no forwarded-header trust) and open `https://app.example.com/install.php`:
1. **(Optional) Check host requirements:** Verifies PHP extensions/functions, DocumentRoot isolation, and private `0700` sibling (`fonitas-setup-<first-24-hex-of-sha256(origin)>`) without consuming an enrollment key.
2. **Stage 1 — Download & verify release:** Downloads `manifest.json`, `manifest.sig`, and `fonitas-selfhosted.zip` over direct HTTPS (no redirects), verifies Ed25519 signature, version, commit, and SHA-256, and extracts privately.
3. **Stage 2 — Activate verified release:** Enter setup token, choose database engine (**SQLite**, **MySQL 8.4**, **MariaDB**, or **PostgreSQL**), enter central enrollment key (plus optional `installation_id` & `web_issuer` for `web_v1`; optional on loopback local trials), server DB credentials (not required for SQLite; migration credentials are never written to disk), and `mail_from`/`mailer_dsn` (defaults to `null://null` on loopback local trials). Writes mode `0600` `.env`, enrolls runtime license, reserves DB, applies migrations `001`–`025`, verifies readiness, marks setup complete, and prints the exact staged `public/` path and `/en/admin/fonitas` SSO sign-in URL.

### 5. Apache DocumentRoot Cutover & Post-Install Provisioning
Point the HTTPS virtual host's `DocumentRoot` to the staged `<release>/public/` directory (adapting `docker/apache.conf`), deny access to the parent project directory, dotfiles, and non-`index.php` PHP files, then remove public access to `install.php`:

```apacheconf
DocumentRoot /srv/sites/example-app/fonitas-setup-EXAMPLE/release-EXAMPLE/public
<Directory /srv/sites/example-app/fonitas-setup-EXAMPLE/release-EXAMPLE>
    Require all denied
</Directory>
<Directory /srv/sites/example-app/fonitas-setup-EXAMPLE/release-EXAMPLE/public>
    Require all granted
    AllowOverride None
    Options -Indexes -Includes -ExecCGI +FollowSymLinks
    DirectoryIndex index.php
    RewriteEngine On
    RewriteRule "(^|/)\." - [F,END]
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [END]
    <FilesMatch "(?i)^(?!index\.php$).+\.(php[0-9]?|phtml|phar)$">
        Require all denied
    </FilesMatch>
</Directory>
```

Set PHP `upload_max_filesize=200M`, `post_max_size=210M`, and `memory_limit=256M` so My Apps installer uploads succeed. Then verify `/health/live`, `/health/ready` (`200 {"status":"ready"}`), `/en/`, and `/de/`, and:
- Add `APP_ENCRYPTION_KEY` (32-byte base64) to `.env` for at-rest encryption.
- Schedule `php bin/mail-worker.php` via cron (e.g. every minute) under the PHP service user.
- Sign in as Portal Staff at `/{lang}/admin/fonitas` (or optionally promote a verified local owner via `php bin/grant-owner.php owner@example.com`).
- Optionally bind one or more approved applications for `/shop` via `bin/fonitas-connect.php`:
  ```bash
  read -rs -p 'OEM connection key: ' key; printf '\n'
  printf '%s\n' "$key" | php bin/fonitas-connect.php "$application_public_uuid"
  unset key
  ```

---

## Release Package Format & Protected Signing Workflow

- **Bundle files (served at immutable direct HTTPS `200`, no redirects):**
  - `manifest.json` (≤ 4,096 bytes): `format: 1`, `version`, `commit` (40 hex), `archive: "fonitas-selfhosted.zip"`, `bytes`, `sha256`
  - `manifest.sig`: raw 64-byte detached Ed25519 signature (separate key from runtime license signing)
  - `fonitas-selfhosted.zip`: regular Unix files only (≤ 30,000 entries, ≤ 64 MiB/file, ≤ 512 MiB uncompressed) containing locked `vendor/`, prebuilt `public/assets/build/`, `src/`, `third-party/`, `bin/`, `config/`, `components/`, `pages/`, `templates/`, `database/migrations/`, `.env.example`, `composer.{json,lock}`.
- **Controlled Signing (`prepare-signed-release.yml`):** Configure GitHub environment `selfhosted-release` (`FONITAS_RELEASE_SIGNING_SEED` secret + `FONITAS_RELEASE_PUBLIC_KEY` variable, `main`-only). After both `scaffold-ci.yml` and `release-package.yml` pass on `main`, dispatch **Prepare signed Selfhosted release** with the exact commit SHA and new version.
- **Verification before generating installers:**
  ```bash
  php tools/verify-release.php "$release_version" "$release_commit" "$release_public_key" "$signed_bundle_dir"
  php tools/check-release-host.php "$release_base" "$release_version" "$release_commit" "$release_public_key"
  ```
