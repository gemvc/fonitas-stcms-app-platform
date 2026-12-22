# Development, maintenance and operations

Read [system handbook](selfhosted-handbook.md), [backend integration](selfhosted-backend-api.md), and [installation guide](selfhosted-installation-guide.md) first. This guide is for maintainers of the STCMS repository and operators of an activated installation. Do not execute real production mutations, payment operations, release signing or destructive resets from an isolated development fixture.

## 1. Repository layout and extension points

The Composer PSR-4 namespace Fonitas\Platform maps to src/. The current implementation is a small modular monolith, with explicit controller routes, typed integration clients, and immutable migrations.

| Path | Responsibility |
| --- | --- |
| public/index.php | Only dynamic Apache entry point; method restrictions, liveness, configuration, origin/runtime license gate, readiness and STCMS routing |
| src/Configuration | Environment load and canonical SiteOrigin; process environment wins; production constraints |
| src/Installation | PDO MySQL connection and immutable Schema migration journal |
| src/RuntimeLicense | RuntimeGate, RuntimeLicense state machine, `WebLicenseAuthority` / `WebLicenseCertificate` (backed by `fonitas/web-license` v1.0.0 SDK), CentralAuthority, StateStore |
| src/Website | Explicit PublicRouter, published language pages and built AssetManifest |
| src/Frontend | ThemeRegistry (templates + 10 color palettes + 10 GDPR-safe font palettes), AppearanceRepository, ThemeContext, AppearanceController, and ThemeStudioController / ThemePackageManager (M4) |
| src/Identity | Local account repository/service, CSRF protected controllers, role/session/version checks and rate limits |
| src/Mail | Local SMTPS configuration, account mail queue and worker |
| src/Administration, src/Apps, src/Cms, src/Contact, src/Gallery, src/Help, src/Marketing, src/Support | Host-side owner admin & onboarding (M1), app showcase & local releases (M2), bilingual CMS, contact inbox, MySQL image gallery, help/FAQ, email designer & local marketing broadcaster (M3), local support tickets & staff |
| src/DeveloperBridge | Owner-only central Fonitas bridge (M5–M10): `CentralApiClient`, `CentralSessionStore` (`0600`), `CentralAppsClient`, `CentralFinanceClient`, `CentralGrowthSupportClient`, and controllers |
| src/FonitasIntegration | RemoteConfig, private BindingStore, typed catalogue/checkout and scoped purchase access clients |
| src/CustomerDashboard | CommerceController, LicenseController, local checkout retry journal and purchase grant repository |
| pages/{en,de}/ | Public page templates, index.twig for each language |
| templates/themes/, templates/{admin,apps,cms,commerce,contact,developer_bridge,frontend,gallery,help,identity,marketing,owner,support}/, components/ | Installable frontend themes and scoped private/admin view templates |
| assets/js and assets/css | React/Vite, CSS design tokens (`palettes.css`, `fonts.css`) and shared styling; build output in public/assets/build |
| database/migrations | Immutable SQL migrations with SHA-256 journal |
| bin/ | CLI migration, local mail worker, owner grant, runtime enrollment/recovery, separate OEM connection |
| installer/ | Independent ReleasePackage verifier, BrowserSetup and SetupActivation transaction |
| tools/ | Released dependency probe, package build, isolated signing/verification, hosted-release readiness probe (`check-release-host.php`) and generated standalone bootstrap |
| Dockerfile, compose.yaml, docker/ | Development-only Apache/PHP/MySQL/Mailpit fixture and baseline server configuration |
| tests/ and .github/workflows/ | Unit scenarios, isolated HTTP and database integration, signed release pipeline and controlled CI/publish preparation |

The [architecture document](architecture.md) records the approved Apache/MySQL/STCMS stack and MVP roadmap. PHP ^8.4 with 8.4 and 8.5 tested, `fonitas/web-license` ^1.0, STCMS 2.0.0, GEMVC HTTP Client 1.3.0, Message Engine 1.3.0, Symfony Mailer ^7.4 and locked production dependencies. STCMS remains upstream. No GEMVC Core v6 work, SQLite fallback, Apache replacement or fork of framework dependencies is part of this project.

### Add a public page or feature

- Copy the appropriate page pattern under pages/en and pages/de. A route such as /en/about resolves a published about.twig or about/index.twig only. Language directory must contain index.twig. Update theme navigation, translations and pages coherently.
- Add reusable templates under components/ or the theme layout. Keep authenticated templates outside the public pages tree. Do not let a user-controlled string select arbitrary Twig files, local paths or upstream services.
- Enhance interactions in assets/js and styles in assets/css, then run npm ci and npm run build on the build machine. Vite manifest and referenced JavaScript/CSS must be present in the release.
- For a new authenticated use case, add an explicit module route and permitted HTTP methods to the router/front-controller policy. Verify local session, current role and version, database readiness, CSRF for state mutation and appropriate rate limiting. Use prepared queries and tightly scoped repositories. Do not open broadly callable methods or skip the platform license gate.
- For an external contract, use a typed use-case-specific client and the approved central endpoint. Keep OAuth/session boundaries, credentials, scoped capabilities, canonical origins, signed certificate validation, rate limits and error/retry semantics intact. Do not route all requests to Fonitas or expose central credential material in JS. See [backend integration](selfhosted-backend-api.md).
- Add unit, contract fixture and real disposable database/HTTP tests in the same PR and update the applicable docs. Cross-repository work should land the verified central contract first, then consume it in the local UI.

## 2. Local development on your workstation

Clone the private repository using your approved GitHub access. Start from the reviewed main branch without a production .env. With Docker Compose v2:

```bash
docker compose up -d --build web
docker compose run --rm installer
docker compose up -d worker
curl -fsS http://localhost:8080/health/live
curl -fsS http://localhost:8080/health/ready
```

Open http://localhost:8080/en/ or /de/ and local Mailpit at http://localhost:8025. The fixture has disposable development credentials and local SMTP, no real provider mail. It sets the development runtime fixture only for the loopback HTTP configuration. It is not a production deployment.

For PHP 8.5, set PHP_VERSION=8.5 consistently for build, run and smoke commands. FONITAS_PORT and MAILPIT_PORT choose unused loopback ports. The database is not published to the host. The Compose migration user is separate from the runtime account. If reusing an existing dev volume with outdated grants, correct grants with authorized DBA operations; never remove a valuable volume to fix a migration.

Run the full test suite from a clean workspace:

```bash
bash tests/http-smoke.sh
docker compose down
```

The smoke harness creates an isolated project and deletes only its own disposable volume. `docker compose down` without -v retains the normal dev volume. Do not use blanket volume removal on an existing deployment.

For code-level checks on a trusted PHP development machine with dependencies:

```bash
composer validate --no-check-publish
composer install --no-interaction --no-plugins --no-scripts
composer check-platform-reqs
composer audit --locked
npm ci
npm run build
find src public bin config tests -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/configuration.php
php tests/identity-unit.php
php tests/runtime-license.php
php tests/web-license-v1-unit.php
php tests/multi-app.php
php tests/frontend-theme.php
php tests/admin-unit.php
php tests/gallery-unit.php
php tests/support-unit.php
php tests/help-contact-cms-unit.php
php tests/apps-unit.php
php tests/marketing-unit.php
php tests/theme-studio-unit.php
php tests/developer-bridge-unit.php
php tests/central-app-m6-unit.php
php tests/central-qa-m7-unit.php
php tests/central-publishing-m8-unit.php
php tests/central-finance-m9-unit.php
php tests/central-growth-support-m10-unit.php
```

The package, browser staging, activation and independent signing integration tests are orchestrated by .github/workflows/release-package.yml using an isolated temporary directory, actual pinned package, fixture HTTPS server and disposable MySQL 8.4. Use the workflow as the source for exact test invocation. These tests are not production release preparation and use no real signing or provider keys.

When testing central development separately, use the [central backend README](https://github.com/gemvc/symfony_fonitas/blob/main/README.md) and its local Compose/quality commands. Central development uses PostgreSQL and separate domain DBs; the installable app's MySQL is not a substitute. Its local default port can clash with the app fixture; allocate distinct ports and explicitly qualified local test origins.

## 3. Database migrations and configuration reference

| Version | Runtime schema |
| --- | --- |
| 001_foundation | platform_installation singleton; migration journal platform_schema_migrations is maintained by Schema |
| 002_identity_users | local accounts, email, password hash, role and verification/version |
| 003_identity_tokens | token digests and expiry |
| 004_identity_rate_limits | bounded rate-limit windows |
| 005_identity_mail_jobs | local authentication mail queue |
| 006_commerce_checkout_attempts | stable per-account/app/offer retry journal |
| 007_oem_purchase_grants | local account/application/license scoped grant state |
| 021_site_appearance | singleton active template, color palette, font palette, brand name and tagline |

The browser first-install transaction also creates the dedicated platform_setup_reservation table after valid license authorization to bind interrupted setup recovery to its random reservation. It is outside the normal numbered migration journal, only needed by the migration/setup authority. The schema class is shared by browser activation and the protected CLI. It serializes installation with a MySQL advisory lock, validates exact checksummed history, and applies known-prefix migrations in order. MySQL DDL commits implicitly, so the SQL files use repeatable DDL and the journal transaction records completion separately. Do not edit the text of applied migration files, invent database history, adopt unrelated schemas or downgrade automatically. Add a new ordered immutable migration contract and tests for an upgrade.

### Production environment

The source [example configuration](../.env.example) lists defaults. The browser wizard writes private runtime configuration with mode 0600. The process environment takes precedence, which must be consistent across web/CLI; activation refuses conflicting settings. Keep the actual .env outside public/, never commit or log it.

| Variable | Purpose / production expectation |
| --- | --- |
| FONITAS_ENV | production |
| APP_ENV | production; prevents STCMS development error pages |
| DEFAULT_LANGUAGE | en (or a published supported language such as de, configured by operator) |
| API_BASE_URL | https://api.fonitas.com/api/v1, fixed for production |
| APP_PUBLIC_URL | exact registered canonical HTTPS origin |
| STCMS_AUTH_ENABLED | false; central auth bridge disabled |
| STCMS_SESSION_COOKIE_SECURE | true |
| DB_HOST / DB_PORT / DB_NAME | localhost Unix socket or verified remote MySQL TCP, port and dedicated schema |
| DB_USER / DB_PASSWORD | restricted runtime account, confidential password |
| DB_SSL_CA | empty for local socket; absolute trusted readable CA path for remote TCP |
| MAIL_FROM | locally authorized sender |
| MAILER_DSN | smtps:// with credentials percent-encoded as needed |
| FONITAS_RUNTIME_LICENSE_DIR | absolute private mode-0700 directory writable by PHP, default project/var/runtime-license |
| FONITAS_LICENSE_PROTOCOL | `web_v1` (official `fonitas-web-license` v1; auto-selected when `FONITAS_INSTALLATION_ID` is set) or `legacy` |
| FONITAS_INSTALLATION_ID | installation UUID required for `fonitas-web-license` v1 (`/license/web/{activate,refresh,deactivate}`) |
| FONITAS_BINDING_FILE | separate absolute private OEM binding file, default project/var/fonitas-binding.json |
| FONITAS_SELFHOSTED_FIXTURE | false in production; development loopback test bypass only |

Migration credentials are supplied for one protected CLI invocation or the authorized activation POST. Never place the migration account in persistent web .env, public logs or the service environment. The browser activation records the exact runtime configuration to prevent silent switching during recovery. Correct a genuinely incorrect already-persisted configuration only through explicit operator recovery; do not overwrite state by submitting changed credentials in the installer.

## 4. Local route map

Here lang is en or de. The application routes are server-rendered STCMS routes, not central API endpoints.

| Local method/path | Meaning |
| --- | --- |
| GET /health/live | process liveness, accessible while runtime disabled |
| GET /health/ready | dynamic license/origin, assets, mail config, Argon2id and schema readiness; 503 if unavailable |
| GET / | redirects to default language |
| GET /{lang}/page | file-based published website content, e.g. /en/ |
| GET/POST /{lang}/auth/register | email-first registration; server verifies email before password selection |
| GET/POST /{lang}/auth/verify | token handoff/clean URL then CSRF-protected completion |
| GET/POST /{lang}/auth/login | local login, secure session |
| GET/POST /{lang}/auth/forgot, /auth/reset | local password reset request and token completion |
| POST /{lang}/auth/logout | CSRF-protected logout |
| GET /{lang}/account | local account |
| GET /{lang}/account/owner | role-gated owner area and connected applications list |
| GET/POST /{lang}/account/owner/appearance | owner-only frontend template, 10 color palettes, 10 font palettes and brand settings |
| GET /{lang}/shop | bound application catalogue (or multi-app storefront when multiple apps are bound) |
| GET /{lang}/shop/{applicationId} | single bound application catalogue |
| POST /{lang}/shop/checkout, /{lang}/shop/{applicationId}/checkout | verified local buyer, offer ID (and bound application ID in multi-app mode) and CSRF |
| GET /{lang}/account/commerce | own checkout journal across bound applications |
| POST /{lang}/account/commerce/reconcile | own existing checkout status |
| GET /{lang}/account/licenses | own local purchase references across bound applications |
| POST /{lang}/account/licenses/attach | signed purchase link (and bound application ID in multi-app mode) plus CSRF |
| GET /{lang}/account/licenses/{licenseId} | live scoped validity |
| POST /{lang}/account/licenses/{licenseId}/revoke | revoke scoped dashboard grant |
| GET /{lang}/account/licenses/{licenseId}/billing | exact purchase billing summary |
| POST /{lang}/account/licenses/{licenseId}/invoice | exact invoice link, explicit CSRF-protected action |
| GET /{lang}/account/licenses/{licenseId}/subscription | exact live read-only subscription status |
| GET/POST /{lang}/admin, /admin/{settings,apps,pages,gallery,help,tickets,staff,messages,marketing,themes,customers,applications} | owner-only host-side administration modules (M1–M4) |
| GET/POST /{lang}/admin/fonitas, /admin/fonitas/{login,mfa,mfa-cancel,organization,disconnect} | owner-only central Fonitas sign-in, 2FA, organization switch and disconnect (M5) |
| GET/POST /{lang}/admin/fonitas/apps/{new,create,{appId}/*} | central app drafts/edits, icon/cover & binary uploads, QA, Web App (`WEB_APPLICATION`) & store publishing, gallery & Sales Matrix offers (M6–M8) |
| GET/POST /{lang}/admin/finance, /admin/finance/{calculations,refunds,settlements}/* | owner finance dashboard, revenue analytics, statements and bank-transfer payouts (M9) |
| GET/POST /{lang}/admin/fonitas/marketing, /admin/fonitas/support | central marketing campaigns/discount codes/attributions and direct Developer → Fonitas support tickets (M10) |

GET/HEAD support and precise method checks are defined in the controllers. Static asset requests do not execute privileged operations. For the central contracts and independent authentication models see [backend integration](selfhosted-backend-api.md) and [Developer Workspace Bridge](developer-workspace-bridge.md).

## 5. Routine operating procedures

Run commands in the activated local project root as the appropriate PHP service identity, with effective production configuration and private state access.

| Task | Command or human operation |
| --- | --- |
| License status | php bin/selfhosted-license.php status |
| Published release probe (operator checkout) | php tools/check-release-host.php RELEASE_BASE VERSION COMMIT PUBLIC_KEY_HEX |
| Force refresh/recover lost response | php bin/selfhosted-license.php refresh |
| Initial CLI enrollment (manual alternative) | Pipe one-time enrollment key to php bin/selfhosted-license.php enroll; do not pass it on command line |
| Intentional rotation | Issue new enrollment key + DNS proof from the eligible central admin; pipe key to php bin/selfhosted-license.php enroll --rotate |
| Local schema install/known-prefix upgrade | php bin/install.php with process-only migration credentials, valid runtime license and backup |
| Worker | php bin/mail-worker.php via cron/service identity, monitor queue/retry errors |
| Verified local owner grant | php bin/grant-owner.php verified-email@example.com |
| App binding / add app / token rotation | Pipe OEM connection key to `php bin/fonitas-connect.php APPLICATION_PUBLIC_UUID`; list with `--list`, remove with `--remove APPLICATION_PUBLIC_UUID` |
| Check liveness/readiness | HTTPS curl /health/live and /health/ready; actual website and private-root checks |

The CLI license recovery commands are available even if normal runtime has been disabled. A successful force refresh can recover renewal or lifted suspension, but cannot override a central refusal or expired entitlement. CLI migration, mail-worker, owner promotion and OEM binding retain the runtime gate. Only a verified existing customer can be granted the local owner role.

### Recover safely

| Symptom | Check / recovery |
| --- | --- |
| Installer refuses access, 403 | Exact pinned host, actual HTTPS virtual host, no query parameters, correct setup authorization and same-origin POST; no forwarded-header bypass |
| Optional installer host check fails, 503 | Review the displayed PHP requirements, dedicated root/private sibling, or filesystem operations category. Check PHP service permissions and required functions with the hosting operator. No release download, license consumption or migration occurs. |
| Staging fails, 503 | PHP ZIP/sodium/cURL requirements, private directory permissions/space, exact release version/commit/key, direct HTTPS and manifest/digest; check error class, never trust an invalid bundle |
| Existing stage / activation says already completed | Confirm marker and release path in private setup directory. Do not delete staged files or activate a different DB; follow existing state or cutover |
| Enrollment fails | Check eligible entitlement, exact site origin and returned DNS TXT proof/expiry. Verify central issuer/JWKS/TLS and time. If enrollment response was lost use persisted credential/refresh; do not blindly rotate |
| Runtime disabled while liveness 200 | License/certificate expiry, suspension, denial persisted, TLS problem, state permissions, clock, DB/mail schema. Inspect status and refresh with operator CLI; no temporary bypass |
| Readiness 503 with valid certificate | Effective .env, assets manifest, PDO MySQL TLS/socket, expected migration checksums, runtime grants, Argon2id, SMTPS configuration |
| License deadline after outage | Restore verified connectivity and authorized refresh before or after cutoff; no added free time or rolling grace |
| Existing DB rejected | First setup requires an empty dedicated schema. Use the same verified reservation for interrupted setup; foreign data requires a new correctly provisioned DB, never delete it |
| SMTP register/reset mail not received | Verify permitted sender, SMTPS connection, correct DSN escaping, mail worker and backlog. Queue retries are bounded, use newest verification link. Readiness is not a delivery check |
| Shop unavailable | Valid runtime plus separate exact OEM binding, approved application and eligible published offers. Central contract deployment, CORS/origin and catalogue response |
| Checkout response lost | Reconcile own existing checkout using stored secret key; if appropriate repeat same existing journal intent. Do not generate a fresh key or call provider confirmation |
| Buyer purchase invalid or grant expired | Verify exact signed link/application and local verified buyer; use refreshed central purchase recovery link as required. No central account password or global customer token |
| Invoice not available | Free purchase, absent verified provider reference, wrong grant, wrong application or revoked access. Do not invent invoice total/status or access customer-wide portal |

If private state is corrupted after a consumed enrollment key, operator recovery/authorized rotation may be needed. Never delete the app/database to remove license state. A deliberate rotation can invalidate previous runtime bearers; existing offline signed certificates expire on their signed cutoff. If operator moves/restores a deployment, retain all data and ensure absolute private paths, configured origin, clock and DNS/enrollment identity remain correct.

## 6. Backup, security and incident handling

- Keep encrypted and access-controlled backups of MySQL data, private .env, runtime license state and lock/activation records, optional app binding, installed source/theme/content and release identity. Do not publish backups within a served web root. Local MySQL contains customer email and purchase capabilities; apply the site's privacy/retention policies.
- Test restoration in a separate isolated environment, with authorization for any external central operations. Restoration to a different origin is not an entitlement transfer. Do not restore an old runtime state and clock to extend a certificate deadline. Restore trusted server time and revalidate the license.
- Restrict database accounts and filesystem permissions. No DDL for web runtime, no root accounts in installer. Keep TLS certificate trust and trusted CA files up to date; never disable verification to work around an incident.
- Keep secrets out of Git, logs, URLs, query strings, HTML, shell history, browser storage, release artifacts and support messages. Avoid logging POST bodies at proxy/WAF; avoid sharing signed purchase or verification links. Use sanitized request/error identifiers.
- Pin trusted releases and exact source commits. Protect the release signing environment, separate build from signing, verify public key independently, publish immutable version directories. Keep artifact integrity evidence and trusted backup. Production signing has to be explicitly configured.
- Rotate only compromised or intentionally changed credentials through the matching central mechanism. Release key rotation changes installer trust provisioning; runtime rotation requires central authorization and domain proof; OEM rotation must retain same binding scope; purchase grant rotation needs a fresh signed customer link. They are separate actions.
- For an update of an existing installation, use reviewed release and backup; run the forward-only migration CLI with dedicated credentials after valid licensing, then verify readiness. The current browser installer intentionally refuses overwriting an existing installation. No automated updater, rollback/downgrade flow or domain transfer wizard exists. Design and qualify an upgrade/rollback procedure before paid rollout.

## 7. Verification evidence and pilot checklist

Current repository CI contains two regular PR/main workflows, one path-filtered/manual dependency preflight workflow, and one manual production preparation workflow.

| Workflow | Scope |
| --- | --- |
| Scaffold CI (`scaffold-ci.yml`) | PHP 8.4/8.5, Composer validation/audit, config/identity/runtime scenarios, real Apache/MySQL + Mailpit and controlled HTTPS commerce/runtime fixture, customer record preservation |
| Selfhosted release package (`release-package.yml`) | PHP 8.4/8.5, Node 24 asset build, actual package build, signature/digest and ZIP attack rejection, standalone generated installer request harness and authorized host compatibility check, real synthetic HTTPS download, operator hosted-release probe with refusal/cleanup tests, actual HTTPS Apache staging, activation, MySQL installation, manual fixture cutover and runtime recovery with network-disabled fixture, MySQL 8.4 setup transaction with signed test authority, separate signing/verification and replay denial |
| MVP dependency preflight (`dependency-preflight.yml`) | Path-filtered PR / manual PHP 8.4/8.5 check resolving exact released GEMVC/STCMS packages (`tools/dependency-probe.json`) and testing InnoDB rollback against disposable MySQL 8.4 |
| Prepare signed Selfhosted release (`prepare-signed-release.yml`) | Manually triggered main-only exact-commit build after both successful push workflows; Node 24 asset build, protected key and independently pinned public key, no production service test or automatic upload to release host |

The bootstrap request harness supplies synthetic PHP server variables in tests; it is not shipped with the installer. A separate actual Apache HTTPS fixture runs both browser form stages under the PHP service account on both PHP versions: signed release staging, normal production HTTPS runtime transport against a loopback-only synthetic authority, MySQL 8.4 through a shared Unix socket, operator DocumentRoot cutover and runtime denial/recovery. The web and database containers have no external network or published ports. The fixture maps the production issuer hostname only inside the disposable web container. No real central enrollment, DNS, SMTP delivery or payment is performed. Activation uses a real disposable MySQL instance and a synthetic signing authority in the direct transaction test. The independent Apache/runtime HTTPS smoke covers the real central client against a controlled fixture. These combined tests provide useful coverage without establishing a real hosted browser/central/payment acceptance result.

Before closing SH-07, perform and record the following on an authorized pilot domain and test-mode infrastructure:

- [ ] Verify reviewed central backend and Developer Panel deployment including migrations, actual issuer/JWKS and published agreement.
- [ ] Provision dedicated release signing environment, publish a version/commit pinned signed bundle to immutable direct HTTPS hosting, verify integrity independently.
- [ ] Generate tailored installer and private token; retain trusted operator handoff. Confirm dedicated HTTPS host, private sibling, distinct DB users and owner SMTPS.
- [ ] Reserve origin, accept tested terms, start eligible trial, issue DNS proof/key and perform first-stage download.
- [ ] Perform actual HTTPS browser activation with central license, create schema and verify runtime credentials private; verify cutover and old bootstrap inaccessible.
- [ ] Verify health, language pages, asset/load paths, secure cookies, local email registration/verification/password reset and verified owner promotion; start worker and verify delivery.
- [ ] Exercise independent app binding and scoped checkout/license/billing against approved sandbox contracts; confirm a failed or pending order never grants entitlement.
- [ ] Inject a controlled communication outage, expiry/suspension and renewal/recovery with no customer rows lost and no grace beyond signed cutoff. Use test-mode services/fixtures, not disruptive production network or customer data.
- [ ] Verify least-privilege DB grants, file access denial, logs/no token disclosure, backup and isolated restore. Record security and operational limitations.
- [ ] Implement/qualify platform provider verification adapters and approved tax/agreement/refund policy before any paid platform order is enabled. No real charge without separate authorization.

### Operator sign-off record (template)

| Field | Record after execution |
| --- | --- |
| Pilot origin / organization / installation IDs | |
| Backend image and deployed commit / Developer Panel release | |
| Local package version, commit, SHA-256 and release public key fingerprint | |
| Apache, web PHP, CLI PHP, MySQL versions | |
| Verified agreement version and entitlement cutoff (no secrets) | |
| Readiness and SMTP / customer-flow results | |
| License recovery, suspension and data preservation evidence | |
| Backup/restore result, exceptions, approving operator and date | |

Do not record private keys, passwords, bearer tokens, raw signed links or actual customer personal data in the sign-off report.
