# Architecture, Modules, Security & Frontend Contract

> For the canonical 3-pillar Fonitas ecosystem boundaries (`symfony_fonitas`, `Fonitas-developer-panel`, and `fonitas-stcms-app-platform`), see [`ECOSYSTEM_ARCHITECTURE.md`](../ECOSYSTEM_ARCHITECTURE.md).

## 1. Purpose & Strategic Principles

`fonitas-stcms-app-platform` (**Business Portal**) is an installable modular PHP monolith built on **GEMVC** and **STCMS** that lets developers run a white-label website, app showcase, storefront, customer portal, support desk, help center, gallery, and email marketing platform on their own domain (cPanel/Apache hosting or VPS/Docker).

Four architectural principles govern the codebase:
- **Edge-First / Host Offloading:** Public website rendering, local customer accounts, authentication mail, support tickets, gallery, help/docs, CMS pages, local releases, marketing campaigns, and theming run on the developer's own host and MySQL database.
- **Data-Controller Separation:** End-customer personal data (accounts, passwords, sessions, tickets, contact messages) stays in the developer's local MySQL database.
- **Central Control of Critical Chokepoints:** Central `symfony_fonitas` remains the sole authority for Business Portal runtime subscriptions/certificates, organization & staff SSO/RBAC, authoritative payments & settlements, application license issuance/validity, OEM binding, and signed release trust.
- **Multi-App Support (Centrally Metered):** One installation can bind and sell multiple approved applications belonging to the same Fonitas Organization (`BindingStore` v2, `/shop`, `/shop/{applicationId}`, `application_id`-scoped commerce, grants, support, help, and gallery).

## 2. Technology Stack

| Component | Version / Requirement | Responsibility |
| --- | --- | --- |
| PHP | `^8.4` (8.4 & 8.5 tested in CI) | Runtime with `curl`, `pdo`, `pdo_mysql`, `session`, `sodium`, `zip` (setup/themes), Argon2id |
| Web Server | Apache HTTP Server 2.4 (+ optional Caddy 2 in `compose.prod.yml`) | Single dynamic entry point `public/index.php`; private app root outside DocumentRoot |
| Database | SQLite, MySQL 8.4 LTS, MariaDB, or PostgreSQL (`DB_DRIVER`) | One app-owned database per installation; immutable SHA-256 migrations (`001`–`025`) via `Schema` + `PortableSchemaSql` |
| `gemvc/stcms` | `2.0.0` | Twig layouts, multilingual routing, cookie-only PHP session & CSRF boundary (`STCMS_AUTH_ENABLED=false`) |
| `fonitas/web-license` | `1.0.0` vendored in `third-party/fonitas-web-license/` | Official Ed25519 `fonitas-web-license+jwt` runtime license verification SDK |
| `gemvc/connection-pdo` & `connection-contracts` | `^2.1` / `^2.0` | Request-scoped PDO connection reuse and MySQL TLS CA verification |
| `gemvc/http-client` & `message-engine` | `1.3.0` | Server-side HTTP transport |
| `symfony/mailer` | `^7.4` | Local SMTPS outbound mail delivery via async CLI worker |
| Frontend Assets | Vite + React + Tailwind CSS (`assets/js`, `assets/css`) | Prebuilt into `public/assets/build/`; Node is not required at runtime on target hosts. Public pages use shadcn-style tokens mapped from the `--fn-*` palettes. |

## 3. Data Ownership Boundaries

| Data / Authority | Owner & Location |
| --- | --- |
| Developer identity, organization, staff roles, app approval, registered origins | Central `symfony_fonitas` (`Identity`, `Organization`, `Application`) |
| Platform subscription, agreement receipts, runtime certificate signing & suspension | Central `symfony_fonitas` (`Commercial`, `Contract`, `License`) |
| Marketplace offers, Stripe checkout, authoritative billing, invoices & app licenses | Central `symfony_fonitas` (`Gallery`, `Payment`, `License`, `Finance`) |
| Release ZIP, detached Ed25519 signature & manifest | Separately trusted release publisher over immutable HTTPS |
| Local end-customer accounts, Argon2id hashes, sessions, tokens, mail queues | Local MySQL & PHP sessions (no central account created) |
| CMS pages, gallery, help/FAQ, support tickets, contact inbox, app showcase, local release files, local marketing, site appearance | Local MySQL (`008`–`025`) plus private `var/app-releases/` |
| Runtime credential/certificate, OEM bindings, central staff assertions & sessions | Private local `0600`/`0700` files outside `public/` (encrypted at rest when `APP_ENCRYPTION_KEY` is set) |
| SMTP credentials & local outbound mail | Local owner / SMTP provider |

## 4. Four Independent Authorization Layers

| Layer | What It Authorizes | Credential / Evidence |
| --- | --- | --- |
| **1. Selfhosted Runtime License** | Operation of this installation (HTTP, readiness, CLI workers/tools) | One-time enrollment key + DNS TXT proof → runtime bearer + Ed25519 certificate (`web_v1` or `legacy`), max 24h offline grace |
| **2. Central Panel Staff SSO / RBAC** | Organization staff access to Business Portal admin desks (`PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT`) | Central Fonitas login (+2FA) at `/{lang}/admin/fonitas` → Ed25519 `fonitas-panel-auth+jwt` assertion (5m online recheck, 24h offline grace) |
| **3. OEM Application Binding** | Application-scoped catalogue & installation-authorized OEM requests | Separate one-time OEM connection key (`fpk_`) → per-app installation bearer (`fpi_`) tied to `(application_id, origin)` |
| **4. Buyer Purchase Access** | One verified local buyer's live license validity & read-only billing/invoices | Verified local session + signed central purchase link → 90-day per-purchase grant token (`fpg_`) + OEM installation bearer |

Additionally, the standalone browser installer (`install.php`) uses a separate 64-hex **setup authorization token** (only its SHA-256 digest is embedded in `install.php`) strictly for first-install staging and activation.

## 5. Modular Source Layout (`src/`)

Composer maps `Fonitas\Platform\` to `src/`:

| Path | Responsibility |
| --- | --- |
| `public/index.php` | Sole HTTP front controller: method/POST allowlist, security headers, `/health/live`, env load, origin & runtime license gate, `/health/ready`, STCMS bootstrap |
| `src/Configuration` | `Environment` (process env precedence, production locks) and canonical `SiteOrigin` |
| `src/Installation` | `DatabaseConnection` (`sqlite`, `mysql`, `mariadb`, `pgsql` over `gemvc/connection-pdo`), `MySqlConnection` (compat facade), `SqlDialect`, `PortableSchemaSql`, and `Schema` (advisory lock, SHA-256 journal, 1-query `isRuntimeReady()`) |
| `src/RuntimeLicense` | `RuntimeGate`, `RuntimeLicense`, `WebLicenseAuthority`/`WebLicenseCertificate` (`fonitas/web-license` v1.0.0), `CentralAuthority` (legacy), `StateStore` |
| `src/PanelAuth` | `PanelAuthContext`, `PanelGuard`, `PanelAuthClient`, `PanelAssertionVerifier`, `PanelSessionStore`, `PanelPrincipal`, `PanelRole`, `SupportScope` |
| `src/Security` | `DataCipher` (`XChaCha20-Poly1305` authenticated encryption + blind indexes) and `KeyRotator` (idempotent zero-downtime key rotation) |
| `src/Website` | `PublicRouter`, `HttpCache` (security headers, RFC 9110 weak ETag / `304`), `AssetManifest` |
| `src/Frontend` | `ThemeRegistry`, `AppearanceSettings`, `AppearanceRepository`, `ThemeContext`, `AppearanceController`, `ThemeStudioController`, `ThemePackageManager` |
| `src/Identity` | `Account`, `Role`, `Credentials`, `AccountRepository`, `IdentityService`, `LocalSession`, `RateLimiter`, `IdentityController` |
| `src/Mail` | `MailConfiguration`, `SmtpMailerFactory`, `AccountMailQueue`, `AccountMailer` |
| `src/Administration` | `AdminController`, `OverviewHome` (role-filtered `/{lang}/admin` landing), `SiteSettings`, `SiteSettingsRepository`, `OnboardingChecklist`, `CustomerDirectory` |
| `src/Apps` | `AppShowcaseController`, `AppShowcaseRepository`, `AppShowcase`, `AppRelease`, `AppReleaseFile`, `AppReleaseStore` (`applications/` on split installs, otherwise private `var/app-releases/`), `TestRequestController`, `TestManifest` (Fonitas test-request readiness) |
| `src/Cms` | `CmsController`, `CmsPageRepository`, `CmsPage` |
| `src/Gallery` | `GalleryController`, `GalleryRepository`, `GalleryItem` |
| `src/Help` | `HelpController`, `HelpRepository`, `HelpArticle` |
| `src/Contact` | `ContactController`, `ContactRepository`, `ContactMessage`, `ContactMailQueue`, `ContactMailer` |
| `src/Support` | `SupportController`, `TicketRepository`, `SupportStaffRepository`, `Ticket`, `TicketMessage`, `SupportMailQueue`, `SupportMailer` |
| `src/Marketing` | `MarketingController`, `MarketingRepository`, `EmailTemplate`, `EmailRenderer`, `MarketingMailQueue`, `MarketingMailer` |
| `src/FonitasIntegration` | `RemoteConfig`, `BindingStore` (v2 multi-app), `FonitasClient`, `PurchaseAccessClient`, `PurchaseLink`, typed DTOs |
| `src/CustomerDashboard` | `CommerceController`, `LicenseController`, `CheckoutAttempts`, `PurchaseGrants` |
| `src/DeveloperBridge` | `CentralApiClient`, `CentralSessionStore`, `DeveloperBridgeController`, `InstallationOrganization` (pins the portal to the licensed organization), `CentralAppController`/`CentralAppsClient`, `CentralFinanceController`/`CentralFinanceClient`, `CentralGrowthSupportController`/`CentralGrowthSupportClient` |
| `bin/` | CLI tools: `fonitas-site-init.php`, `install.php`, `mail-worker.php`, `selfhosted-license.php`, `fonitas-connect.php`, `grant-owner.php`, `rotate-encryption-key.php` |
| `installer/` & `tools/` | Standalone `install.php` generator, `ReleasePackage`, `BrowserSetup`, `SetupActivation`, release signing/verification & `check-release-host.php` |

## 6. Local Identity, Security & At-Rest Encryption

- **Email-First Local Identity:** Pending registration has no password; a 24h verification link (SHA-256 digest in DB) authorizes setting an Argon2id password (12–128 bytes). Reset links expire in 30 minutes. Password or role changes increment `auth_version` and invalidate older sessions.
- **Sessions & CSRF:** Cookie-only (`Secure`, `HttpOnly`, `SameSite=Lax`), 30m idle / 12h absolute timeout for local sessions (30m idle / 24h absolute for panel staff slots), rotated on login/logout. All mutations require valid STCMS CSRF tokens and explicit POST allowlisting in `public/index.php`.
- **At-Rest Encryption (`DataCipher`):** When `APP_ENCRYPTION_KEY` (32-byte base64) is set, sensitive DB columns (`oem_purchase_grants.grant_token`, `support_tickets.subject`, `support_messages.body`, `contact_messages.{sender_name,sender_email,subject,message}`) and private `0600` token files (`var/developer-central-session.json`, `var/panel-central-*.json`, `var/panel-staff-sessions.json`, `var/fonitas-binding.json`) are encrypted with `XChaCha20-Poly1305`. `APP_ENCRYPTION_KEY_PREVIOUS` + `bin/rotate-encryption-key.php` support zero-downtime key rotation.
- **Async Mail Worker (`bin/mail-worker.php`):** Reuses a single SMTPS connection per run and processes bounded batches (up to 25 account, 25 support, 25 contact, and 50 marketing jobs per invocation) with retry backoff.

## 7. Frontend Theme Engine & Developer Contract

The customizable frontend layer (`templates/themes/`, `pages/`, `components/`, `assets/`, `email-templates/`) is strictly separated from the backend core (`src/`, `bin/`, `database/`):

- **Three Orthogonal Axes (`site_appearance`, migration `021`):**
  1. **Layout Template (`template_slug`):** Discovered from `templates/themes/<slug>/layout.twig` (+ optional `theme.json` and `theme.css` served at `/media/theme/{slug}.css`). Managed via `/{lang}/account/owner/appearance` and Theme Studio (`/{lang}/admin/themes`).
  2. **Color Palettes (10 built-in, `<html data-palette="...">`, `assets/css/palettes.css`):** Light (`ocean`, `emerald`, `slate`, `sunset`, `royal`, `rose`, `amber`, `forest`) and Dark (`midnight`, `obsidian`). Zero inline `<style>` tags (CSP `default-src 'self'` compliant).
  3. **Font Palettes (10 GDPR-safe local/system stacks, `<html data-font="...">`, `assets/css/fonts.css`):** `modern-sans`, `geometric`, `editorial-serif`, `tech-mono`, `humanist`, `swiss`, `classic-book`, `studio-contrast`, `minimal-clean`, `code-craft`.
- **Twig ViewModel (`ThemeContext::load()`):** Exposes `theme.template`, `theme.layout`, `theme.custom_css_url`, `theme.color_palette`, `theme.font_palette`, `theme.brand_name`, and `theme.tagline` (falling back to `AppearanceSettings::defaults()` if DB is unavailable).
- **CSS Custom Properties:** `--fn-bg`, `--fn-surface`, `--fn-surface-alt`, `--fn-text`, `--fn-muted`, `--fn-primary`, `--fn-primary-fg`, `--fn-accent`, `--fn-border`, `--fn-input-border`, `--fn-focus`, `--fn-font-heading`, `--fn-font-body`, `--fn-font-mono`, `--fn-heading-tracking`. Public pages also expose shadcn-style aliases (`--background`, `--foreground`, `--card`, `--primary`, `--border`, `--ring`, `--radius`) from those palette tokens in `assets/css/public.css`.
- **Theme Security:** `ThemeRegistry` allowlists `[a-z0-9-]+` and rejects symlinks. `ThemePackageManager` enforces Twig sandbox / dangerous-construct checks, ZIP-bomb size/entry limits, and CSS hardening on uploads. Admin desks use the dedicated `templates/dashboard/layout.twig` (sidebar, profile menu, role-filtered navigation) and stay isolated from the public website theme. Access requires `PanelAuthContext` `content` capability (`PANEL_ADMIN`, `PANEL_CONTENT`, or local `Role::Owner`).
- **Post-login overview:** `GET /{lang}/admin` is the staff landing page. `OverviewHome` shows license days remaining, apps, staff/members, ticket counts, sales, and quick actions only when the signed-in role is allowed to see that data.
- **My Apps:** Content/admin staff define local app pages at `/{lang}/admin/apps`, upload installer binaries (zip/dmg/pkg/exe/msi/apk/appimage/deb, max 200 MB) into private `var/app-releases/`, and publish SHA-256-verified streaming downloads at `/{lang}/apps/{slug}/releases/{id}/download`.
- **Fonitas test request:** `PANEL_ADMIN` opens `/{lang}/admin/fonitas/test`, selects a local app and version, and reviews a type-specific testing manifest. The request stays blocked until the manifest is complete. This desk does not submit QA or start publishing.
- **Pinned organization:** Each installation stays bound to the licensed Fonitas organization. Profile shows that organization as read-only; `POST /{lang}/admin/fonitas/organization` does not switch orgs.
- **Composer package layout:** The platform installs as `gemvc/fonitas-stcms-app-platform`. `php vendor/bin/fonitas-site-init.php` publishes the OEM site folders (`templates/`, `pages/`, `components/`, `assets/`, `public/files/`, `public/assets/build/`, `applications/`, `email-templates/`, `AI.md`). Site files override package defaults. Package updates do not overwrite owner edits. The published `public/index.php` returns existing CSS/JS files to the PHP built-in server before loading the package router.

## 8. Implementation Status & Remaining Scope

- **Implemented & CI-Tested on `main`:** Milestones **M1–M10** (onboarding, Theme Engine & Theme Studio, My Apps with local installer hosting, Email Designer & marketing, CMS, gallery, Help/FAQ, contact, support tickets, Central Developer Bridge), **Phases 01–13** (HTTP lifecycle PDO reuse, Twig/ZIP/CSS hardening, `flock`/`fsync` session refresh deduplication, streaming multipart uploads, `XChaCha20-Poly1305` encryption + key rotation, Central Panel Staff Ed25519 SSO/RBAC, role-aware dashboard, production Docker Compose + Caddy), `fonitas/web-license` v1.0.0 runtime licensing, SH-06B signed release/browser installer pipeline, role-filtered post-login overview, installation-pinned organization, and the Fonitas test-request readiness desk.
- **Pending Production Pilot / Future Contracts:** Protected production release signing & immutable HTTPS artifact hosting, central platform subscription payment adapters (SH-07), integrated installer download inside Developer Panel, automated updater/rollback, and central contracts for buyer subscription mutations and expired checkout session replacement (Phase 4B2B2).
