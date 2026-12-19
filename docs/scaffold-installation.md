# Phase 2 — local runtime scaffold

This phase-specific document also describes the manual CLI deployment alternative. The current [end-to-end installation guide](selfhosted-installation-guide.md) covers the signed browser installer, release hosting, licenses, database and Apache cutover.

## Boundaries

One application, one MySQL database, one Apache web entry point. Installation/configuration owns environment validation, the database connection, the migration journal and CLI installation; Website owns templates, language routes, Vite assets and the public frontend. Local identity and application-owned SMTP mail are implemented in Phase 3; see [Local identity](local-identity.md). Phase 4A adds [bound catalogue and checkout](commerce-integration.md); buyer-authorized entitlement and read-only billing are implemented through Phase 4B2B1; administration/support remain future work. No central Symfony changes, no GEMVC Core v6. The STCMS 2.0.0 API is sufficient for this slice, so the qualified Core 5.22.6 is not imported until a use case needs it.

Composer resolves released STCMS 2.0.0, HTTP Client 1.3.0 and Message Engine 1.3.0. Both dependency lockfiles are committed. STCMS is not forked. The Fonitas JSON upstream is configured explicitly and consumed by narrow identity-independent commerce and runtime license clients; no proxy is exposed.

## Local development

Use Docker Compose v2, Apache/PHP 8.4 or 8.5, MySQL 8.4 LTS, Node 22 for Vite. PHP 8.4 is the default.

```sh
docker compose up -d --build web
docker compose run --rm installer
docker compose up -d worker
curl -fsS http://127.0.0.1:8080/health/ready
```

PHP 8.5: prefix both commands with PHP_VERSION=8.5 (use that same value for subsequent Compose commands). FONITAS_PORT overrides the loopback web port. The development database is not published on the host. Compose has disposable database passwords, a separate migration-only user and runtime DML credentials for this disposable fixture. Do not copy its credentials to a real installation. Keep the volume when stopping services; deleting the volume destroys data.

File-based public pages do not require a database for content; all production dynamic HTTP still requires a valid runtime license. Identity routes require the current schema and valid local mail settings. /health/live indicates PHP process responsiveness, /health/ready reports 200 only when built assets, the expected local installation schema, Argon2id support and valid mail configuration are present. It does not probe SMTP or worker liveness. Before install or on DB failure: readiness 503. In production readiness also requires the valid origin/runtime license gate. It does not imply live central availability during permitted signed offline validity.

```sh
bash tests/http-smoke.sh
```

The smoke test creates an isolated Compose project and removes its own volume on exit. Set FONITAS_PORT if 18080 is occupied. No central requests or real credentials.

## Apache installation outside Docker

Production deployments now require a valid [Selfhosted runtime license](selfhosted-runtime-license.md) before normal migration and application execution. Follow the private enrollment CLI procedure first; the isolated localhost Compose fixture is exempt. The signed single-file [browser installer](browser-installer.md) is implemented; use the [installation guide](selfhosted-installation-guide.md) for it. The steps below describe a manual CLI alternative.

1. Install PHP 8.4/8.5 with cURL, PDO MySQL, session and sodium extensions, plus Argon2id support; install Composer 2 and unzip (or PHP's ZIP extension). Use Apache 2.4 with PHP and mod_rewrite/mod_headers. Node 22 (used in the local `Dockerfile`) or Node 24 (used in CI release builds) is required only for asset compilation.
2. In the application directory, run `composer install --no-dev --no-plugins --no-scripts --optimize-autoloader`, `composer check-platform-reqs --no-dev`, `npm ci`, and `npm run build`. Deploy the exact built assets and PHP dependencies together; no Node process is required at runtime.
3. Make the Apache DocumentRoot the application public/ directory. Adapt docker/apache.conf for the actual path and TLS virtual host; do not expose project root, .env, source, vendor, migration files or Twig templates. Use docker/php.ini as baseline. Serve via HTTPS; configure HTTP-to-HTTPS redirects and certificates for the real site. If TLS terminates at a reverse proxy, keep the Apache port private. The container's HTTP fixture is loopback-only by default and is not a public production setup.
4. Create an app-owned MySQL 8.4 database using InnoDB/utf8mb4, a dedicated migration user restricted to this database, and a distinct runtime user with SELECT on the migration/installation tables and SELECT/INSERT/UPDATE/DELETE only on the identity tables; see [Local identity](local-identity.md). Also grant SELECT, INSERT, UPDATE on commerce_checkout_attempts and SELECT, INSERT, UPDATE, DELETE on oem_purchase_grants; see [Commerce integration](commerce-integration.md). Do not use root for either. Configure production credentials via process environment or a protected .env based on .env.example (restrict file permissions to the necessary deployment/Apache identities). Process environment takes precedence. For a local Unix socket use DB_HOST=localhost; for production TCP supply DB_SSL_CA and use a certificate matching the database hostname. FONITAS_ENV=development permits the unencrypted private Compose fixture only; keep production as the default. No SQLite path exists.
5. Using migration credentials supplied for **that CLI process only**, run `php bin/install.php`. Do not put migration credentials in the Apache configuration or persistent web environment. Repeat invocation should be a no-op once all released migrations are applied; the installer serializes attempts with a database advisory lock and checks every recorded migration checksum. A known Phase 2 migration prefix upgrades through `007_oem_purchase_grants` (Phase 4B1) without rewriting its recorded checksum. MySQL DDL implicitly commits; the repeatable DDL and transaction for installation/journal records are intentionally separate. The scaffold refuses unknown or incompatible migration history. Back up the database before future upgrades; only known-prefix forward migrations are supported, not downgrade/rollback across versions.
6. Verify HTTPS and /health/ready, the local language routes and the public-root restrictions. This is scaffold installation, not production activation. A real hosted pilot and tested backups/restore remain pending; configure the local SMTP worker before accepting customer registrations.

## Website extension

Edit pages/en/index.twig and pages/de/index.twig; new pages go only under a language directory, e.g. pages/en/about.twig for /en/about. New languages require a corresponding index.twig. Theme layout lives at templates/themes/default/layout.twig; reusable Twig fragments live in components/. Assets live under assets/ and are bundled with Vite. React progressively enhances the starter details control; the no-JavaScript version remains usable. Keep administrative and authenticated templates outside the public pages tree. Only explicitly allowlisted local identity and commerce/controller routes accept POST; the STCMS upstream auth bridge remains disabled. APP_ENV remains production (even for the local Compose fixture) to render built assets and suppress STCMS development error pages; FONITAS_ENV is distinct and controls the development-only DB connection exception.

## Verification

The CI matrix builds the real Apache/PHP image on 8.4 and 8.5, installs pinned Composer and npm dependencies, starts the MySQL 8.4 service, exercises CLI migration and HTTP routes, checks the public-root boundary, Vite assets, and database failure behavior. CI also checks that the web user cannot create tables. These tests are not a full production security review.
