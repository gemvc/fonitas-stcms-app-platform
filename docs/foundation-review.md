# MVP phase 1 — foundation and contract review

> Historical Phase 1 review record. For the current consolidated architecture, implemented APIs, and installation procedures, start with the [System handbook](selfhosted-handbook.md).

Status: owner selected Apache and MySQL (no SQLite) on 2026-12-16 following source review and initial successful dependency preflight. Revised MySQL dependency qualification passed. No application scaffold, production credential, live API request or central backend change.

## Reviewed evidence

- [Platform architecture](architecture.md), merged in [PR #1](https://github.com/gemvc/fonitas-stcms-app-platform/pull/1).
- Symfony source snapshot: [9981a3ce](https://github.com/gemvc/symfony_fonitas/tree/9981a3ce485b12f52ffdb70e3311b9719b163f2a). Reviewed its architecture, Application, Organization, Identity, Payment, License and Support docs, [security configuration](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/config/packages/security.yaml), [OpenAPI](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/contracts/openapi/fonitas-v1.yaml) and the controllers/handlers cited below. This is repository evidence, not proof of the deployed version.
- [STCMS 2.0.0 source](https://github.com/gemvc/stcms/tree/2.0.0): README, onboarding, Composer manifest, Bootstrap, Application, Router, MultilingualRouter, ApiClient, Request, Response and AuthSession. Where examples differ from the tagged implementation, the implementation wins.
- [GEMVC Core 5.22.6 manifest](https://github.com/gemvc/gemvc/blob/5.22.6/composer.json), [Message Engine 1.3.0 manifest](https://github.com/gemvc/message-engine/blob/1.3.0/composer.json).

## 1. Runtime candidate and release gate

| Dependency | Candidate | Evidence / status |
| --- | --- | --- |
| PHP | 8.4 minimum; 8.4.28 and 8.5.13 passed CI preflight | STCMS, HTTP Client, Message Engine and GEMVC Core permit PHP 8.2–8.x. Select 8.4 for this application, independent of central Symfony's own runtime. |
| Web server | Apache HTTP Server 2.4 | Owner-approved self-hosted baseline; Apache/PHP HTTP boot must be qualified in phase 2. |
| Database | MySQL 8.4 LTS, InnoDB, utf8mb4 | Owner chose MySQL; select MySQL 8.4 LTS as initial supported release. PDO MySQL is required. Actual MySQL 8.4.13 smoke tests passed on PHP 8.4.28 and 8.5.13. No SQLite, MariaDB or PostgreSQL compatibility claim. |
| GEMVC Core | `gemvc/library:5.22.6` | Stable release visible on [Packagist](https://packagist.org/packages/gemvc/library). Its manifest permits HTTP Client 1.3 and Symfony Dotenv 7; combined exact-release graph installed successfully in CI. |
| STCMS | `gemvc/stcms:2.0.0` | GitHub tag exists; initially the public Packagist webpage did not list it. Actual fresh Composer installation in CI resolved 2.0.0 from the public registry. |
| HTTP Client | `gemvc/http-client:1.3.0` | Visible on [Packagist](https://packagist.org/packages/gemvc/http-client). |
| Message Engine | `gemvc/message-engine:1.3.0` | GitHub tag exists; CI resolved and installed 1.3.0 with response-contracts 1.1.0 from the registry. |

STCMS is a standalone Composer library; it does not depend on GEMVC Core. Use STCMS as the single web entry point. The released Core 5.22.6 is the proposed compatible GEMVC baseline for backend facilities when actually needed; do not boot a competing router or a second local API process. No Core v6 work. The probe checks the combined graph with exact releases (not development branches). Do not require unused Core facilities in the application merely because they are part of the probe; document the final root dependencies in phase 2.

Run from a network-enabled checkout:

```sh
bash tools/check-dependencies.sh
```

The isolated probe uses a disposable Composer project and verifies exact installed versions, actual platform requirements and autoload, including the PDO MySQL driver. CI provisions a fresh, disposable MySQL 8.4 service and connects with an unprivileged test user, verifies the server version, creates a session-local InnoDB temporary table and checks DML rollback. For an optional local connection test, set FONITAS_PROBE_MYSQL_DSN, FONITAS_PROBE_MYSQL_USER and FONITAS_PROBE_MYSQL_PASSWORD to a dedicated disposable MySQL test database only; without a DSN the script explicitly skips the database connection test. It does not initialize STCMS, write application configuration, call Fonitas, install development branches or modify the repository lock file. Local verification: Bash syntax and JSON parse passed; PHP 8.5.6 has the candidate extensions; Composer could not reach Packagist (DNS failure). Remote verification supersedes that local limitation: [CI run #1](https://github.com/gemvc/fonitas-stcms-app-platform/actions/runs/49890422061) completed successfully on PHP 8.4.28 and 8.5.13. Both installed 25 packages using the fresh registry, including all four exact GEMVC/STCMS releases, passed platform checks and autoload under the previous datastore candidate. The original datastore-specific check is superseded by the MySQL decision and does not qualify MySQL. This is compatibility qualification, not an application boot, dependency security audit or production integration test.

The revised [CI run #4](https://github.com/gemvc/fonitas-stcms-app-platform/actions/runs/49891391783) passed on PHP 8.4.28 and 8.5.13 with MySQL 8.4.13. Both installed the exact released packages, passed the PHP platform/autoload checks, connected to the dedicated MySQL database and verified InnoDB DML rollback. The dependency/MySQL gate has passed. Apache and actual application migration/runtime integration remain phase 2 work. Commit an application Composer lock and frontend lock in phase 2.

## 2. Central API compatibility matrix

All listed API paths are relative to the configured HTTPS base ending in `/api/v1`. "Ready" means an existing contract suitable for the specified limited use, not a live-tested integration. "Partial" means an existing contract needs additional trust, isolation or product decisions. "Missing" means no suitable local-account contract was found in the reviewed OpenAPI and implementation.

| Function | Existing contract and authority | MVP status / boundary |
| --- | --- | --- |
| OEM provisioning | Organization admin requests/binds a panel via `/organizations/{orgId}/developer-panels/requests` and `PATCH .../{panelId}/application`; retrieves temporary connection key via `GET .../{panelId}/connection-key`. | Ready for owner-driven setup, subject to controlled integration tests. Never embed owner credentials in the installer. |
| OEM activation and binding | `POST /developer-panels/oem/activate` (configured Origin, connection_key) returns installation_token; `GET /developer-panels/oem/application` (configured Origin, Bearer installation token) returns data.application.public_id/name/slug/status. | Ready. This credential confirms the installation/application binding only; it is not a buyer JWT. Store it server-side. Rebind/revoke/rotation must invalidate access. |
| OEM central Identity realm | `GET /developer-panels/oem/identity-tenant` resolves or provisions an application realm by Origin. | Not used for local identity. Not proof of a user's identity or installation authentication. |
| Public catalogue | `GET /catalog/applications`, `GET /catalog/applications/{listingId}`, `GET /catalog/applications/{applicationId}/screenshots`. Listing UUID differs from application UUID. | Ready for public reads; select only verified bound application UUID and its public licensed offers; paginate with bounds. |
| Checkout | `POST /payments/checkouts`, JSON offer_id, buyer_email, EUR, idempotency_key; licensed offer price is central; STRIPE or FREE response, data.checkout_url may be null. | Ready for narrow guest checkout. Local verified email and bound offer selected server-side; persist a random idempotency key before retry; validate returned app/offer and allowlisted HTTPS checkout destination. Never accept caller amount or a legacy caller-priced offer. |
| Checkout return/status | `GET /payments/checkouts/{checkoutId}` is authenticated; `POST .../confirm` is only for test payment provider. Stripe signed webhooks are central. | Partial. Return URLs in StripePaymentProvider are central configuration, not per-request OEM URLs. No local buyer status endpoint; browser return never proves payment. |
| Purchase recovery | `GET /license/purchases/{licenseId}` with signed expiring URL and current delivery generation; returns clear sale key. | Ready as existing central recovery flow. No account attachment or local entitlement from a recovery read; do not fetch arbitrary signed URLs or log capabilities. |
| Buyer purchase list and attach | `GET /license/me/purchases`, `POST /license/me/purchases/{licenseId}/attach` (exact signed_url). | Partial for this platform: both require the active verified central buyer actor; attach additionally verifies signed URL, app scope and email. No local-account exchange/link API found. |
| Device management | `GET/POST /license/me/purchases/{licenseId}/devices`, `DELETE .../devices/{deviceId}`. | Partial: central buyer authentication, ownership, active sale license and app scope are required. No local-only equivalent. |
| Billing / subscriptions / invoices | `POST /payments/billing-portal-sessions` returns Stripe portal URL for verified central buyer with paid checkout; subscription settlement and invoice history are central. | Partial: existing Stripe gateway resolves customer by email (first match), and paid-checkout scope is not proof of portal isolation. No app-scoped buyer invoice-list contract found. Defer portal button and invoice list until central-account authorization/customer scope is proven. |
| Local customer → central buyer authority | None found for local-account assertion, consent-based account linking, app-scoped delegation or installation token used as buyer. | Missing; do not invent endpoints or infer entitlement from email, checkout or token. |
| App-local support and auth emails | Central Support/Identity SaaS exists but belongs to its own tenants. | Implement locally in phases 3 and 5; do not provision central accounts/tickets or send central auth emails. Central transaction/license mail remains central. |

Key implementation evidence:
- [DeveloperPanelController](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Organization/Presentation/Http/Rest/DeveloperPanel/DeveloperPanelController.php) and [OemDeveloperPanel](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Organization/Application/DeveloperPanel/OemDeveloperPanel.php): activation consumes an expiring app-bound connection key, returns a random installation token; central stores its hash and checks active org, binding and Origin on application retrieval.
- [StartCheckoutHandler](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Payment/Application/StartCheckout/StartCheckoutHandler.php): server pricing for licensed offers; idempotency conflicts checked. OEM Origin restricts checkout only when it resolves to an application; absent/unresolved Origin does not deny the generic public checkout.
- [BuyerPurchasesHandler](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/License/Application/BuyerPurchases/BuyerPurchasesHandler.php), [BuyerDevicesHandler](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/License/Application/BuyerDevices/BuyerDevicesHandler.php), [VerifiedUserQuery](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Identity/Infrastructure/Contract/VerifiedUserQuery.php): actor identity + tenant + active verified primary email; buyer ownership; optional Origin filter. Same local email is insufficient.
- [StripePaymentProvider](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Payment/Infrastructure/Stripe/StripePaymentProvider.php), [CreateBuyerBillingPortalSessionHandler](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Payment/Application/CreateBuyerBillingPortalSession/CreateBuyerBillingPortalSessionHandler.php), [StripeSdkGateway](https://github.com/gemvc/symfony_fonitas/blob/9981a3ce485b12f52ffdb70e3311b9719b163f2a/src/Payment/Infrastructure/Stripe/StripeSdkGateway.php): configured checkout returns; email lookup for portal. Treat portal exposure as blocked until isolation is established.

## 3. Installation and identity trust

```text
Browser -- local cookie + CSRF --> App platform (one HTTPS origin)
                                     |-- local identity / content / support
                                     |-- module ports --> local datastore
                                     |-- Fonitas integration (fixed upstream)
                                                           |
                                                           +-- REST JSON /api/v1
                                                           +-- hosted Stripe checkout (central)
```

- Installation has one configured canonical HTTPS origin and one bound central application UUID. In an owner-authenticated installation command, consume a connection key and persist the returned token outside the web root, then verify binding using the application endpoint. Connection key is not retained. Never trust a browser-supplied Origin, Host, base URL, app UUID, bearer or price.
- Before any central commerce operation, confirm the binding with the installation credential. If revoked, mismatched, unconfigured or unavailable, fail closed for central commerce while local website/account/support can continue. Check app IDs independently even when the central API applies an Origin filter.
- All remote calls are narrow, typed adapters using the released HTTP Client/STCMS raw response API, with explicit server-configured Origin, HTTPS certificate validation, no redirect following and bounded responses. The Symfony contract uses ordinary JSON; do not enable MessageV1 or automatic profile fallback. Never forward a local session to the central service. Redact messages/secrets/capability URLs from logs.
- Keep local customers (local ID, verified local address, local roles) independent of any central account. A future link must be explicitly established using a central-verified, scoped ownership claim, with consent, replay prevention, revocation and controlled testing. Do not select or build such a central protocol yet; retain opaque reference(s) only after verification. No local license issuer.
- The current phase 4 can display public catalogue and start a verified local customer's guest checkout, with a central recovery instruction after payment. Purchase status, attach/list/devices/portal stay disabled unless the actual linking contract is available and tested; never simulate success or treat returned checkout ID as a license. The phase 4 completion criterion still includes verified entitlements.

## 4. STCMS boundaries

STCMS 2.0.0's `Bootstrap::createApplication(?Router)` supports host routes while `MultilingualRouter` supports static multilingual page templates. Use host-owned composition and route handlers, Twig for public content and React/Vite for interaction; no vendor fork or duplicated CMS routing engine. Follow the shipped CLI init in phase 2.

Keep `STCMS_AUTH_ENABLED=false`. Its bridge requires a root JSON token and `/user/profile`; central Symfony login instead sets access/refresh cookies or produces an MFA challenge and uses `/auth/me`. More importantly, local identity must not be outsourced. The built-in `Application::isAuthenticated()` is an upstream JWT flag, not proof of a local account.

Reuse the hardened PHP session and CSRF facilities through `getAuthSession()` and `verifyCsrfToken()`. Own a distinct local session namespace, role checks and idle/absolute expiry: AuthSession's automatic expiry currently runs only when a JWT exists. Rotate identifiers and CSRF at local login/logout, privilege changes and expiration (the STCMS signOut/reset discards account-scoped state). Do not put a synthetic JWT, local password or sensitive state into Twig. Recheck account/role state server-side; invalidate sessions after reset/revocation. Use host-only cookie settings and a locked session store; do not cache authenticated HTML.

Keep protected templates outside the file-based public `pages/` hierarchy, render them only after explicit authorization in project routes. Reject unsupported methods for custom mutation/health routes and test direct and alternate-language template access. STCMS Request exposes form data, not a general JSON parser; use explicitly validated, bounded JSON handling in host routes if needed. No generic browser-driven gateway.

## 5. Approved local persistence, deployment and module composition

Use Apache HTTP Server 2.4 and MySQL for the self-hosted MVP. Support MySQL 8.4 LTS first using PDO MySQL, InnoDB, utf8mb4, prepared statements with native parameter binding, and one independently provisioned application database per installation. The app owns its data. Do not copy the central 19-database topology. Do not install SQLite or implement a fallback. Keep database credentials in server configuration outside the web root; use separate least-privilege runtime and migration DB accounts, and never expose the database to the public internet. Require TLS for a remote database.

Apache serves only public/ as its DocumentRoot (see [Apache core directives](https://httpd.apache.org/docs/2.4/en/mod/core.html)). Configure the application front controller via the virtual host and mod_rewrite, disable directory indexing and prohibit unintended access to dotfiles and executable uploads. Keep uploads, templates, session data, configuration, logs and vendor/ outside the web root. HTTPS is required in production. A documented Apache/PHP deployment (including the selected PHP SAPI) and an actual HTTP smoke test are explicit phase 2 deliverables; a PHP CLI-only dev server does not qualify the deployment. No additional web server or PHP process architecture is mandated by this decision.

Use one application composition root and module-specific namespaces under `src/`: Installation, Website, Identity, CustomerDashboard, FonitasIntegration, Administration, Support, Mail. Each owns its use cases, records and persistence adapters. Modules communicate through explicit interfaces and stable IDs; no queries into another module's internal tables. Keep shared code limited to genuinely cross-cutting facilities. No network calls between local modules.

Use ordered, immutable versioned MySQL migrations with a journal and exclusive installer/update lock; apply only during owner-controlled install/upgrade, never implicitly on a public request. MySQL DDL may implicitly commit ([MySQL reference](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)); use transactional DML where safe, per-migration resumable/recoverable DDL and verified backups before upgrades rather than promising multi-statement DDL rollback. Fail safely on unsupported schema versions or incomplete migrations. No default admin password, no web-accessible unguarded installer. Owner setup via CLI first. Document consistent MySQL database backup and restore, configuration/uploads, restore verification and upgrade recovery procedures. Separate runtime data from replaceable code and built assets. The owner chooses local mail provider and credentials; define a local mail port, test transport and SMTP/provider adapter in phase 3, not central Resend auth calls.

## 6. Next implementation slice and acceptance

1. Owner approved Apache and MySQL, superseding the initial database candidate. Revised MySQL preflight passed using PHP 8.4 and 8.5.
2. Open a focused phase 2 PR: Composer lock + released STCMS CLI scaffold, PSR-4 app namespaces, explicit config and service registration (JSON), Twig theme and language pages, React/Vite build with lock, Apache virtual host and protected public document root, MySQL connection/configuration and installation-state check and `/health/live`, `/health/ready` with no internal secrets. No purchase/identity shortcut.
3. CI: clean dependency install and platform check, PHP lint and static analysis, actual Apache/PHP HTTP smoke tests against a disposable MySQL 8.4 instance for liveness/readiness, root/default-language redirect and two language pages, 404/405, assets, private-path denial, disabled `/_stcms` bridge, no access to private templates, safe configuration and no real network in tests.
4. Phase 3: local identity/mail with verification/reset one-time tokens, rate limits, secure sessions and negative authorization/CSRF tests.
5. Phase 4: controlled Symfony checkout/binding test fixtures, reject wrong app/revoked credential/unknown offer, idempotent retry, no grants on return; design and approve the missing central buyer contract only once the customer flow demonstrates the concrete need.
6. App administration/support and hardening follow the original roadmap. Infrasible remains a proposed pilot, not selected or deployed.

Open acceptance: Apache/PHP scaffold and installer verification, mail provider selection, central buyer delegation design and scoped billing behavior, first pilot confirmation. This PR records findings and a dependency gate, not a claim that the MVP or phase 2 is runnable.
