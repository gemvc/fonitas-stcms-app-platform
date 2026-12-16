# fonitas-stcms-app-platform

A self-hosted modular application platform powered by GEMVC and STCMS, integrated with the Fonitas ecosystem.

## Current milestone

Phase 3: local customer identity, authentication and SMTP mail queue. See [architecture and MVP roadmap](docs/architecture.md), [foundation and contract review](docs/foundation-review.md), and [installation guide](docs/scaffold-installation.md), and [local identity](docs/local-identity.md).

### Local installation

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

No payments, licensing, entitlement linkage or central API requests are implemented in this milestone.
