# Architecture and MVP scope

Status: phase 1 source review documented; released dependencies passed initial PHP 8.4/8.5 qualification. Owner selected Apache and MySQL on 2026-12-16; the revised MySQL probe passed on both PHP versions. See [Foundation and contract review](foundation-review.md). Phase 2 introduces the local runtime scaffold; see [Scaffold installation](scaffold-installation.md). Phase 3 adds local email-first identity, SMTP queue, and account sessions; see [Local identity](local-identity.md). Phase 4A adds the bounded catalogue and central checkout adapter; see [Commerce integration](commerce-integration.md). Phase 4B1 introduces signed purchase linking and per-purchase central license validity; Phase 4B2A adds purchase-scoped, read-only payment, invoice and subscription views; Phase 4B2B1 adds read-only reconciliation of existing checkout attempts; subscription mutations, expired-session replacement and the production pilot remain pending.

SH-06A adds [local installation-scoped runtime licensing](selfhosted-runtime-license.md). SH-06B1–B4 implement signed packaging, standalone browser staging/activation (including an optional authorized host compatibility check), controlled release preparation, hosted-release readiness probing (`tools/check-release-host.php`) and end-to-end HTTPS Apache installer CI qualification. The [system handbook](selfhosted-handbook.md) is the consolidated current reference; see [backend integration](selfhosted-backend-api.md) and [installation guide](selfhosted-installation-guide.md). Existing Apache/MySQL and GEMVC/STCMS versions remain unchanged. Actual protected release signing, HTTPS artifact hosting and hosted acceptance remain pending.

## Purpose

Provide a self-hosted application platform that an application owner can install on their own domain. It combines a branded public website and a local customer dashboard with an application management area. It is an installable modular monolith, not a rewrite of the central Fonitas service.

## Strategic principles

Every architectural and product decision in this repository is governed by four reference principles:

- **Financial objective (recurring developer subscriptions):** Generate predictable monthly and annual subscription revenue from application developers (e.g. €12/month or €99/year) by giving them a complete, customizable white-label (OEM) platform for selling, licensing, and supporting their web, desktop, and mobile apps under their own brand.
- **Technical objective (minimal central load and backend simplicity):** Offload maximum traffic, compute, and data storage from the central Fonitas server so the central backend stays lean and focused. Public website rendering, local customer accounts, authentication mail, support tickets, gallery, help/documentation, and site customization run entirely on the developer's own host and MySQL database.
- **Legal objective (reduced data-holding risk for Fonitas):** Minimize Fonitas's legal and data-protection exposure from holding end-customer personal data. Local customer accounts, passwords, sessions, emails, and support records remain in the developer's database, placing data-controller responsibility for end-customer data on the developer who operates the installation.
- **Central control of critical chokepoints:** Offloading load and end-customer data must never surrender Fonitas's authoritative control over its core commercial and trust chokepoints. Central Fonitas remains the sole authority for:
  - Selfhosted installation subscriptions, domain-bound signed runtime certificates, and suspension/revocation (with strictly bounded offline grace);
  - Authoritative payment processing, settlement, and billing records;
  - Authoritative application license issuance, live validity, and revocation;
  - Application approval, OEM binding credentials, and signed release trust.
- **Multi-app panel support (centrally metered):** The local platform supports multiple bound applications per installation (`BindingStore` v2 with backward-compatible v1 single-app reads, `bin/fonitas-connect.php` add/rotate/`--list`/`--remove`, multi-app storefront `/shop` and `/shop/{applicationId}`, per-app checkout/reconcile/license token scoping, and owner connected-apps view), while local commerce/grant tables (`006`, `007`) already scope records by `application_id`. The commercial model allows one installation to host multiple applications belonging to the same Fonitas Organization: the base installation subscription covers the first application (target baseline: 99/year, with monthly billing ~30–33% higher), and each additional application is metered centrally from its registration date (target baseline: 49/year, with monthly billing ~30–33% higher). Central Fonitas Commercial and License remain the sole authority for exact prices, currency, validity terms, and app-slot enforcement; all future local modules (`Administration`, `Support`, gallery, help/docs) must remain `application_id`-scoped from day one.

## Component and data ownership

| Component | Planned responsibility |
| --- | --- |
| App platform (this repository) | Installation and configuration, public website and content, local account lifecycle, customer dashboard, application-specific administration, tickets and authentication emails |
| [STCMS 2.0.0](https://github.com/gemvc/stcms/releases/tag/2.0.0) | Reusable frontend foundation: Twig, React/Vite, multilingual routing, server-side sessions and explicitly configured service integration |
| [GEMVC HTTP Client 1.3.0](https://github.com/gemvc/http-client/releases/tag/1.3.0) | Server-side HTTP transport |
| [GEMVC Message Engine 1.3.0](https://github.com/gemvc/message-engine/releases/tag/1.3.0) | Explicitly selected application-message protocol where supported by both sides |
| [Central Fonitas Symfony backend](https://github.com/gemvc/symfony_fonitas) | Marketplace and catalog, central sales/billing, subscriptions and authoritative license/entitlement operations |

The planned boundaries are not claims that all corresponding APIs already exist. Verify the current Symfony repository and published interface contracts before implementing each integration. Keep central marketplace/support functions distinct from application-specific support. Do not copy central business logic into the self-hosted app.

The application owner controls the local account database and authentication mail delivery. A local application customer is not automatically equivalent to a central Fonitas marketplace identity. Share only necessary application identity, purchase and entitlement references with Fonitas. The exact linking and authorization protocol must be designed against existing APIs. Central payment processing and license issuance remain authoritative; never create entitlement solely from browser or local claims.

## Design baseline

- Modular monolith: one deployable application with explicit internal application modules. No initial microservice proliferation.
- STCMS and GEMVC packages remain separately versioned and reusable; Fonitas business rules belong in this repository.
- Composer-installed STCMS, with Twig layouts, themes, language-specific content, and React for interactive features. Avoid forking the packages or reintroducing Guzzle.
- Use the released GEMVC Core 5.22.6 compatibility baseline and PHP 8.4/8.5. No GEMVC Core v6 work.
- Production/self-hosted baseline: Apache HTTP Server 2.4 with PHP, and MySQL 8.4 LTS (InnoDB, utf8mb4, PDO MySQL), one app-owned database per installation. No SQLite dependency or fallback. Apache's document root must be the project's public/ directory; private configuration, application code, dependencies and data remain outside it. Qualify actual Apache routing and MySQL connectivity before calling the scaffold runnable.
- Configure service upstreams explicitly on the server. Do not expose a generic proxy or permit client-selected upstream URLs. Select the Message Engine profile only after verifying that the service actually supports it.
- Reuse STCMS 2.0.0 session boundary and CSRF facilities where applicable; its built-in JSON auth bridge is opt-in and does not provide an identity provider, MFA, token refresh or upstream token revocation.
- Implement account authentication and account email workflows locally. Never render service credentials, session secrets or bearer tokens into HTML or JavaScript; preserve backend authorization checks.
- Design for straightforward installation, configuration, updates, backups and recovery. No real secrets in Git.

## Proposed logical modules

| Module | Scope |
| --- | --- |
| Installation & configuration | Project bootstrap, runtime configuration, initial setup, installation state, migration and update workflow |
| Runtime license | Signed installation-scoped runtime certificate verification, bounded offline grace and HTTP/CLI gate |
| Website & content | Templates, theming, language selection, page/content management, gallery and help/documentation |
| Local identity | Account registration, email verification, login/logout, password reset, sessions, role and authorization model |
| Customer dashboard | Application-specific account and support views, verified purchases, licenses, subscriptions and invoice references |
| Fonitas integration | Typed, narrowly scoped calls and contracts to central APIs; error handling and reconciliation |
| Application administration | Branding, site settings, local customer management, support permissions |
| Support | Application-owned ticket lifecycle and messages |
| Mail | Application-owned authentication emails and app-specific notifications |

The scaffold implements `Configuration`, `Installation` and `Website` under `src/`. Phase 3 implements `Identity` and `Mail` under `src/`. Phase 4A adds `FonitasIntegration` and `CustomerDashboard` for the bound catalogue, central checkout and local retry journal. Phase 4B1 extends `CustomerDashboard` with buyer-authorized license validity using central grants. Phase 4B2A extends the same scopes to read-only Payment data and exact invoice links. Phase 4B2B1 adds a separate read-only checkout journal reconciliation. SH-06A adds `RuntimeLicense` under `src/`, and SH-06B adds the standalone `installer/` and `tools/` release pipeline. Phase 5 adds `Administration` (owner dashboard, branding/theme/logo settings, local customer directory, connected OEM apps overview), `Cms` (bilingual custom pages and footer links), `Gallery` (owner-managed image gallery with name/title/link/description and CSP-safe media streaming), `Help` (searchable bilingual Help/Docs and FAQ center), `Support` (application-scoped customer tickets, owner/support staff management with `Role::Support`, ticket assignment, response-time/resolution analytics, and async SMTP notifications), and `Contact` (public contact form with honeypot anti-spam, async SMTP delivery, and owner message inbox). Expired-session replacement and subscription mutations remain future work. Organize implementation by use case and maintain clear contracts between modules.

## MVP delivery sequence

1. **Foundation and contract review.** Inspect the current central backend APIs, select a compatible GEMVC runtime, define identity and installation trust boundaries, and agree on datastore/migration approach. Document which API contracts are ready, partial or missing.
2. **Runnable scaffold.** Composer-installed STCMS, configuration, front controller, Twig layouts, themes, React/Vite assets, multilingual routing, health checks and a reproducible Apache/MySQL installation. Verify package resolution and actual Apache/PHP/MySQL runtime compatibility.
3. **Local identity.** Application account registration, verification, login/logout and reset, local mail delivery, server-side authorization, sessions and CSRF protections.
4. **Customer flow.** Phase 4A: bound catalogue and guest checkout with a local retry journal against a controlled backend. Phase 4B1: buyer-authorized purchase reference and license/entitlement validity via signed claim and installation-scoped capability (requires corresponding central release). Phase 4B2A: read-only payment summary, invoice references and exact hosted invoice access, and live subscription status. Phase 4B2B1: reconciliation of recorded checkout attempts using local journal proof. Phase 4B2B2: separately approved subscription-management and expired-session recovery contracts. Test against a controlled backend before production credentials.
5. **Application management and support.** Owner/admin settings, local customers, application-specific tickets and support workflows.
6. **Hardening and first installation.** Automated integration and security tests, upgrade and backup/recovery documentation, and validation of one real application deployment. Consider Infrasible as the first pilot, subject to owner approval.

## Explicit non-goals

- Rewriting the central Symfony platform before the application MVP reveals concrete needs.
- Starting GEMVC Core v6 development.
- Replacing STCMS with a proprietary fork.
- Processing central payments or issuing authoritative licenses locally.
- Production security claims before real backend and installation tests.

## Review and release process

Keep architecture decisions in this repository. Implement small reviewable pull requests, with CI and integration tests before merge. Resolve released Composer dependencies rather than silently targeting development branches (`gemvc/stcms:2.0.0`, `gemvc/http-client:1.3.0`, and `gemvc/message-engine:1.3.0` are resolved and locked in `composer.lock`). Keep the public packages on their independent release cycles.

## Decisions still to be made

- Hosted Apache/PHP configuration, production release credentials/hosting, pilot cutover and supported update/rollback strategy. Apache, MySQL, immutable migrations and signed first-install workflow are implemented.
- Phase 4B1 uses a separately approved per-purchase capability contract; Phase 4B2A reuses that read scope for exact-purchase billing; Phase 4B2B1 uses a separate order-specific secret for recorded checkout status, not a buyer identity or purchase grant. Phase 4B2B2 must define separate scopes for subscription mutations and expired-session replacement. Phase 4A installation credentials alone never authorize buyers.
- Production SMTP provider and real installation credentials; Phase 3 supports owner-configured SMTPS and an isolated local Mailpit fixture.
- First pilot application and acceptance tests.

This architecture is a starting point for discussion in the new project; it is not authorization to create production credentials, deploy services, or change the central Fonitas backend.
