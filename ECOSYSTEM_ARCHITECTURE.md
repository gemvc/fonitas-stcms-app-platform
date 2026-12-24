# Fonitas Ecosystem Architecture & Core Principles

> **Shared canonical reference** — kept identically at the root of `symfony_fonitas`, `Fonitas-developer-panel`, and `fonitas-stcms-app-platform` so every engineer and AI agent respects the exact same product, auth, and ownership boundaries.

---

## 1. The Three Pillars of the Ecosystem

| Repository | Product Name | Role | Primary Users |
| --- | --- | --- | --- |
| **`symfony_fonitas`** | **Fonitas Backend API** | Central API, commerce, licensing, runtime entitlements, and **central SSO / JWT & Ed25519 token authority** (`api.fonitas.com`) | All Fonitas frontends and deployed Business Portals |
| **`Fonitas-developer-panel`** | **Fonitas Developer Panel** | Organization owner/admin control plane (`developerpannel.fonitas.com`) for apps, releases, gallery offers, licenses, Business Portal domains/subscriptions, and **Portal Staff & Roles** | Organization owners & admins (`ORG_ADMIN`) |
| **`fonitas-stcms-app-platform`** | **Business Portal** *(installable on developer's own domain)* | Complete, brandable business & publishing web application: website/CMS, Theme Studio, app showcase & releases, `/shop` storefront, customer portal, support desk, help center, gallery, and email marketing | 1. **Local end-customers** (public site & buyer portal)<br>2. **Invited Portal Staff** (`/{lang}/admin/fonitas` via Fonitas SSO) |

---

## 2. Core Principle: Central SSO & Single Auth Authority

**`symfony_fonitas` MUST remain the single central authenticator and JWT / Ed25519 assertion provider (SSO) for all organization members and staff across every Business Portal.**

Why this boundary is non-negotiable:

1. **Ecosystem Continuity:** Every deployed Business Portal remains connected to Fonitas for runtime licensing, commerce, and staff SSO—keeping the platform unified rather than fragmenting into disconnected forks.
2. **Product Simplicity for Business Portals:** Keeping staff authentication, MFA, password resets, and role management in central Fonitas removes auth complexity and maintenance burden from the installable Business Portal product.
3. **Centralized Security & Maintenance:** Security patches, token rotation, MFA hardening, and instant staff revocation happen once in `symfony_fonitas` and immediately protect hundreds of Business Portals across the web.
4. **Clear Ownership & Legal Responsibility:**
   - **Each developer / company** owns and is responsible for its **local end-customers** (stored in the Business Portal's own local MySQL database and SMTP).
   - **Fonitas** owns and is responsible for **organization identity, staff authentication, and RBAC assertions**.
5. **Already Built & Proven:** Central identity, organization invitations, Ed25519 signed panel assertions, JWKS verification, 5-minute online revocation checks, and 24-hour offline grace are already implemented in `symfony_fonitas`.
6. **DRY Across the Ecosystem:** Never duplicate Business Portal operations inside the Fonitas Developer Panel, and never duplicate Fonitas staff auth/RBAC inside the Business Portal.

---

## 3. Actor & Access Boundaries

| Actor | Where They Sign In | What They Access | What They Do **Not** Access |
| --- | --- | --- | --- |
| **Organization Owner / Admin (`ORG_ADMIN`)** | `developerpannel.fonitas.com` | Developer Panel: company profile, applications, releases, gallery offers, licenses, Business Portal domains & subscriptions, **Portal Staff & Roles** | — |
| **Invited Portal Staff (`ORG_MEMBER` + `PANEL_*` roles)** | Developer's own-domain Business Portal (`https://{domain}/{lang}/admin/fonitas`) via Fonitas SSO | Their assigned Business Portal desks (`PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT` with optional app scope and per-domain scope) | **Not** the Fonitas Developer Panel (`developerpannel.fonitas.com`) |
| **Local End-Customer / Buyer** | Developer's own-domain Business Portal | Public website, `/shop`, local account, purchased licenses, support tickets, help center | Neither Fonitas Developer Panel nor central staff SSO |

---

## 4. Non-Negotiable Rules (Never Forget)

1. **Do not build Business Portal operational desks inside `Fonitas-developer-panel`** (e.g., duplicating CMS, customer support desks, or local customer management). Those belong in **`fonitas-stcms-app-platform`**.
2. **Do not build local staff auth or local RBAC inside `fonitas-stcms-app-platform`.** Portal staff always authenticate through **Fonitas central SSO** (`symfony_fonitas`) and are managed in **Portal Staff & Roles**.
3. **Invited staff (`ORG_MEMBER`) accept their invitation to access the developer's Business Portal—not the Fonitas Developer Panel.** Never route or prompt `ORG_MEMBER` invitees to operate inside `developerpannel.fonitas.com`.
4. **End-customer data stays local** to each developer's Business Portal; central Fonitas only holds authoritative commerce, license entitlements, and organization/staff identity.
5. **Keep naming consistent:** Refer to `fonitas-stcms-app-platform` in user-facing UI as **Business Portal** (not "Selfhosted"), while keeping internal API/route paths stable.

---

## 5. Business Portal Domains, Pricing & Portal Staff Model

- **Multiple domains per organization:** An organization can register multiple `https://` Business Portal domains (`organization_selfhosted_installations`, unique per `(organization_public_id, origin)`). Each registered domain has its own independent `installation_id`, runtime license entitlement, and enrollment token.
- **Per-domain pricing (`SelfhostedPlan`):** Each Business Portal domain includes a one-time **14-day free trial (`€0`)**, then **€12/month** (`MONTHLY`) or **€99/year** (`YEARLY`) per domain.
- **Member identity vs. private KYC:** `GET /api/v1/organizations/{id}/members` exposes member `email` and account `display_name` for team management, while `/api/v1/auth/personal-profile` (KYC, address, identity documents, bank details) remains strictly self-managed and private to the individual Fonitas user.
- **Org-scoped Staff Profiles & Per-Domain Access (`organization_panel_staff_assignments`):**
  - **Roles & support scope:** `PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT` (`ALL_APPS` or `SCOPED_APPS` via `allowed_application_ids`).
  - **Per-domain scoping:** `portal_scope` supports **`ALL_DOMAINS`** (default, access to all organization Business Portals) or **`SCOPED_DOMAINS`** (`allowed_installation_ids`), enforced centrally in `PanelStaffDirectory::issueAssertion()` (returns `403` for non-allowed domains).
  - **Org-scoped staff profile metadata:** `ORG_ADMIN` can maintain org-specific `display_name` (Full Name), `job_title`, `department`, `work_phone`, and `notes` per staff member without touching their personal Fonitas account; `display_name` is propagated into the Ed25519 SSO assertion for display inside the Business Portal.
