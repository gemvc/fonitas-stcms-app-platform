# fonitas-stcms-app-platform

A self-hosted modular application platform powered by GEMVC and STCMS, integrated with the Fonitas ecosystem.

## Current milestone

Phase 2: runnable website and installation scaffold. See [architecture and MVP roadmap](docs/architecture.md), [foundation and contract review](docs/foundation-review.md), and [installation guide](docs/scaffold-installation.md).

### Local installation

Requirements: Docker with Compose v2.

```sh
docker compose up -d --build web
docker compose run --rm installer
```

Open http://127.0.0.1:8080/ (English/German site). Check /health/ready for local installation readiness. The Compose file is a disposable local development fixture, not a production deployment.

```sh
bash tests/http-smoke.sh
docker compose down
```

No customer identity, payments, licensing, or central API requests are implemented in this milestone.
