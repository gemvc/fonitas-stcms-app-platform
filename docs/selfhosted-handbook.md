# Fonitas Selfhosted — system handbook

**Implementation baseline — 19 December 2026**

This handbook explains the installable platform, central Fonitas integration, developer workflow and operating model. It is the entry point for developers, deployment operators and maintainers. It describes the merged implementation and identifies the remaining pilot work.

## Read in this order

| Guide | Purpose |
| --- | --- |
| [System handbook](selfhosted-handbook.md) | Architecture, roles, data ownership, license and commerce lifecycles, current scope |
| [Fonitas backend integration](selfhosted-backend-api.md) | Exact REST routes, authentication, request/response fields, error and retry behavior |
| [Installation and release operator guide](selfhosted-installation-guide.md) | From central registration to the signed release, DNS, installer, MySQL, Apache, SMTP and verification |
| [Development and operations](selfhosted-development-operations.md) | Repository layout, extension points, local development, tests, recovery, troubleshooting and pilot acceptance |

Implementation details and historical decisions are maintained in [architecture](architecture.md), [foundation review](foundation-review.md), [local identity](local-identity.md), [commerce integration](commerce-integration.md), [local runtime licensing](selfhosted-runtime-license.md), [release format](signed-release-package.md), [browser installer](browser-installer.md), [release distribution](release-distribution.md) and [scaffold installation](scaffold-installation.md). The executable code and the central OpenAPI contract govern exact behavior. The central backend production runbooks govern the deployed backend. A merged change or successful synthetic CI does not establish that a specific production endpoint, payment provider or deployment is live.

### Verified source baseline

| Repository | Reviewed implementation |
| --- | --- |
| [Local STCMS platform](https://github.com/gemvc/fonitas-stcms-app-platform) | [main after PR #19](https://github.com/gemvc/fonitas-stcms-app-platform/tree/59f7ffba7fae0c046d0287ffddcc8aca0c82070f) — SH-06A/B1–B4, hosted-release readiness probe, HTTPS Apache installer qualification, authorized host compatibility check, local identity and buyer commerce through 4B2B1 |
| [Central Symfony backend](https://github.com/gemvc/symfony_fonitas) | [SH-04 merge](https://github.com/gemvc/symfony_fonitas/tree/c447abe3f8ea68f09d55b2ba617c454ee52c70cd) and reviewed OpenAPI — installation entitlement, agreement, order and runtime enrollment |
| [Hosted Developer Panel](https://github.com/gemvc/Fonitas-developer-panel) | [SH-05 merge](https://github.com/gemvc/Fonitas-developer-panel/tree/9d46ea26e32963133cd81b4063378110dbe6ec99) — standalone subscription management at /selfhosted |
| [STCMS](https://github.com/gemvc/stcms/tree/2.0.0) | 2.0.0, Twig and multilingual frontend foundation |
| [GEMVC HTTP Client](https://github.com/gemvc/http-client/tree/1.3.0) and [Message Engine](https://github.com/gemvc/message-engine/tree/1.3.0) | Released 1.3.0 dependencies |

The main-branch CI workflows on the reviewed local platform commit succeeded on PHP 8.4 and 8.5. Actual release signing with a production key, hosted distribution and a live installation have yet to be verified.

## 1. What the system provides

Fonitas Selfhosted is an installable modular PHP application platform for web, desktop and mobile application developers who want to sell and license their applications under their own brand (OEM) with Fonitas infrastructure behind the scenes. Built on GEMVC/STCMS, it provides their branded multilingual website and a local customer dashboard. The application owner controls the host, local database, customer identity and authentication mail. Fonitas provides centrally managed installation subscriptions (including the €99/year plan), domain-bound runtime authorization, marketplace and authoritative sales, payment processing and customer application entitlements.

A developer can purchase or activate an installation before an application is registered. Website content and local accounts become available once the installation runtime is authorized and locally ready. The owner may subsequently bind an approved application through a separate OEM connection to expose the central application catalogue and purchase information. This separation is important for deployments that need a website before they offer an application. Additional owner-facing modules (support/ticketing, gallery, help/docs, theme customization and administration views) are planned on top of this foundation.

This split reflects the platform's core [strategic principles](architecture.md#strategic-principles): generating recurring monthly/annual subscription revenue from developers, keeping central Fonitas backend load and storage minimal, shifting end-customer data-holding legal responsibility to the self-hosted developer, while ensuring central Fonitas retains authoritative control over all critical chokepoints (runtime licensing and suspension, payment settlement, application license issuance/validity, OEM binding and signed release trust).

The main roles are:

| Role | Responsibility |
| --- | --- |
| Fonitas SUPER_ADMIN | Publish reviewed versioned platform agreement, operate the central services and release process |
| Verified organization administrator (ORG_ADMIN, active developer profile) | Reserve an origin, accept the agreement, start an eligible trial or create a paid order, issue/rotate enrollment and manage suspension |
| Local deployment operator | Host setup, protect keys and secrets, configure Apache, database, SMTP, release trust, backups and recovery |
| Local owner | Verified local customer promoted through the protected server CLI. Owner dashboard and management UI remain future work |
| Local customer | Register and authenticate directly on the installed website; browse bound offers, buy centrally and attach their own signed purchase link |
| Central marketplace buyer | Identity/purchase within Fonitas; separately authorized central entitlements and invoices |

## 2. Architecture and data boundaries

```mermaid
flowchart TD
    Admin["Developer / ORG_ADMIN"] --> Panel["Hosted Developer Panel"]
    Panel --> Central["Fonitas Symfony API"]
    Operator["Deployment operator"] --> Release["Signed release host"]
    Release --> Site["STCMS installation"]
    Customer["Local customer"] --> Site
    Site --> LocalDB[("Local MySQL")]
    Site --> SMTP["Owner SMTP"]
    Site --> Central
    Central --> CentralDB[("19 central PostgreSQL domain DBs")]
    Central --> Provider["Payment providers"]
```

The deployed app is one modular monolith, with a PHP front controller under Apache, Twig pages and compiled Vite/React assets. There is one MySQL 8.4 LTS database per installation. PHP 8.4 and 8.5 are supported and qualified in CI. Composer is used during development/release construction. Node and Composer are not required on the installation host for a built package.

The central system is a separate Symfony modular monolith. Its documented production topology uses Cloudflare, Traefik, FrankenPHP/Symfony, Redis and external PostgreSQL 18 with 19 domain databases. Refer to the [central production runbook](https://github.com/gemvc/symfony_fonitas/blob/main/docs/02-production-operations.md) for the actual deployment configuration. Local software does not access central PostgreSQL or Redis directly. Every integration uses bounded REST contracts over HTTPS; the central business rules are owned by their domains and are not replicated into the local database.

| Data / authority | Owner and location |
| --- | --- |
| Developer identity, organization, application approval, registered origins | Central Identity, Organization, Application |
| Platform plan and authoritative validity | Central Commercial, an installation-scoped entitlement |
| Agreement text and immutable acceptance evidence | Central Contract |
| Platform order, verified settlement and fulfillment | Central Payment and Commercial |
| Domain ownership, runtime credential digest, suspension, signing | Central License |
| Marketplace and application offer prices, purchases, billing and application license authority | Central Gallery, Payment, License |
| Release ZIP, detached signature and manifest | Separately trusted release publisher; immutable HTTPS distribution |
| Local account email, password hash, roles, sessions, auth token digest, email jobs | Local MySQL/PHP sessions; no central account creation |
| Local website pages, Twig, assets, configuration | Local installation filesystem |
| Runtime credential and signed certificate | Private local filesystem; central stores credential digest |
| OEM application binding | Separate private local token; exact central application/origin scope |
| Local checkout retry journal, scoped buyer grant references | Local MySQL; central data remains authoritative |
| SMTP credentials and authentication email delivery | Local owner / SMTP provider |

Support/ticket lifecycle, page management, administration views and subscription mutations are planned modules. The current public website uses file-based templates and the local owner view is an authorization verification page. Avoid describing these planned modules as already implemented.

## 3. Three independent authorization layers

| Layer | What it authorizes | Credential / evidence |
| --- | --- | --- |
| Selfhosted runtime | Operation of this installation | One-time enrollment key, DNS proof, separate runtime bearer and signed installation certificate |
| OEM application binding | Application-scoped catalogue and installation-authorized requests | Separate one-time OEM connection key and installation bearer tied to application/origin |
| Buyer purchase access | One verified local buyer's access to one purchased application license and its exact billing references | Verified local session plus signed purchase link and per-purchase grant; scoped installation bearer also required |

An organization subscription is independent of its application sales. A runtime certificate cannot authorize buyer requests. A valid OEM token cannot authorize normal runtime operation or all purchases. A local account is not a trusted central buyer solely because its email matches. Customer purchase, platform subscription, application licensing and legacy hosted-panel roles must remain separate.

There is also a fourth, setup-specific operational boundary for installation. The generated installer contains the digest of a random setup authorization token. The authorized operator enters the raw token separately in a same-origin HTTPS POST. It is used only for the private bootstrap transaction and becomes unusable for repeating activation after completion. It is distinct from the central enrollment key, does not prove DNS ownership, and does not provide any commercial access.

## 4. Platform subscription and enrollment lifecycle

The current server plan catalogue returns the following integer values in EUR minor units.

| Plan code | Amount | Period |
| --- | ---: | --- |
| TRIAL | 0 | 14 days |
| MONTHLY | 1200 (€12) | One UTC calendar month after verified settlement |
| YEARLY | 9900 (€99) | One UTC calendar year after verified settlement |

These are code-defined amounts. Final legal terms, tax display and provider rollout remain separate launch decisions. The developer panel reads the exact central quote and does not supply a price. The trial starts on the successful explicit trial command, once per installation, never after paid activation; merely creating a reservation or accepting the agreement does not start it. Stronger cross-organization trial-abuse policy remains launch work.

```mermaid
flowchart TD
    R["Reserve HTTPS origin"] --> A["Read and accept exact agreement"]
    A --> T["Start trial"]
    A --> P["Create pending paid order"]
    P --> V["Authoritative verified settlement"]
    T --> E["Commercial entitlement"]
    V --> E
    E --> K["Issue one-time enrollment"]
    K --> D["Publish DNS TXT proof"]
    D --> S["Enroll installation"]
    S --> C["Signed runtime certificate"]
    C --> F["Refresh periodically"]
```

1. The developer reserves a canonical HTTPS origin such as `https://app.example.com` under their organization. Pending reservation is idempotent and does not confer domain ownership. The reservation record itself remains PENDING; entitlement and runtime license each have their own authoritative status.
2. The developer reads the exact current agreement and selected plan quote, accepts affirmatively and types their signature name. The central server records immutable electronic acceptance evidence. It does not claim a qualified cryptographic signature. No default legal document is seeded.
3. For an eligible trial, a valid receipt starts the 14-day term. For a paid plan an order stores the receipt/version, authoritative amount, period and method; pending orders do not grant rights. The requested methods BANK, CRYPTO and PAYPAL are recorded but `payment_available: false`; actual verified provider adapters are not connected in SH-03. Do not mark an order as paid through the UI or fabricate a payment reference.
4. Only a trusted, authenticated provider verification may create the internal verified settlement fact. It checks subject, method, amount, currency and unique provider transaction. Payment commits verified PAID before idempotent Commercial fulfillment. A failed fulfillment is retryable without duplicating paid time.
5. The eligible organization admin issues a one-time enrollment key and a random DNS TXT challenge. Both expire in one hour. Follow the returned DNS name/value exactly. Central resolves the record and claims the exact registered origin only at successful proof. DNS proves hostname control and does not prove a specific web service/port. Automated HTTPS challenge and transfer policy remain open.
6. The operator installs through the signed installer. The app persists a random 256-bit runtime secret before consuming the key. It sends enrollment key, exact origin and runtime secret to central. Only the digest of the durable credential is stored centrally.
7. Central returns a distinct Ed25519 JWT certificate. The local runtime checks the signed claims and refreshes periodically. Trial/paid expiry and administrator suspension are independent conditions.

Commercial status is PENDING, TRIAL, ACTIVE or EXPIRED. License metadata separately tracks verified domain, active credential, generation and suspended flag. Lifting a suspension does not extend commercial validity. A certificate cannot be issued while either the entitlement or license prerequisites fail. Paid renewal uses a new verified order and extends once from the later of current valid-until or central settlement time, with calendar end-of-month clamping. Automatic recurring payment and provider refund/chargeback policies are not implemented for the platform subscription.

## 5. Runtime authorization and safety

The certificate is signed by the central Ed25519 license signer, with audience `fonitas-selfhosted-runtime` and purpose `SELFHOSTED_PLATFORM`. The client checks issuer, exact origin, installation/organization/license subject, generation, signed timestamps and key ID. The client obtains matching public JWKS over verified TLS from the central issuer, never accepts unsigned companion claims, and caches the verified signature key for offline validation.

The absolute cutoff is

```text
offline_grace_until = exp = min(iat + 86,400 seconds, valid_until)
refresh_after = min(iat + 3,600 seconds, exp)
```

The runtime checks at operation entry and attempts refresh when required. Transient transport failures and 429/5xx may use an existing verified certificate before the cutoff. Definitive authentication/authorization denial, invalid certificate, TLS trust error, corrupted/missing state or backwards clock fail closed. Denial persists across restart and cannot become an offline grace period. A successful authenticated signed refresh after valid renewal or suspension removal restores runtime access. A disconnected host cannot receive immediate revocation before the signed cutoff. Already-running jobs cannot be recalled remotely.

The gate covers dynamic HTTP, readiness, local email workers, CLI migration, owner promotion and OEM binding. Public liveness remains available. Static assets have no credential material and are not an application action. No failure path deletes local data. A fully privileged host owner can change local code or restore old state/clock; do not claim remote tamper-proof DRM.

## 6. Customer and commerce lifecycle

The local email-first registration flow confirms ownership of an email before selecting an Argon2id password. STCMS handles secure PHP session and CSRF facilities; the application owns account identity and authorization. A CLI mail worker sends verification/reset links via local SMTPS. Local email verification expires after 24 hours, reset after 30 minutes. Session idle/absolute windows are 30 minutes/12 hours and role/password changes revoke older local sessions.

After the optional application binding:

1. The local shop verifies the exact central application/origin and fetches only its published eligible licensed offers.
2. A verified local customer selects the offer. Server validates the latest catalogue, controls price inputs and creates a stable idempotency key before asking the central guest checkout to start.
3. Central returns a checked Stripe Checkout link or free/trial reference. A pending acceptance is not payment confirmation. Central handles authoritative settlement and application license fulfillment.
4. The local checkout journal can query an existing checkout using the original secret idempotency key. It never creates a replacement session or settles money. An old Stripe link may have expired.
5. The customer attaches the signed purchase link delivered by Fonitas. The local server creates and retains a per-purchase grant token scoped to account, application and license. A pending attach is not proof; live central verification controls the displayed validity.
6. Read-only billing, exact paid invoice link and live subscription status use that same scoped capability; no customer-wide Stripe portal is exposed. Grant lifetime is 90 days and reattachment requires a fresh signed purchase link when expired/revoked.

This marketplace purchase flow uses central Stripe/FREE contracts separate from the pending Selfhosted platform payment methods. The central Stripe sandbox workflow exists; live payment readiness is not established by synthetic CI. License validity is not derived by the app from invoice, payment or subscription display.

## 7. Deployment and release overview

```mermaid
flowchart TD
    CI["Successful main CI"] --> B["Unsigned build"]
    B --> Sign["Protected release signing"]
    Sign --> Host["Immutable HTTPS release files"]
    Host --> Download["Standalone install.php"]
    Download --> Stage["Verified private staging"]
    Stage --> Enroll["Central enrollment"]
    Enroll --> DB["MySQL reservation and migrations"]
    DB --> Ready["Local readiness checks"]
    Ready --> Apache["Operator Apache public-root cutover"]
```

Release trust is independent of runtime certificate trust. The built payload contains pinned Composer dependencies and compiled web assets. The release manifest binds version, source commit, byte length and SHA-256; a separately trusted Ed25519 key signs its exact bytes. Before generating installers, operators can run `tools/check-release-host.php` to verify direct HTTPS 200 delivery, TLS trust, signature, digest and safe extraction against the published release host. The browser bootstrap pins the same version/commit, public release key, HTTPS release base and registered site origin at generation time, and includes an optional authorized **Check host requirements** action to validate PHP and private filesystem prerequisites before consuming an enrollment key. The release downloader rejects redirects, altered/untrusted bundles and unsafe ZIP entries. Extraction is private and cannot overwrite a live installation.

The second browser form validates separate non-root database accounts and SMTP configuration, writes private runtime configuration, enrolls or recovers the license, reserves a new DB and runs immutable migrations only after a valid license. A private activation record ties retries to the same stage, database server UUID/name and configuration. Completion is marked once and closes setup. The trusted hosting operator must then configure the HTTPS Apache DocumentRoot to the installed project's public/ directory, remove access to the old bootstrap and verify readiness. The installer cannot change arbitrary shared-host Apache configuration safely.

## 8. Scope and release readiness

| Work | Status at baseline |
| --- | --- |
| SH-01–SH-04 central catalogue, reservation, agreement, trial/order, verified-settlement core, domain/license | Merged; actual payment providers for platform orders pending |
| SH-05 Developer Panel | Merged installation-first subscription management; no integrated installer download yet |
| SH-06A runtime gate and recovery | Merged, synthetic HTTPS and local tests |
| SH-06B1–B3 package, browser staging, authorized host compatibility check, enrollment transaction, MySQL setup | Merged, PHP 8.4/8.5 CI, real disposable MySQL 8.4, synthetic authority, end-to-end HTTPS Apache staging/activation/cutover/runtime recovery qualification |
| SH-06B4 release preparation workflow and hosted-release readiness probe | Merged, unsigned/sign/verify and `tools/check-release-host.php` tested with ephemeral keys; actual protected signing run pending |
| Signed bundle hosting and operator pilot | Pending approved HTTPS location, release environment, signing key and real deployment |
| SH-07 platform payment adapters and pilot acceptance | Pending |
| Owner administration, branding/logo, custom CMS pages, image gallery, Help/Docs center, support ticketing, support staff & analytics, public contact form | Implemented under `src/Administration`, `src/Cms`, `src/Gallery`, `src/Help`, `src/Support`, `src/Contact` (migrations `008`–`020`) |
| Fully automated install distribution, update/rollback, subscription mutations, expired-session replacement | Pending implementation or production qualification |

See the installation and operations guides for practical instructions and the acceptance gate. Never infer actual deployment or real payments from a merged PR.

