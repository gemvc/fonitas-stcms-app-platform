# Development, Configuration, Routes & Operations Runbook

## 1. Local Route Map (`{lang}` = `en` or `de`)

| Method & Path | Access & Purpose |
| --- | --- |
| `GET /health/live` | Process liveness (available even when runtime license is disabled) |
| `GET /health/ready` | Runtime license, origin, built assets, Argon2id, mail config & full schema integrity (`503` if not ready) |
| `GET /`, `GET /{lang}/[page]` | Default language redirect and file-based Twig pages under `pages/{lang}/` |
| `GET /media/brand/logo`, `/media/gallery/{id}`, `/media/theme/{slug}.css` | ETag/`304`-cached brand logo, gallery image stream, and validated custom theme stylesheet |
| `GET /{lang}/apps`, `/{lang}/apps/{slug}` | Public app showcase & per-app release pages (M2) |
| `GET /{lang}/gallery` | Public image gallery |
| `GET /{lang}/help`, `/{lang}/help/{slug}` | Searchable bilingual Help/Docs & FAQ |
| `GET/POST /{lang}/contact` | Public contact form (honeypot + async SMTP) |
| `GET /{lang}/p/{slug}` | Published bilingual CMS static pages |
| `GET/POST /{lang}/unsubscribe` | Marketing email unsubscribe compliance (M3) |
| `GET/POST /{lang}/auth/{register,verify,login,forgot,reset}` & `POST /auth/logout` | Local end-customer email-first auth, Argon2id password setup, sessions & CSRF |
| `GET /{lang}/account` | Local customer account overview |
| `GET/POST /{lang}/account/tickets`, `/tickets/create`, `/tickets/{id}`, `/tickets/{id}/{reply,close}` | Verified customer support tickets |
| `GET /{lang}/shop`, `/{lang}/shop/{applicationId}` & `POST .../checkout` | Bound multi-app storefront & central Stripe/FREE guest checkout |
| `GET /{lang}/account/commerce` & `POST .../reconcile` | Customer checkout journal & read-only reconciliation |
| `GET /{lang}/account/licenses`, `/{licenseId}`, `/{licenseId}/{billing,subscription}` & `POST .../attach`, `.../{revoke,invoice}` | Scoped purchase grants, live license validity & read-only billing/invoices |
| `GET /{lang}/account/owner` | `PANEL_ADMIN` / local Owner overview & connected applications |
| `GET/POST /{lang}/account/owner/appearance` | `PANEL_ADMIN` / `PANEL_CONTENT` / local Owner theme, palette & brand appearance |
| `GET/POST /{lang}/admin`, `/admin/{settings,customers,applications,apps,pages,gallery,help,tickets,staff,messages,marketing,themes}` | Role-gated host-side admin desks. `GET /{lang}/admin` is the post-login overview (license days, apps, staff, tickets, sales) filtered by `PANEL_*` role. |
| `GET /{lang}/admin/apps/{id}` & `GET /{lang}/apps/{slug}/releases/{id}/download` | My Apps detail, local versions, and hosted installer downloads. PHP must allow `upload_max_filesize=200M` and `post_max_size=210M`. |
| `GET/POST /{lang}/admin/fonitas`, `/admin/fonitas/{login,mfa,mfa-cancel,organization,disconnect}` | Central Panel Staff & Developer SSO sign-in and 2FA. The portal stays pinned to the licensed installation organization; `organization` is a no-op. |
| `GET /{lang}/admin/fonitas/test` | `PANEL_ADMIN` Fonitas test-request desk: pick a local My Apps version and review the testing manifest. QA submit is not active yet. |
| `GET/POST /{lang}/admin/fonitas/apps/*`, `/admin/fonitas/{marketing,support}*` | `PANEL_ADMIN` central apps, uploads, QA, Web App & store publishing, central marketing & support (M6–M8, M10) |
| `GET/POST /{lang}/admin/finance*` | `PANEL_ADMIN` / `PANEL_FINANCE` revenue analytics, refunds, statements & payouts (M9) |

## 2. Database Migrations (`database/migrations/`, `001`–`025`)

`Schema::install()` serializes upgrades with a MySQL advisory lock, verifies SHA-256 checksums of all applied versions, and applies forward-only migrations. Never edit an applied SQL file. Normal HTTP requests use `Schema::isRuntimeReady()` (single index-only query, memoized per PDO); `/health/ready` runs full `Schema::verifyIntegrity()`.

| Migration | Schema |
| --- | --- |
| `001_foundation` | `platform_installation` singleton (`platform_schema_migrations` managed by `Schema`) |
| `002`–`005_identity_*` | `identity_users`, `identity_tokens`, `identity_rate_limits`, `identity_mail_jobs` |
| `006_commerce_checkout_attempts` | Per-customer/app/offer idempotency retry journal |
| `007_oem_purchase_grants` | Scoped buyer purchase grant tokens |
| `008_admin_site_settings` & `019_admin_site_logo` | Singleton branding, hero/footer copy, brand logo BLOB + ETag |
| `009_gallery_items` | Local image gallery metadata + image BLOBs + ETag |
| `010`–`015_support_*` | `support_tickets`, `support_messages`, `support_mail_jobs`, local `support` role, assignment & SLA tracking |
| `016_help_articles` | Bilingual Help/Docs & FAQ articles |
| `017`–`018_contact_*` | `contact_messages` inbox & `contact_mail_jobs` queue |
| `020_cms_pages` | Bilingual static CMS pages (`/{lang}/p/{slug}`) |
| `021_site_appearance` | Active template slug, color palette, font palette, brand & tagline |
| `022_app_showcase_and_releases` | `app_showcases` & `app_releases` |
| `023_email_templates_and_campaigns` | `marketing_email_templates`, `marketing_campaigns`, `marketing_mail_jobs`, `marketing_unsubscribes` |
| `024_encrypt_sensitive_columns` | Widens `oem_purchase_grants.grant_token`, `support_tickets.subject`, and `contact_messages.{sender_name,sender_email,subject}` for `XChaCha20-Poly1305` envelopes |
| `025_app_release_files` | Adds local installer metadata on `app_releases` (`file_name`, `file_size`, `file_mime`, `storage_key`) |

## 3. Environment Variables Reference

Process environment takes precedence over `.env` (kept outside `public/`, mode `0600`).

| Variable | Production Requirement / Default |
| --- | --- |
| `FONITAS_ENV` / `APP_ENV` | `production` (both required; `APP_ENV=production` enforced by `Environment::load()`) |
| `STCMS_AUTH_ENABLED` / `STCMS_SESSION_COOKIE_SECURE` | `false` / `true` (enforced by `Environment::load()`) |
| `DEFAULT_LANGUAGE` | `en` (or `de`; must have `pages/{lang}/index.twig`) |
| `APP_PUBLIC_URL` | Canonical registered HTTPS origin (e.g. `https://app.example.com`, no path/query) |
| `API_BASE_URL` | `https://api.fonitas.com/api/v1` |
| `DB_DRIVER` / `DB_PATH` | `mysql` (default), `mariadb`, `sqlite`, or `pgsql` / SQLite file path outside `public/` when `DB_DRIVER=sqlite` |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | `localhost` (Unix socket) or remote host + port (`3306` MySQL/MariaDB, `5432` PostgreSQL), dedicated schema, restricted runtime account (unused for `sqlite`) |
| `DB_SSL_CA` / `DB_SSLMODE` / `DB_COLLATION` | Readable CA file for remote production MySQL/MariaDB TCP / PostgreSQL `sslmode` (`require`/`verify-full`) / MySQL collation (default `utf8mb4_0900_ai_ci`) |
| `MAIL_FROM` / `MAILER_DSN` | Authorized sender / implicit TLS `smtps://USER:PASS@smtp.example.com:465` |
| `FONITAS_RUNTIME_LICENSE_DIR` | Private `0700` dir writable by PHP (default `var/runtime-license`) |
| `FONITAS_LICENSE_PROTOCOL` | `web_v1` (auto when `FONITAS_INSTALLATION_ID` is set) or `legacy` |
| `FONITAS_INSTALLATION_ID` | Installation UUID (required for `web_v1` and Panel Staff SSO assertions) |
| `FONITAS_WEB_ISSUER` / `FONITAS_PANEL_ISSUER` | `https://web-license.fonitas.com` / optional override (defaults to `API_BASE_URL` origin) |
| `FONITAS_BINDING_FILE` | Default `var/fonitas-binding.json` (`0600`) |
| `FONITAS_DEVELOPER_SESSION_FILE` / `FONITAS_PANEL_STAFF_SESSION_FILE` | Default `var/developer-central-session.json` / `var/panel-staff-sessions.json` |
| `APP_ENCRYPTION_KEY` / `APP_ENCRYPTION_KEY_PREVIOUS` | 32-byte base64 `XChaCha20-Poly1305` key / optional previous key during rotation |
| `FONITAS_SELFHOSTED_FIXTURE` | Never set in production (local loopback dev fixture bypass only) |

## 4. Routine CLI Operations & Zero-Downtime Key Rotation

Run from the project root as the PHP service user:

| Task | Command |
| --- | --- |
| Check / refresh runtime license | `php bin/selfhosted-license.php status` \| `refresh` |
| Enroll / rotate / deactivate license | Pipe key via stdin to `php bin/selfhosted-license.php enroll [--rotate]` \| `deactivate` (`web_v1`) |
| Publish OEM site folders from the Composer package | `php vendor/bin/fonitas-site-init.php` or `php bin/fonitas-site-init.php` |
| Apply forward migrations (process-only migrator creds) | `php bin/install.php` |
| Run outbound mail worker | `php bin/mail-worker.php` |
| Bind / list / remove OEM applications | Pipe key to `php bin/fonitas-connect.php APP_UUID` \| `--list` \| `--remove APP_UUID` |
| Promote verified local owner | `php bin/grant-owner.php verified-email@example.com` |
| Zero-downtime `APP_ENCRYPTION_KEY` rotation | 1. Move old key to `APP_ENCRYPTION_KEY_PREVIOUS`, set new `APP_ENCRYPTION_KEY`, reload PHP/worker.<br>2. Preview: `php bin/rotate-encryption-key.php --dry-run`<br>3. Rotate: `php bin/rotate-encryption-key.php` (supports `--db-only` / `--files-only`).<br>4. Confirm a second run reports `0` rotated, then remove `APP_ENCRYPTION_KEY_PREVIOUS`. |

## 5. Testing & CI Verification

```bash
composer validate --no-check-publish
composer install --no-interaction --no-plugins --no-scripts
composer check-platform-reqs && composer audit --locked
npm ci && npm run build
find src public bin config tests -name '*.php' -print0 | xargs -0 -n1 php -l
for t in tests/*.php; do php "$t" || exit 1; done
bash tests/http-smoke.sh
```

GitHub Actions workflows:
- `scaffold-ci.yml`: PHP 8.4/8.5 lint, Composer checks/audit, 28 PHP unit tests (including overview, My Apps, installation-organization, Fonitas test request, and Composer package layout), and `tests/http-smoke.sh` (Apache/MySQL/Mailpit + HTTPS fixture). During development this workflow runs on pull requests and manual dispatch, not on every `main` push.
- `release-package.yml`: Signed package build/verification, ZIP attack tests, standalone `install.php` HTTPS Apache + MySQL 8.4 end-to-end staging/activation/cutover/recovery. During development this workflow runs on pull requests and manual dispatch, not on every `main` push.
- `dependency-preflight.yml`: Exact GEMVC/STCMS package resolution + MySQL InnoDB rollback probe.
- `prepare-signed-release.yml`: Manual `main`-only protected release signing workflow.

## 6. Troubleshooting, Backup & Pilot Checklist

| Symptom | Check / Recovery |
| --- | --- |
| `/health/ready` returns `503` while `/health/live` is `200` | Check runtime license (`bin/selfhosted-license.php status`), `.env`, `public/assets/build`, MySQL socket/TLS (`DB_SSL_CA`), migrations (`001`–`025`), Argon2id, and `MAILER_DSN`. |
| Runtime disabled after outage or renewal | Restore connectivity and run `php bin/selfhosted-license.php refresh`. If state is corrupt after a consumed key, rotate via Developer Panel + `enroll --rotate`. Never delete app/DB. |
| Shop unavailable | Confirm valid runtime license + OEM binding (`bin/fonitas-connect.php --list`) + approved app with eligible published EUR offers. |
| Mail not delivered | Check `MAIL_FROM`, `smtps://` DSN percent-encoding, cron running `bin/mail-worker.php`, and PHP error logs. |
| `install.php` returns `403` / `503` | Confirm exact pinned HTTPS host (`HTTPS=on`, no query string), same-origin POST, setup token, private `0700` sibling, and empty dedicated MySQL 8.4 DB. |

**Backups:** Keep encrypted, off-web-root backups of MySQL, `.env`, `var/runtime-license`, `var/fonitas-binding.json`, `var/panel-*`, `var/app-releases/`, and custom themes. Never restore an old runtime state + old clock to extend a license cutoff.

**Production Pilot Gate:** Before paid rollout on a live domain, verify deployed central backend/Developer Panel, published agreement, signed bundle hosted over direct HTTPS (`tools/check-release-host.php`), full `install.php` or `compose.prod.yml` activation, narrowed MySQL runtime grants, private-path denial, SMTP delivery, Panel Staff SSO + revocation, OEM commerce sandbox flow, controlled outage/recovery with zero data loss, and backup/restore.
