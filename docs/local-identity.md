# Phase 3 — local identity and mail

## Ownership and behavior

The installed application owns its accounts, normalized ASCII email addresses, password hashes, local roles and authentication mail. No central account creation, token sharing, API calls, entitlements, payment or licensing operations occur. A verified local customer is **not** a central Fonitas identity. STCMS 2.0.0 supplies the hardened cookie-only PHP session and CSRF boundary; its upstream auth bridge remains disabled. Local sign-in rotates the STCMS session but stores a separate local identity/version/timestamps, never an upstream JWT.

- Registration is email-first. A pending account has no password. A server-generated verification link authorizes choosing a password; the account becomes verified only on a successful CSRF-protected POST. This prevents a registrant from preselecting a password for someone else's email. Requesting registration again can replace a pending token but cannot change a verified account.
- Argon2id password hashing (at least 12 UTF-8 characters, maximum 128 bytes), server-side matching, fixed dummy hash for absent accounts, prepared SQL, and separate account/IP rate limits. No browser role claims are honored.
- Verification links expire after 24 hours; reset links after 30 minutes. Only SHA-256 token digests are stored in the token table. A GET opens a pending session form and redirects to a clean URL; POST atomically consumes the valid token and sets the password. Reuse and expired links are rejected. Password changes and role grants increment the auth version, invalidating all older local sessions.
- Sessions expire after 30 minutes idle / 12 hours absolute (PHP storage may expire earlier), rotate at login/logout, check current identity/role/version in MySQL at protected requests, and use Secure, HttpOnly, SameSite=Lax cookies. Logout requires POST + CSRF. Local routes are explicitly allowlisted under /en/ and /de/. Customer and owner roles are distinct; /account/owner is an access-control verification view, not the administration dashboard.
- Incoming mail requests use neutral responses and enqueue metadata even for unknown addresses; eligibility and token issuance happen in a CLI worker, outside browser timing. The queue contains email, locale, purpose, retry metadata, not passwords or plaintext tokens. SMTP failure is logged with only error type and retried up to three attempts; a retry may replace an earlier valid link, so use the newest email. Failed jobs are eventually removed. This is bounded delivery, not a guarantee of receipt.

## Installation and migration

Fresh deployments follow the scaffold guide. Existing Phase 2 installations run the same installer after deploying the new release and backing up the database:
`php bin/install.php` with migration credentials. The existing immutable 001 checksum is retained; new migrations are applied in order. Readiness is false while the DB is behind, and public file-based content does not need the database. Production dynamic HTTP is still gated by the Selfhosted runtime license.

Production DBA: grant runtime SELECT on platform_installation and platform_schema_migrations; grant SELECT, INSERT, UPDATE, DELETE only on identity_users, identity_tokens, identity_rate_limits and identity_mail_jobs after installing the schema. Phase 4A additionally requires SELECT, INSERT, UPDATE on commerce_checkout_attempts; Phase 4B1 requires SELECT, INSERT, UPDATE, DELETE on oem_purchase_grants; see [Commerce integration](commerce-integration.md). Keep DDL credentials outside the web runtime. The dev Compose user has schema-wide DML as a fixture; if upgrading an existing dev volume initialized with Phase 2 read-only permissions, the database administrator must change that user's privileges (do not delete a valuable volume).

Configuration, from process environment or protected .env:
- APP_PUBLIC_URL: trusted canonical HTTPS origin, no path/query/fragment/userinfo. Links never use the request Host.
- MAIL_FROM: sender address authorized by the installation owner's SMTP provider.
- MAILER_DSN: `smtps://USERNAME:PASSWORD@smtp.example.com:465` using implicit TLS and certificate verification. Percent-encode username/password when needed. DSN option overrides are rejected; provider credentials never go into Git or browser output. Development only: plain SMTP to localhost, 127.0.0.1 or mailpit, and HTTP loopback origin.
- PHP with Argon2id support and secure PHP session storage. Use the supplied Apache/PHP config as baseline. Disable query logging for authentication URLs at any reverse proxy/CDN as well; the supplied Apache access log omits query strings and the site sends no-referrer. TLS is required outside the loopback fixture.

## Mail worker

After `docker compose up -d --build web` and `docker compose run --rm installer`, run `docker compose up -d worker`. The internal worker uses the same monolith image and runtime credentials; it processes up to 25 jobs per invocation and sleeps five seconds. Mailpit (local only, published via its upstream GHCR image) is available at http://localhost:8025; no emails are sent to the internet. Use http://localhost:8080 for secure-cookie testing. FONITAS_PORT / MAILPIT_PORT override the respective loopback ports.

Outside Docker, run `php bin/mail-worker.php` via a local cron/scheduler (e.g. once a minute) under a restricted service account with the same application configuration and runtime privileges. Monitor job failures and queue backlog. Readiness validates schema/mail configuration but does not check worker heartbeat or establish SMTP connectivity; operational monitoring and a real SMTP credential test remain pilot tasks. Mail is at-least-once on retry; there is no promise of exactly-once delivery.

## Owner provisioning

Register and verify the intended owner's email through the normal public flow. Then a trusted operator runs `php bin/grant-owner.php verified-email@example.com` on the server. In the Compose fixture: `docker compose run --rm installer php bin/grant-owner.php verified-email@example.com`. It only promotes an existing verified customer and invalidates their sessions. The email is not a secret or password. No public promotion endpoint exists. Owner role management/revocation UI, support permissions, MFA and central linking are future work.

## Verification and limitations

Run `bash tests/http-smoke.sh` (Docker Compose, curl, Python 3; set unused FONITAS_PORT and MAILPIT_PORT if necessary). The fixture creates a separate project and volume. CI uses Docker’s published public ECR mirror for official base images and MySQL to reduce shared-runner registry failures. CI exercises fresh install on PHP 8.4 and upgrade of the exact 001 foundation schema on PHP 8.5, real SMTP via Mailpit, both languages, verification/reset expiry and reuse, missing CSRF, Argon2id and token digests, rate limiting, session rotation/revocation, denied customer owner access, CLI owner grant, logout, secret-free access logs, and the original Apache/MySQL smoke checks. Only the local trial is verified; no real SMTP provider or production security certification.

Rate limits are fixed windows with bounded cleanup, using REMOTE_ADDR rather than untrusted forwarded headers. Behind a reverse proxy, configure trusted Apache mod_remoteip addresses before expecting per-client limits; distributed abuse mitigations, stronger adaptive limits, account cleanup/retention policies, monitoring, recovery, and a real HTTPS pilot are Phase 6 work. Emails in local DB/queue remain personal data; backup and protect the DB, and configure site-specific retention policies. Never expose the Mailpit interface publicly.
