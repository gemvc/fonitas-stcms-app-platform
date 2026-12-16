# fonitas-stcms-app-platform

A self-hosted modular application platform powered by GEMVC and STCMS, integrated with the Fonitas ecosystem.

## Current milestone

Phase 4A: bound application catalogue, central checkout, and a local checkout retry journal; local identity and SMTP mail remain application-owned. See [architecture and MVP roadmap](docs/architecture.md), [foundation and contract review](docs/foundation-review.md), and [installation guide](docs/scaffold-installation.md), [local identity](docs/local-identity.md), and [commerce integration](docs/commerce-integration.md).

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

Commerce requires operator activation; without a binding the local website and accounts remain available. No local payment processing, licensing or central buyer-authorized entitlement linkage. Phase 4B requires a separately approved central contract. The smoke suite uses a synthetic HTTPS central fixture, not production credentials.
