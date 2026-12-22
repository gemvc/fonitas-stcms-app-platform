# SH-06A — local Selfhosted runtime licensing

This is the local half of the central SH-04 installation-scoped license contract. It does not replace the OEM application binding or customer purchase/license capabilities. No app ID is required for subscription activation. The subsequent SH-06B slices implement the signed release package and single-file browser installer with dedicated setup authorization and safe local database setup. See the [installation guide](selfhosted-installation-guide.md). The protected CLI is available for operator bootstrap, recovery and intentional rotation.

## Supported runtime protocols (strict separation)

This platform supports two strictly isolated runtime licensing protocols (no silent fallback or token mixing between them):

### 1. Official `fonitas-web-license` v1 (`web_v1` — recommended)
- Selected automatically when `FONITAS_INSTALLATION_ID=<uuid>` is set, or explicitly via `FONITAS_LICENSE_PROTOCOL=web_v1` + `FONITAS_INSTALLATION_ID=<uuid>`.
- Implemented by [`src/RuntimeLicense/WebLicenseCertificate.php`](../src/RuntimeLicense/WebLicenseCertificate.php) and [`src/RuntimeLicense/WebLicenseAuthority.php`](../src/RuntimeLicense/WebLicenseAuthority.php).
- Endpoints (relative to `https://api.fonitas.com/api/v1`):
  - `POST /license/web/activate` (`purpose: SELFHOSTED_PLATFORM`, `installation_id`, `origin`, `enrollment_key`, `runtime_token` — 43-char unpadded base64url 32-byte secret persisted before activation)
  - `POST /license/web/refresh` (`Authorization: Bearer <runtime_token>`, `purpose`, `installation_id`, `origin`)
  - `POST /license/web/deactivate` (`Authorization: Bearer <runtime_token>`, `purpose`, `installation_id`, `origin` → `204`; disables local execution first, revokes upstream, then erases local credential)
  - `GET /.well-known/jwks.json` (`kty: OKP`, `crv: Ed25519`, `alg: Ed25519`, `use: sig`, 32-byte `x`; rejects private key field `d`)
- Token profile: compact JWS with header `{alg: "Ed25519", typ: "fonitas-web-license+jwt", kid}` and exact 20-claim payload (`v: 1`, `aud: "fonitas-web-platform"`, `purpose: "SELFHOSTED_PLATFORM"`, `binding: "DOMAIN"`, `tier`, `features`, forbids `application_id`, rejects duplicate JSON object keys at every depth).
- State file uses `version: 2` (`protocol: "web_v1"`, `installation_id`, `deactivating` flag) in mode `0600`. Legacy `EdDSA`/`JWT` tokens are unconditionally rejected in `web_v1` mode.

### 2. Legacy Selfhosted Runtime (`legacy` — backward compatibility)
- Selected when `FONITAS_INSTALLATION_ID` is unset (or `FONITAS_LICENSE_PROTOCOL=legacy`).
- Uses `POST /license/selfhosted/enroll` and `POST /license/selfhosted/refresh` with `fsh_e_` / `fsh_r_` credentials, `alg: EdDSA`, `typ: JWT`, `aud: fonitas-selfhosted-runtime`, and state `version: 1`.

## Runtime trust
- The central production API is the fixed HTTPS `https://api.fonitas.com/api/v1`; the expected issuer is its HTTPS origin. Central production `DEFAULT_URI` must match it. Do not silently accept the application's issuer or a different central host. Development fixture uses its explicitly configured HTTPS test origin.
- TLS with system trust store, no redirects/proxy, bounded response size and deadlines. Narrow cURL adapter for this security-sensitive API preserves the distinction between ordinary transport outages and a malformed/denied response; existing GEMVC commerce transport is unchanged.
- The runtime secret is persisted before activation/enrollment; if the response is lost, use `refresh` to recover. Rotation explicitly requires a new enrollment key and does not change installation identity.
- Trust only detached Ed25519 signatures against the central HTTPS JWKS endpoint; check key ID, algorithm, purpose/audience, issuer, exact origin, installation/org/license identity, generation and all signed timestamps. Ignore unsigned companion claims. No generic JWT/algorithm negotiation. A new key must be obtained over verified central TLS before accepting a new certificate; cached signature key is used offline until signed expiry.
- Local state stores only the persisted runtime credential, signed token and its public key, subject, generation, clock high-water mark, denial and retry markers in a private owner-only directory with lock and atomic file replacement. No secrets go in HTML, CLI arguments, logs, URLs, browser storage or database migrations. Local host owners with code/filesystem access can alter their own runtime; do not claim remote tamper-proof enforcement.
- HTTP routes, readiness, local mail worker, owner promotion, legacy app binding command and normal CLI installation require a valid runtime license. Public liveness remains available; static assets carry no credentials and are not an application action. HTTP host must match configured canonical origin; Apache must enforce TLS and private document root. The CLI `status`/`refresh`/`enroll`/`deactivate` commands do not require a valid cached certificate. No customer/site data deletion is implemented.

## Offline and recovery
- Verify locally each access; refresh hourly (or at signed cutoff if sooner). Persist time and rate-limit failed retries to 60 seconds; `status`/`refresh` can be run by an authorized CLI operator. State lock serializes concurrent checks and point-in-time certificate replacement.
- Only a valid previously verified certificate within **min(iat + 86400, valid_until)** may cover ordinary transport outages or HTTP 429/5xx. TLS trust errors, invalid/mismatched signatures/subjects, nonretryable HTTP statuses including 401/403/404, malformed responses, missing/corrupt state and backwards clock are not authorizations. Definitive denial is persisted and survives process restart, and a later outage cannot restore access. A successful authenticated, signed refresh re-enables access automatically after valid renewal or suspension lift. A disconnected server cannot receive central suspension before the signed cutoff.
- Expiration is absolute, including while a network call is in progress. No rolling local grace extension. File storage is not protection against the host owner restoring an old backup of both state and clock; production operators must maintain reliable time and backups. Access checks are performed at operation entry; jobs already executing cannot be recalled remotely.
- The deployment directory must be pre-created with mode 0700 and writable by the PHP service identity. Use the same identity for enrollment/refresh/status/deactivate and a secure process-specific database migration credential for installation. On an existing installation, do not overwrite or migrate data destructively.

## Manual operator bootstrap and CLI recovery
On the Apache/MySQL/PHP 8.4–8.5 deployment, ensure sodium is enabled and use the exact registered HTTPS `APP_PUBLIC_URL` (and for `web_v1`, set `FONITAS_INSTALLATION_ID=<uuid>`, `FONITAS_LICENSE_PROTOCOL=web_v1`, and the dedicated JWKS origin `FONITAS_WEB_ISSUER=https://web-license.fonitas.com`). Both the browser installer (`installer/BrowserSetup.php` + `installer/SetupActivation.php`) and CLI support `web_v1` alongside legacy `fsh_e_` enrollment. Verification and HTTPS transport are backed by the official standalone `fonitas/web-license` (`v1.0.0`, `gemvc/fonitas-web-license-php`) Composer package. Create the private runtime directory outside `public/` under the PHP service account. From an authorized shell, read the enrollment key without echo, pipe it to the CLI (not a command-line argument), and unset it:
```sh
read -rs -p 'Enrollment key: ' key; printf '\n'
printf '%s\n' "$key" | php bin/selfhosted-license.php enroll
unset key
php bin/selfhosted-license.php status
```
After successful activation proceed with the existing migration CLI using process-only migration credentials. A consumed key after lost response can be recovered with `php bin/selfhosted-license.php refresh`. For intentional key rotation, obtain a new central key and use `enroll --rotate`. For `web_v1`, cleanly revoke and erase the local runtime credential with `php bin/selfhosted-license.php deactivate`. A corrupt state file requires controlled owner recovery/rotation; do not delete the application or its database. The test-only development Compose fixture explicitly bypasses licensing only when both the development flag and localhost HTTP configuration are present; production cannot use that flag with a production HTTPS origin.

## Verification
- **`fonitas-web-license` v1.0.0 conformance (`tests/web-license-v1-unit.php`):** Runs all pinned official `fonitas-web-license` vectors in `tests/fixtures/web-license/platform.json` (16 cases) through `fonitas/web-license`, cross-profile rejection against `tests/fixtures/web-license/domain.json`, duplicate JSON key rejection, private JWK (`d`) rejection, legacy token rejection in `web_v1` mode, and the full `enroll → check → refresh → deactivate` lifecycle.
- **Legacy unit & HTTP smoke (`tests/runtime-license.php`, `tests/http-smoke.sh`):** Exercises exact cutoff, expired subscription, wrong signature/issuer/audience/domain/subject, generation, rollback, persistence, deny/outage/renewal, rotation, response loss, and Apache/MySQL fail-closed smoke checks.
