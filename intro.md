# Fonitas Ecosystem — Intro for Humans and AI

> **Give this file to any person or AI first.** After reading it, the reader should understand what Fonitas is, which of the three repositories does what, who uses which product, how they talk to each other, and where to look next.
>
> This file is kept **identically** at the root of all three repositories:
>
> - `symfony_fonitas/intro.md`
> - `Fonitas-developer-panel/intro.md`
> - `fonitas-stcms-app-platform/intro.md`
>
> For the short, non-negotiable product/auth/ownership rules, also read `ECOSYSTEM_ARCHITECTURE.md` in the same repository root. When this intro and executable code disagree, **code and live OpenAPI win**.
>
> Paths below are written as `repository/path` so this file stays valid no matter which of the three repos you opened.

---

## 1. What Fonitas is

Fonitas is an **application publishing company**. Developers concentrate on building software. Fonitas supplies the business backbone around that software: company identity, application intake, contracts, QA, store publishing, sales, licenses, revenue, settlement, and optional customer-facing operations.

The product promise is:

> Developers build the app. Fonitas gives them a full panel for the business: sales, licenses, publishing, and support.

Fonitas is **two products on one API**:

| Product | What it does |
| --- | --- |
| **Publishing OS** | Application → contract → QA → store publish → gallery/web sales → revenue → settlement |
| **Platform SaaS** | Independently subscribable **Identity**, **Support**, and **Help**. Publishing an app does **not** turn these on automatically |

A third, installable product sits on the developer’s own hosting: the **Business Portal** (`fonitas-stcms-app-platform`). That is the white-label website, shop, customer portal, support desk, help center, and marketing site for the developer’s apps.

---

## 2. The three repositories

These three codebases are the whole current ecosystem. They are separate git repositories and separate deployments.

| Repository | Product name | What it is | Who uses it | Production host |
| --- | --- | --- | --- | --- |
| **`symfony_fonitas`** | Fonitas Backend API | Central REST API, commerce, licensing, SSO, and business rules | Every frontend and every deployed Business Portal | `https://api.fonitas.com/api/v1` |
| **`Fonitas-developer-panel`** | Fonitas Developer Panel | Hosted control plane for organization owners/admins | `ORG_ADMIN` (company owners) | `https://developerpannel.fonitas.com` |
| **`fonitas-stcms-app-platform`** | Business Portal | OEM package installed on the developer’s own domain | Local end-customers **and** invited portal staff | Developer’s HTTPS origin, e.g. `https://app.example.com` |

```text
                    ┌─────────────────────────────────────┐
                    │  Developer Panel                    │
                    │  developerpannel.fonitas.com        │
                    │  (org owner / admin control plane)  │
                    └─────────────────┬───────────────────┘
                                      │ cookie JWT + CSRF
                                      ▼
┌──────────────┐    ┌─────────────────────────────────────┐    ┌──────────────────────────┐
│ Staff /      │    │  Fonitas Backend API                │    │ Business Portal          │
│ other UIs    │───►│  api.fonitas.com/api/v1             │◄───│ developer’s own domain   │
│ (separate)   │    │  Symfony 8.1 / PostgreSQL / Redis   │    │ PHP + GEMVC + STCMS      │
└──────────────┘    └─────────────────────────────────────┘    └──────────────────────────┘
                                      ▲
                                      │ runtime license, SSO assertions,
                                      │ OEM binding, Stripe checkout, licenses
```

**Naming note:** the production Developer Panel hostname is spelled `developerpannel.fonitas.com` (double **n** in `pannel`). Keep that spelling in URLs.

**Stack note:** `Fonitas-developer-panel` is a **React 19 + TypeScript + Vite 6** single-page app. It is not Next.js. Older backend handbook text sometimes mentions Next.js as a generic frontend option; this repository is Vite.

---

## 3. Who does what

| Actor | Signs in at | Can do | Must not do |
| --- | --- | --- | --- |
| **Organization owner / admin (`ORG_ADMIN`)** | Developer Panel (`developerpannel.fonitas.com`) | Company profile, applications, releases, gallery offers, licenses, Business Portal domains/subscriptions, **Portal Staff & Roles** | Approve/reject applications, publish to stores, or operate the Business Portal’s CMS/support desks from the Developer Panel |
| **Invited portal staff (`ORG_MEMBER` + `PANEL_*` roles)** | Business Portal on the developer’s domain (`/{lang}/admin/fonitas`) via Fonitas SSO | Assigned desks: `PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT` | Use the Fonitas Developer Panel as their workplace |
| **Local end-customer / buyer** | Business Portal public site and local account | Browse, buy, hold licenses, open support tickets, read help | Access Fonitas staff SSO or the Developer Panel |
| **Fonitas staff** | Separate staff tools (not these three repos) | Review, contract activation, QA approval, store publish, finance facts | Be impersonated by publisher or portal UIs |

**Critical invitation rule:** invited staff accept an organization invitation to work **inside the developer’s Business Portal**, not inside `developerpannel.fonitas.com`.

---

## 4. How the three parts connect

### 4.1 Central API is the authority

`symfony_fonitas` is the only source of truth for:

- Fonitas user identity, MFA, OAuth, JWT sessions
- Organizations, members, invitations, developer profiles
- Application intake, versions, artifacts, contracts, QA, publishing
- Gallery offers, Stripe checkout, licenses, finance, settlement
- Business Portal runtime licenses and enrollment
- Portal staff roles and Ed25519 SSO assertions

Frontends and Business Portals **call** this API. They do not re-implement those rules.

### 4.2 Developer Panel is the owner control plane

The Developer Panel is a browser UI over the same API. It stores **no business database**. All data comes from `https://api.fonitas.com/api/v1`.

Typical owner flow:

```text
Register / verify email / login (MFA, Google, Apple)
  → create organization + developer profile
  → register application (DRAFT → submit)
  → (Fonitas staff review)
  → contract → sign
  → submit version for QA (staff approves)
  → publishing request (staff publishes)
  → activate gallery / sales-matrix offer
  → issue and manage licenses
  → reserve Business Portal domain, trial/subscription, enrollment key
  → invite portal staff and assign PANEL_* roles
```

Current Developer Panel screens (hosted):

- Auth: login, email verification, cookie session, CSRF, refresh, logout
- Home, applications list, application hub
- Company, personal profile
- Business Portal (`/selfhosted`), local trial, platform guide
- Portal staff (`/panel-staff`)
- Per-application: settings, releases, gallery, licenses, license integration, custom domains, public preview
- Contracts, QA (read/submit; no approve), publishing (request/checklist; no store Publish)

The panel also has a **legacy OEM self-hosted build** (`npm run build:self-hosted`) used for older custom-domain pairing. The current installable business product is the **Business Portal**, not that legacy ZIP.

### 4.3 Business Portal is the developer’s public business site

`fonitas-stcms-app-platform` is installed on the developer’s hosting (cPanel/Apache, VPS + Docker, or local Docker trial). It provides:

- Multilingual public website and CMS
- Theme Studio (layout, color palette, font palette)
- My Apps: local app pages, versions, and installer hosting on the developer’s own server
- Role-filtered admin overview after staff login
- `/shop` storefront (prices come from Fonitas, never from the browser)
- Local customer accounts (email-first, Argon2id)
- Customer portal: purchases, licenses, billing views
- Support desk, contact inbox, help/FAQ
- Gallery and email marketing
- Developer Bridge: after Fonitas SSO, staff can operate central publishing/finance/growth desks from the portal admin

One installation can bind **multiple approved applications** of the same organization.

### 4.4 Four independent locks on a Business Portal

A running Business Portal is gated by four separate credentials. Mixing them is a bug.

| Lock | What it authorizes | Evidence |
| --- | --- | --- |
| **Runtime license** | The installation itself may run | Enrollment key + DNS proof → runtime bearer + Ed25519 certificate (`fonitas/web-license` v1.0.0). Max 24h offline grace |
| **Portal staff SSO / RBAC** | Organization staff may open admin desks | Fonitas login (+ MFA) → Ed25519 `fonitas-panel-auth+jwt`. 5-minute online recheck, 24h offline grace |
| **OEM application binding** | This origin may sell a specific app | One-time `fpk_` key → per-app `fpi_` bearer tied to `(application_id, origin)` |
| **Buyer purchase access** | One local buyer may see live license/billing | Local session + signed purchase link → 90-day `fpg_` grant |

End-customer login is **local** to the Business Portal. Staff login is **central Fonitas SSO**. Those two identity systems stay separate.

---

## 5. Data ownership

| Data | Lives in | Owner |
| --- | --- | --- |
| Fonitas accounts, orgs, staff roles, app approval, registered portal origins | `symfony_fonitas` (19 PostgreSQL databases) | Fonitas |
| Contracts, QA, publishing, gallery offers, Stripe payments, app licenses, finance, settlement | `symfony_fonitas` | Fonitas |
| Business Portal subscription and runtime certificates | `symfony_fonitas` | Fonitas |
| Local customer accounts, passwords, sessions | Business Portal local DB | The developer / company |
| CMS, tickets, contact messages, help, gallery media, marketing lists, SMTP | Business Portal local DB + local SMTP | The developer / company |
| Developer Panel UI state | Browser only | No server DB in that repo |

**Rule:** end-customer personal data stays on the developer’s host. Central Fonitas keeps organization identity, staff auth, commerce, and license entitlements.

**Privacy split:** organization member lists may show `email` and `display_name`. Personal KYC (`/api/v1/auth/personal-profile`: address, identity documents, bank details) stays private to the individual Fonitas user.

---

## 6. Authentication cheat sheet

### Browser sessions (Developer Panel and other Fonitas frontends)

- Access + refresh JWTs live in **HttpOnly, Secure, SameSite cookies**
- Never store JWTs in `localStorage` or `sessionStorage`
- Call `GET /api/v1/auth/csrf`, keep the token in memory, send `X-CSRF-Token` on mutations
- Use `credentials: 'include'`
- On `401`, call `POST /api/v1/auth/refresh` once (refresh tokens rotate)

### Machine / portal server calls

- `Authorization: Bearer …`
- Business Portal talks to the API **server-side**. Central credentials never go into public HTML/JS

### API envelope

- Success: `{ "data": ..., "meta": {} }`
- Error: `{ "error": { "code", "message", "details" }, "request_id" }`
- Show `message` to users; keep `request_id` for support
- Timestamps are UTC. Money is decimal strings or minor-unit integers, never floats
- Public IDs are UUIDs/ULIDs

### Tenant

- Developer Panel sign-in tenant is `fonitas` unless a doc says otherwise
- Email uniqueness is `(tenant_id, email)`, never global
- Identity / Support / Help are tenant-scoped

Live contract: `GET https://api.fonitas.com/api/v1/openapi.yaml`  
Repo contract: `symfony_fonitas/contracts/openapi/fonitas-v1.yaml`

---

## 7. Repository 1 — `symfony_fonitas`

**Role:** Fonitas’s own business backend.

| Item | Value |
| --- | --- |
| Stack | Symfony Skeleton **8.1**, PHP **8.4+**, FrankenPHP worker mode |
| API | REST JSON `/api/v1` only. No GraphQL, gRPC, Twig, or HTML UI |
| Data | One PostgreSQL **18** server, **19 domain databases** (`config/doctrine_domains.php`) |
| Cache / limits | Redis 7.4 |
| Files | Amazon S3 (`S3FileStore`) in production |
| Payments / mail | Stripe, Resend |
| Version | `VERSION` (currently `0.5.2`) |
| Local | `docker compose up --build` → `http://localhost:8080` |

**19 domains** (one DB + `migrations/<domain>/` each):

Identity, Organization, Application, Contract, Publishing, QA, Commercial, Legal, Marketing, Investment, Gallery, Influencer, Payment, License, Support, Help, Notification, Finance, Settlement.

**Hard backend rules:**

- Never change existing `/api/v1/...` paths, methods, or contracts without explicit approval
- Never query another domain’s database or share ORM entities across domains
- Cross-domain work goes through application ports or Messenger
- Current production Messenger is synchronous (`sync://`)
- Module layout: `Presentation` → `Application` → `Domain` → `Infrastructure`
- Quality: PHPStan level 9, PHPUnit ≥ 85% line coverage, TDD for domain work

**Start here after this intro:**

1. `symfony_fonitas/docs/README.md`
2. `symfony_fonitas/docs/01-architecture.md`
3. `symfony_fonitas/docs/00-roadmap.md`
4. `symfony_fonitas/contracts/openapi/fonitas-v1.yaml`
5. Domain docs under `symfony_fonitas/docs/domains/`

---

## 8. Repository 2 — `Fonitas-developer-panel`

**Role:** hosted UI where a software company registers and runs its Fonitas publishing business.

| Item | Value |
| --- | --- |
| Stack | React 19, TypeScript, Vite 6, React Router 7, TanStack Query, Tailwind CSS 4 |
| Production | `https://developerpannel.fonitas.com` |
| API | `VITE_API_BASE_URL` → `https://api.fonitas.com/api/v1` |
| Version | `VERSION` / `package.json` (currently `0.5.0`) |
| Local | `npm ci && npm run dev` |
| Quality | `npm run lint`, `npm run typecheck`, `npm run build` |

**This repo is not:**

- the public marketing site (`www.fonitas.com`)
- the Fonitas staff console
- the partner console
- the Business Portal CMS / shop / local support desk

**Hard frontend rules:**

- Do not invent API paths or fields. If it is missing from OpenAPI / phase docs, stop and ask
- No Approve / Reject / store Publish buttons — Fonitas staff owns those
- No bank payout UI — payout execution is not in the API yet
- Do not duplicate Business Portal operational desks here
- `VITE_*` values are public in the browser bundle
- Work on a feature branch; do not merge or deploy without authorization

**Start here after this intro:**

1. `Fonitas-developer-panel/README.md`
2. `Fonitas-developer-panel/ECOSYSTEM_ARCHITECTURE.md`
3. `Fonitas-developer-panel/docs/backend-docs/frontend/what-fonitas-provides.md`
4. `Fonitas-developer-panel/docs/backend-docs/frontend/FRONTEND_APPLICATION_HANDBOOK.md`
5. `Fonitas-developer-panel/docs/selfhosted-platform.md`
6. `Fonitas-developer-panel/docs/publisher-licensing.md`

---

## 9. Repository 3 — `fonitas-stcms-app-platform`

**Role:** installable OEM **Business Portal** for the developer’s own domain.

| Item | Value |
| --- | --- |
| Stack | PHP **8.4+**, GEMVC, STCMS 2.0, Twig, Vite-built assets |
| License SDK | `fonitas/web-license` v1.0.0 |
| Database | SQLite, MySQL 8.4, MariaDB, or PostgreSQL (`DB_DRIVER`) |
| Mail | Local SMTP via `bin/mail-worker.php` |
| Hosting | cPanel/Apache, VPS Docker + Caddy, or local Docker trial |
| Version | `VERSION` (currently `0.6.3`) |
| Local trial | `docker compose up -d --build web` then installer profile → `http://localhost:8080/` |

**User-facing name:** **Business Portal**. Internal API/docs may still say “selfhosted”; keep those route names stable.

**Business Portal pricing (per registered HTTPS domain):**

- 14-day free trial
- then **€12 / month** or **€99 / year**
- each domain has its own `installation_id`, runtime license, and enrollment token

**Portal staff roles:**

| Role | Desks |
| --- | --- |
| `PANEL_ADMIN` | Full portal admin, including central app/finance/growth bridges |
| `PANEL_CONTENT` | CMS, help, gallery, showcase, appearance, Theme Studio, marketing |
| `PANEL_FINANCE` | Central finance / settlement views |
| `PANEL_SUPPORT` | Tickets and contact; optionally scoped to selected apps |

Staff can also be limited to **all domains** or **selected installation IDs**.

**Hard portal rules:**

- Do not build local staff passwords or local staff RBAC. Staff always use Fonitas SSO
- Do not store raw app license keys, Stripe secrets, or hosted invoice URLs in the local DB
- Never accept browser-supplied prices, currencies, or checkout idempotency keys
- Runtime license and staff assertion failures **fail closed**
- Public site languages currently include at least English and German (`/en/`, `/de/`)

**Start here after this intro:**

1. `fonitas-stcms-app-platform/README.md`
2. `fonitas-stcms-app-platform/ECOSYSTEM_ARCHITECTURE.md`
3. `fonitas-stcms-app-platform/docs/01-architecture.md`
4. `fonitas-stcms-app-platform/docs/02-backend-integrations.md`
5. `fonitas-stcms-app-platform/docs/03-installation-and-deployment.md`
6. `fonitas-stcms-app-platform/docs/04-development-and-operations.md`

---

## 10. End-to-end story (one developer company)

1. A company owner registers on the **Developer Panel** and verifies email.
2. They create an **organization** and developer profile on the central API.
3. They register an **application**, upload versions/artifacts, and submit for review.
4. Fonitas staff review. The owner creates/signs a **contract**, submits **QA**, then requests **publishing**. Staff publish to stores.
5. The owner activates a **gallery / sales-matrix offer**. Buyers pay through Fonitas Stripe checkout. Fonitas issues a **license**.
6. The owner reserves a **Business Portal** HTTPS origin, accepts terms, starts the trial or subscription, and enrolls the installation.
7. They install **`fonitas-stcms-app-platform`** on their hosting, bind approved apps, and open the public site + `/shop`.
8. They invite staff in **Portal Staff & Roles**. Staff sign in on the Business Portal with Fonitas SSO and run content, finance, or support desks.
9. End-customers register **locally** on the Business Portal, buy, download/activate licenses, and open tickets. Their personal data stays on the developer’s server.
10. Revenue, calculations, and settlement statements are recorded centrally. Bank payout execution is still deferred.

---

## 11. What is live vs deferred

**Live enough to treat as real product surface:**

- Identity, orgs, applications, contracts, QA, publishing requests
- Gallery, Stripe checkout, licenses, web-license certificates
- Finance records and settlement statements/requests
- Developer Panel owner workflows listed above
- Business Portal M1–M10, staff SSO, runtime licensing, multi-app binding

**Deferred / not to invent in UI:**

- Automatic App Store / Play Store publish adapters
- Bank payout execution and influencer commission payouts
- Investment marketplace
- Full subscription-billing lifecycle and PayPal adapter for portal plans (paid portal orders exist; payment adapters are later work)
- Staff console, public website, and partner console as separate frontends

If a screen would need an API that OpenAPI does not list, **stop**. Do not mock a permanent product feature.

---

## 12. Rules every AI must follow

1. Identify **which of the three repositories** you are in before editing.
2. Do not move Business Portal operations into the Developer Panel.
3. Do not move Fonitas staff auth/RBAC into the Business Portal.
4. Do not change `/api/v1` contracts from a frontend or portal repo. Change the Symfony API + OpenAPI together, with approval.
5. Do not invent endpoints, roles, prices, or screens.
6. Keep JWTs out of web storage. Use cookies + CSRF for browsers; Bearer for machines.
7. Keep end-customer data local to the Business Portal.
8. Call the installable product **Business Portal** in user-facing text.
9. Prefer executable code and live OpenAPI over prose when they conflict.
10. Never commit secrets. Never deploy or merge unless the user asked.

---

## 13. Source-of-truth order

When documents disagree, use this order:

1. **Executable code and config** in the repository you are changing
2. **Live OpenAPI** `GET /api/v1/openapi.yaml` (and `symfony_fonitas/contracts/openapi/fonitas-v1.yaml`)
3. **This intro** + `ECOSYSTEM_ARCHITECTURE.md` for cross-repo boundaries
4. Repository README and numbered docs (`docs/01-…`, domain docs, phase docs)
5. Older design docs — treat as history unless a current README points to them as active

---

## 14. One-paragraph summary (paste into another AI)

Fonitas lets developers publish and sell applications while Fonitas runs the business backbone. There are three repositories: `symfony_fonitas` is the central Symfony REST API at `https://api.fonitas.com/api/v1` and the only authority for identity, organizations, publishing, commerce, licenses, and staff SSO; `Fonitas-developer-panel` is the React/Vite owner console at `https://developerpannel.fonitas.com` with no business database of its own; `fonitas-stcms-app-platform` is the installable Business Portal on the developer’s own domain, holding local customers, CMS, shop, and support, while remaining licensed and staff-authenticated by Fonitas. Organization owners work in the Developer Panel. Invited staff work in the Business Portal via Fonitas SSO. End-customers stay on the developer’s site. Do not invent APIs, do not duplicate desks across repos, and treat OpenAPI plus code as the contract.
