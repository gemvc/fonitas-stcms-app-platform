# Central Panel Staff Authentication & Fine-Grained RBAC

Canonical contract between `symfony_fonitas` (`Organization` + Ed25519 issuer) and `fonitas-stcms-app-platform` (`src/PanelAuth/`).

## 1. Two-World Identity Boundary (Edge-First Preserved)

- **End Customers (`Customer`):** Remain 100% local on the developer's host (`identity_users` in MySQL). Zero central auth traffic per customer login.
- **Panel Staff (`PANEL_ADMIN`, `PANEL_CONTENT`, `PANEL_FINANCE`, `PANEL_SUPPORT`):** Managed centrally in Fonitas `Organization` with instant activation/deactivation and optional per-application scoping.

## 2. Roles & Capabilities

| Role | Capabilities on Self-Hosted Panel |
|---|---|
| `PANEL_ADMIN` | Full access: site settings, central bridge, app publishing/QA, customer directory, finance, content, and all support tickets |
| `PANEL_CONTENT` | CMS pages, Help/Docs, Gallery, App Showcase, Appearance/Theme Studio, and Email Marketing |
| `PANEL_FINANCE` | Finance Dashboard: revenue, refunds, invoices, balances, and settlements |
| `PANEL_SUPPORT` (`ALL_APPS`) | Support tickets & inbox across all bound applications |
| `PANEL_SUPPORT` (`SCOPED_APPS`) | Support tickets strictly filtered to `allowed_application_ids` (1 or more application UUIDs) |

## 3. Ed25519 Panel Assertion (`fonitas-panel-auth+jwt`)

Central Fonitas signs staff assertions using **asymmetric Ed25519** (never symmetric HS256 shared secrets). Self-hosted panels verify offline using the central public JWKS.

- **Header:** `{"alg": "Ed25519", "typ": "fonitas-panel-auth+jwt", "kid": "<key-id>"}`
- **Claims:**
  - `iss`: canonical central issuer URL
  - `aud`: `"fonitas-panel-auth"`
  - `sub`: Fonitas user UUID
  - `org_id`: Fonitas organization UUID
  - `installation_id`: bound panel installation UUID
  - `origin`: canonical panel HTTPS origin
  - `email`, `name`: staff identity
  - `active`: `true` (must be strictly `true`)
  - `roles`: non-empty list of `PANEL_ADMIN` | `PANEL_CONTENT` | `PANEL_FINANCE` | `PANEL_SUPPORT`
  - `support_scope`: `"ALL_APPS"` | `"SCOPED_APPS"`
  - `allowed_application_ids`: list of application UUIDs (required non-empty when `PANEL_SUPPORT` + `SCOPED_APPS`)
  - `iat`, `nbf`, `recheck_after` (`iat + 300`), `exp` (max `iat + 86400`)

## 4. Online Recheck vs. 24-Hour Offline Grace

- **Online (Fonitas reachable):** Every 5 minutes (`now >= recheck_after`), the panel silently re-verifies staff active status and refreshes roles/scopes. Deactivating a staff member in Fonitas terminates panel access within minutes.
- **Offline (Fonitas temporarily unreachable):** The Ed25519-signed assertion remains valid up to `exp` (**maximum 24 hours**, aligned with `RuntimeLicense` outage grace), after which access fails closed.

## 5. Planned Central Endpoints (`symfony_fonitas` — `Organization`)

1. `GET/POST/PATCH/DELETE /api/v1/organizations/{organizationId}/panel-staff` — Manage staff assignments (`user_id`, `roles`, `support_scope`, `allowed_application_ids`, `active`).
2. `POST /api/v1/developer-panels/oem/staff-assertion` — Exchange authenticated central session (or PKCE code in Phase 3) + installation binding for an Ed25519 `fonitas-panel-auth+jwt` assertion.
3. `POST /api/v1/developer-panels/oem/staff-recheck` — Lightweight 5-minute online revocation & role-refresh endpoint.
