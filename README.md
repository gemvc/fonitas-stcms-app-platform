# fonitas-stcms-app-platform

A self-hosted modular application platform powered by GEMVC and STCMS, integrated with the Fonitas ecosystem.

## Documentation — start here

| Guide | Covers |
| --- | --- |
| [System handbook](docs/selfhosted-handbook.md) | Architecture, roles, data ownership, platform license and buyer commerce |
| [Backend integration](docs/selfhosted-backend-api.md) | Central REST contracts, authorization, payloads, errors and retries |
| [Installation and release operator guide](docs/selfhosted-installation-guide.md) | Central setup, release, installer, MySQL, Apache, SMTP and cutover |
| [Development and operations](docs/selfhosted-development-operations.md) | Local development, source layout, tests, configuration and recovery |
| [Frontend theme contract](docs/frontend-theme-contract.md) | Frontend/backend boundary, 10 color palettes, 10 GDPR-safe font palettes and theme tokens |

## Current milestone

SH-06A introduces [local Selfhosted runtime licensing](docs/selfhosted-runtime-license.md): exact signed 24-hour offline ceiling, production HTTP/worker gates, and private CLI enrollment/recovery. SH-06B1 adds the [signed release package](docs/signed-release-package.md). SH-06B2–3 add a [standalone browser installer](docs/browser-installer.md) for an optional authorized host compatibility check, verified download, private staging, runtime enrollment, MySQL setup and readiness (qualified end-to-end under HTTPS Apache in CI). The [controlled release preparation workflow](docs/release-distribution.md) separates unsigned builds from protected signing, and `tools/check-release-host.php` verifies hosted release availability and integrity through the shared installer transport. Production key provisioning, HTTPS artifact hosting, Apache DocumentRoot cutover and the hosted pilot remain operator steps.

Phase 4B2B1 + Multi-App: existing checkout reconciliation; read-only purchase billing, exact invoice links and subscription status; signed purchase linking and live license validity, multi-app bound application catalogue (`/shop` and `/shop/{applicationId}`), central checkout and a local retry journal; local identity and SMTP mail remain application-owned. See [architecture and MVP roadmap](docs/architecture.md), [foundation and contract review](docs/foundation-review.md), and [installation guide](docs/scaffold-installation.md), [local identity](docs/local-identity.md), and [commerce integration](docs/commerce-integration.md).

### Local development installation (isolated fixture)

Requirements: Docker with Compose v2.

```sh
docker compose up -d --build web
docker compose run --rm installer
docker compose up -d worker
```

Open http://localhost:8080/ (English/German site and local secure-cookie accounts). Open the local Mailpit inbox at http://localhost:8025/ to read test email. Check /health/ready for local installation readiness. The Compose file is a disposable local development fixture, not a production deployment.

```sh
bash tests/http-smoke.sh
docker compose down
```

Commerce requires separate operator application binding; without it the website and accounts remain available when the runtime license and local configuration permit. For hosted deployment use the installation guide, not the local fixture. No local payment processing or license issuance. Phase 4B1 and 4B2A require the matching central OEM purchase-grant and scoped billing API deployments; no customer-wide Stripe portal is exposed. Checkout journal reconciliation requires central PR #71. Expired-session replacement and subscription mutations remain pending. The smoke suite uses a synthetic HTTPS central fixture, not production credentials.
