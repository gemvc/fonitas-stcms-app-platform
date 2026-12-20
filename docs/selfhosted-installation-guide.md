# Installation and release operator guide

This is the end-to-end installation runbook for the new Fonitas STCMS platform. Read the [system handbook](selfhosted-handbook.md) for role and authorization boundaries and [backend integration](selfhosted-backend-api.md) for the exact APIs.

The current implementation generates a tailored, single-file `install.php` on a trusted operator machine. It downloads the signed package, stages it privately, activates the runtime license and configures MySQL in the browser. The hosting operator completes Apache DocumentRoot cutover. It does not configure arbitrary hosting accounts, and automatic delivery of the installer from the Developer Panel is still pending. The old OEM panel setup.php is a different product and cannot install this platform.

## 1. Choose local development or a real hosted pilot

| Environment | Use |
| --- | --- |
| Local Docker Compose | Development and smoke tests with disposable MySQL, Mailpit and localhost-only fixture bypass; no production enrollment |
| Production-like hosted HTTPS domain | Actual signed bundle, central trial or paid entitlement, DNS verification, private MySQL, SMTP and real license certificate |
| Central Symfony backend | Separate service operated using its own production/CI runbooks; never install it into the customer's database |

Local development is covered in [development and operations](selfhosted-development-operations.md). The following instructions cover the real hosted path. The signing environment, approved HTTPS release host and production pilot have not yet been provisioned at the documented baseline.

### Hosting prerequisites

| Item | Requirement |
| --- | --- |
| Registered origin | An owned DNS hostname with controllable TXT record, valid HTTPS certificate and exact canonical origin, e.g. https://app.example.com |
| Server | Apache HTTP Server 2.4 with PHP 8.4 or 8.5, mod_rewrite and mod_headers |
| Extensions | cURL, PDO, PDO MySQL, session, sodium; ZIP for setup; Argon2id support, released Composer platform requirements |
| File layout | Dedicated initially empty HTTPS DocumentRoot with install.php at its root; writable private sibling outside **every** publicly served web root; final DocumentRoot must be private app's public/ subdirectory |
| Filesystem | Linux-style permissions, exclusive file creation, hard links and atomic rename, reliable locking, adequate space for archive, staged contents and data; protected state |
| Database | Dedicated new empty MySQL 8.4 LTS schema, utf8mb4, InnoDB; separate non-root runtime and migration users |
| Database connection | localhost uses Unix socket; remote TCP requires readable trusted local CA file and matching server TLS certificate |
| Mail | Owner's authorized sender and implicit TLS SMTP DSN, local worker schedule |
| Outbound connectivity | Direct trusted HTTPS connectivity to central API/JWKS and approved release host; DNS resolution, reliable UTC clock |
| Tools on operator/build machine | Git and PHP with sodium; Composer 2 and Node 24 only for building a release, not the prebuilt installation host |

Use a dedicated PHP service account. The same account must be able to read private application/configuration, write the private runtime license state and run CLI operations that check the runtime gate. Do not share that account across unrelated web applications. Check provider support for custom DocumentRoot, direct HTTPS and MySQL 8.4 before issuing a trial/enrollment key. A shared host with no safe private path, locked DocumentRoot, incompatible MariaDB/SQLite or untrusted TLS cannot use this installation workflow.

Verify the PHP runtime (CLI and web PHP must match in features). For example:

```bash
php -v
php -m
php -r 'echo in_array(PASSWORD_ARGON2ID, password_algos(), true) ? "Argon2id available\n" : "Argon2id unavailable\n";'
apachectl -M
```

Actual commands and PHP service identity depend on the host. Do not expose phpinfo or secret diagnostics over the public website.

## 2. Prepare the central system

The authorized Fonitas operator must ensure central SH-01 through SH-04 code/migrations are deployed and the Developer Panel SH-05 release is available. Verify the API/JWKS issuer and TLS before starting. Confirm the central license signer is configured using the central runbooks, not the package-signing seed. The central SUPER_ADMIN must publish the exact reviewed Selfhosted agreement. No default legal text is provided and no payment method is activated by publishing it.

From the hosted Developer Panel:

1. Sign in with an email-verified developer account, select your eligible organization and complete the developer profile. Open the **Selfhosted** section (/selfhosted), independent of application selection.
2. Reserve the exact installation origin, such as `https://app.example.com`. It must have no URL path/query/fragment/userinfo. Do not register www if the actual site's canonical host is different. The central API normalizes/validates the origin.
3. Choose the server-defined TRIAL plan for the first authorized pilot, review the exact agreement and explicitly approve it with the requested signature name. The receipt is bound to the selected plan, organization, installation and quote.
4. Only when host and release are ready, start the eligible 14-day trial. Confirm entitlement shows TRIAL with the central valid-until timestamp. For paid plans the current UI creates pending orders; BANK/CRYPTO/PAYPAL processing is not connected yet. Do not use a pending order as license authorization.
5. Issue a one-time enrollment key when ready for setup. Copy the returned DNS TXT name/value into your DNS provider exactly. Wait for propagation; check the record from a resolver (the central server performs its own proof). For example, with a returned record name:

```bash
dig +short TXT "$returned_dns_name"
```

6. Keep the enrollment key securely and privately. It and the challenge expire in one hour. Reissuing rotates the runtime credential, so do not rotate a working installation just to test a button. It is not the local setup token or optional application connection key. Do not paste it into a search box, URL, source file or shared chat.

The enrollment step is performed during second-stage browser activation; prepare the key close to this step to avoid unnecessary expiry. A trial requires no provider payment. See [backend integration](selfhosted-backend-api.md) for request contracts and exact recovery rules.

## 3. Prepare the signed release once per version

The local platform repository is private. A direct GitHub release URL is not the release host expected by the bootstrap (GitHub asset downloads typically redirect). The dedicated release directory must return the actual three files over verified HTTPS status 200 without redirects or cookies. A proposed release subdomain is releases.fonitas.com; it is not assumed to be configured.

### Release operator workflow

Follow the complete [release distribution](release-distribution.md) runbook:

1. On a trusted offline machine create a random 32-byte Ed25519 seed and retain a protected backup. Independently derive its public key. Runtime license signing and release signing are separate keys. Do not use the test seed.
2. Configure the GitHub environment `selfhosted-release` with main-branch deployment restrictions and reviewer protection where supported. Add the environment secret `FONITAS_RELEASE_SIGNING_SEED` and variable `FONITAS_RELEASE_PUBLIC_KEY` (64 lowercase hex characters each). Never store the seed in source, shell arguments, workflow inputs, release assets or chat.
3. Wait until both Scaffold CI and Selfhosted release package **push** workflows succeed on the exact current main commit. In Actions, run **Prepare signed Selfhosted release** on main with the exact 40-character commit and a new release version such as 0.1.0-rc.1. The unsigned job builds locked production dependencies and compiled assets; the protected signing job matches the expected commit/version, independent public key and archive digest, then validates actual installer extraction. It never executes the archive's application code.
4. Download the signed artifact named signed-selfhosted-VERSION-COMMIT. Only the following files are distributed:

```text
manifest.json
manifest.sig
fonitas-selfhosted.zip
```

5. Verify the bundle locally using the reviewed source checkout and independently trusted public key. Example shell variables must be set to your real approved version/commit/public key and the path to the downloaded bundle:

```bash
php tools/verify-release.php "$release_version" "$release_commit" "$release_public_key" "$signed_bundle_dir"
```

6. Upload the three files to the approved immutable release-specific HTTPS directory. Run the hosted-release readiness probe below using the approved release base and expected version, commit and public key. This checks direct HTTP 200, verified TLS, signature, digest and actual safe extraction through the shared installer transport. Record version, source commit, digest and release public key fingerprint. Retain the signed bundle as a protected backup. Never replace a released version with different package contents.

```bash
php tools/check-release-host.php "$release_base" "$release_version" "$release_commit" "$release_public_key"
```

The check uses disposable private storage and no enrollment key, database or setup token. Compare the output SHA-256 to your locally verified release. It does not activate the application.

The Actions artifact is an operator transfer bundle, not the installer download URL. No signing seed, setup token, database secret or enrollment key belongs in it. The unsigned intermediate artefact cannot be installed and must not be published. Ordinary CI uses fixture keys; it never produces a production release.

## 4. Generate the single-file installer for one installation

Generate the bootstrap from the trusted source checkout matching the approved release commit. In a separate trusted private workspace, verify your git checkout with `git rev-parse HEAD`. Set the example variables to actual values. The public release key comes from independent trust provisioning, never from downloaded manifest data.

```bash
site_origin='https://app.example.com'
release_base='https://releases.example.com/selfhosted/0.1.0-rc.1'
release_version='0.1.0-rc.1'
# Set release_commit to the exact 40-character approved commit.
# Set release_public_key to the independently trusted 64-character public key.
# Store the generated file in a new private output path.
output_dir="$(mktemp -d)"
umask 077
read -rs -p 'Private setup authorization (64 random lowercase hex characters): ' setup_token
printf '\n'
printf '%s\n' "$setup_token" | php tools/build-installer.php \
  "$site_origin" "$release_base" "$release_version" "$release_commit" \
  "$release_public_key" "$output_dir/install.php"
unset setup_token
php -l "$output_dir/install.php"
```

Generate that setup authorization beforehand with a secure random generator (32 bytes, encoded as 64 hex characters, e.g. openssl rand -hex 32 on a trusted private terminal) and record it in an approved password manager. It must not be the central enrollment key or a reused password. Only its SHA-256 digest is embedded in the resulting file. Deliver raw token separately to the authorized host operator. Do not distribute a generated file or token publicly. The installer contains the expected origin, exact version/commit, HTTPS release base and release public key. A new approved release or origin requires a new tailored installer.

## 5. Prepare Apache bootstrap and MySQL

Configure a dedicated, initially empty HTTPS virtual host for the reserved origin. Place only install.php at its document root (a .well-known directory for certificate validation is also allowed). The PHP-serving HTTPS virtual host must set HTTPS=on; the setup does not trust a browser-supplied X-Forwarded-Proto header. Restrict logging so query strings and POST bodies with credentials/tokens are not recorded.

An example intended layout before installation:

```text
/srv/sites/example-app/
  bootstrap-public/
    install.php
  fonitas-setup-<origin hash>/       created or pre-provisioned, mode 0700
    setup.lock
    staged.json
    release-<random>/              private application, created by verified staging
      public/                      future Apache DocumentRoot
      vendor/
      src/
      database/migrations/
      ...
```

If PHP cannot create the private sibling, the trusted hosting operator may pre-create it with mode 0700 and the appropriate PHP service identity. The directory name is derived by taking the first 24 lowercase hex characters of SHA-256 of the exact canonical site origin. An operator can calculate the suffix on a trusted machine with `php -r 'echo substr(hash("sha256", $argv[1]), 0, 24), PHP_EOL;' "$site_origin"`. Use the exact derived directory name in the bootstrap DocumentRoot's parent, not an arbitrary supplied browser path. Parent path must not be accessible via another site's DocumentRoot or alias. The bootstrap refuses other existing public site files, symlinks and unsafe private permissions. Do not relocate or copy a private installation under the bootstrap public root.

### MySQL accounts

Create the new empty MySQL 8.4 LTS schema in advance. Use a privileged DBA account only to provision database and accounts. Never enter root as the installer runtime/migration account. The following is example SQL, to be adapted by your DBA to the actual database, separate credentials and allowed account host. Use a secure password provisioning mechanism and protect client history/audit logs. Do not use the literal example passwords or paste actual ones into source files.

```sql
CREATE DATABASE fonitas_app_example CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'example_runtime'@'localhost' IDENTIFIED BY 'REPLACE_WITH_STRONG_RUNTIME_PASSWORD';
CREATE USER 'example_migrator'@'localhost' IDENTIFIED BY 'REPLACE_WITH_DIFFERENT_STRONG_MIGRATION_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.* TO 'example_runtime'@'localhost';
GRANT ALL PRIVILEGES ON fonitas_app_example.* TO 'example_migrator'@'localhost';
```

Start with dedicated schema-wide DML for the runtime as the isolated integration test does; no runtime DDL or server-wide privilege. After the first setup creates the tables and before public cutover, a DBA should narrow runtime grants. Grant the table-specific rights first, then revoke the broader schema-level DML grants. Keep migration credentials out of the web runtime and restrict them to this one dedicated schema only. The dedicated setup reservation is owned by the migration process, not queried by normal runtime.

| Table | Runtime rights |
| --- | --- |
| platform_installation | SELECT |
| platform_schema_migrations | SELECT |
| identity_users | SELECT, INSERT, UPDATE, DELETE |
| identity_tokens | SELECT, INSERT, UPDATE, DELETE |
| identity_rate_limits | SELECT, INSERT, UPDATE, DELETE |
| identity_mail_jobs | SELECT, INSERT, UPDATE, DELETE |
| commerce_checkout_attempts | SELECT, INSERT, UPDATE |
| oem_purchase_grants | SELECT, INSERT, UPDATE, DELETE |
| site_appearance | SELECT, INSERT, UPDATE |
| platform_setup_reservation | None required by production web runtime |

Example narrowing (adapt user/database/host exactly):

```sql
GRANT SELECT ON fonitas_app_example.platform_installation TO 'example_runtime'@'localhost';
GRANT SELECT ON fonitas_app_example.platform_schema_migrations TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_users TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_tokens TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_rate_limits TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.identity_mail_jobs TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE ON fonitas_app_example.commerce_checkout_attempts TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.oem_purchase_grants TO 'example_runtime'@'localhost';
GRANT SELECT, INSERT, UPDATE ON fonitas_app_example.site_appearance TO 'example_runtime'@'localhost';
REVOKE SELECT, INSERT, UPDATE, DELETE ON fonitas_app_example.* FROM 'example_runtime'@'localhost';
```

This changes real database privileges; perform only on the dedicated deployment database as its DBA. Test the runtime connection and application after narrowing. For remote MySQL TCP, provision the correct host-qualified accounts and a private readable trusted server CA path; peer certificate/hostname verification is mandatory. Do not select development mode to bypass TLS.

## 6. Browser installation, stage 1 — download and verify

1. Transfer the generated install.php to the dedicated bootstrap DocumentRoot so PHP can read it. Visit the site's registered HTTPS origin at /install.php without query parameters. Optionally enter the private setup authorization and select **Check host requirements** to verify PHP and private filesystem capabilities before consuming an enrollment key. This creates only the expected private sibling if absent and temporary probe files (removed on normal completion), not an installation. It does not access the release, central license, database or SMTP. Check actual disk capacity and isolation from other served roots separately.
2. Enter the private setup authorization and select **Download and verify release**. The request must be same-origin HTTPS POST.
3. The bootstrap verifies PHP requirements, the pinned release signature, version, commit, file length and SHA-256. It rejects redirects, unsafe ZIP members and existing/partial stages, uses a private locked directory and extracts only approved files.
4. A successful response shows that the release is staged privately. The app is not yet a live website. Do not expose the stage or bypass step 2.

A failed download with no extracted stage may be retried using the same token. A completed stage is retained for activation. If staging interrupted after creating a release directory without a matching marker, stop and inspect private state under operator recovery; do not overwrite or delete unknown installation data. The bootstrap never discards an existing site to start a new one.

## 7. Browser installation, stage 2 — activate and configure

Use **Activate verified release** on the installer page.

| Field in browser | Enter |
| --- | --- |
| Setup authorization | Same private 64-hex setup token supplied to the generator |
| One-time enrollment key | Central fsh_e_ key from Developer Panel after DNS proof is published; leave empty only to recover a persisted valid credential |
| MySQL host | localhost for Unix socket, or trusted remote DNS hostname |
| MySQL port | 3306 unless operator configured a different port |
| Database name | The newly created empty MySQL 8.4 schema |
| Runtime username / password | Distinct restricted DML account |
| Migration username / password | Separate migration-only account; submitted for this request, not persisted |
| Trusted CA path | Blank for socket; absolute readable CA file for remote verified TLS |
| Local mail sender email | Sender authorized by the owner's SMTP provider |
| SMTPS connection DSN | smtps://USERNAME:PASSWORD@smtp.example.com:465; percent-encode credentials when required |

The activation transaction opens both connections, ensures they target the same MySQL 8.4 server/database and distinct accounts, rejects unrelated existing data, validates immutable private configuration and passes the license gate before database reservation/migration. It uses the existing runtime manager to persist the runtime secret before consuming enrollment. It records only the stage/database identity and configuration hash for recovery, and uses a unique database setup reservation row. Migrations 001–007 are applied through the immutable journal under an advisory lock. No browser-driven deletion or general schema reset is supported.

The private .env is created with mode 0600; migration password, enrollment key and setup token are not written to it. The runtime credential and certificate remain in the private license directory. Repeated setup cannot substitute database/immutable configuration or adopt another installation's database. Recover the exact prior state and use the same credentials for ordinary retry.

When activation succeeds, the installer displays the exact path to the activated project's public/ directory. It has validated the schema through the runtime account, mail configuration, assets and runtime certificate. It marks setup completed and rejects replay. This does not yet test external SMTP delivery or actual HTTPS routing.

## 8. Configure the final HTTPS website

Use the authorized hosting operator or hosting control panel to set the registered origin's Apache DocumentRoot to the path displayed after activation. Keep the private application root and all parent directories inaccessible from the web. Adapt [docker/apache.conf](../docker/apache.conf) for the actual HTTPS vhost, matching the same private-root denial, explicit public-root allowance, hidden-file deny, PHP entry-point restrictions, rewrite routing and safe logging. Configure real TLS certificates, redirect HTTP to HTTPS via the server, no directory browsing or CGI/includes, and private reverse-proxy links if used. Do not rely on arbitrary .htaccess behavior or a browser-controlled Host.

For example, the paths in this fragment are illustrative and must be replaced with the exact activated directory. The supplied Apache config has the rewrite and FilesMatch rules; merge them into the HTTPS virtual host rather than exposing the complete project.

```apacheconf
DocumentRoot /srv/sites/example-app/fonitas-setup-EXAMPLE/release-EXAMPLE/public
<Directory /srv/sites/example-app/fonitas-setup-EXAMPLE/release-EXAMPLE>
    Require all denied
</Directory>
<Directory /srv/sites/example-app/fonitas-setup-EXAMPLE/release-EXAMPLE/public>
    Require all granted
    AllowOverride None
    Options -Indexes -Includes -ExecCGI +FollowSymLinks
    DirectoryIndex index.php
    RewriteEngine On
    RewriteRule "(^|/)\." - [F,END]
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [END]
    <FilesMatch "(?i)^(?!index\.php$).+\.(php[0-9]?|phtml|phar)$">
        Require all denied
    </FilesMatch>
</Directory>
```

Use the hosting provider's configuration validation and reload procedure, then remove public access to the old bootstrap directory or install.php. Preserve private activation records and data. For server-managed Apache, run its configtest before an authorized reload. Do not move the activated directory blindly; persisted absolute runtime paths and release markers refer to it.

From an authorized operator workstation check the exact origin:

```bash
curl -fsS "$site_origin/health/live"
curl -fsS "$site_origin/health/ready"
curl -fsS "$site_origin/en/" >/dev/null
curl -fsS "$site_origin/de/" >/dev/null
```

Expected readiness JSON is status ready with HTTP 200. Liveness may be 200 even when license/DB is disabled and is not an entitlement test. Verify .env, source, templates, migration files, vendor and runtime state cannot be retrieved by public HTTP; check private routes require a local verified session, and bootstrap is unavailable. Test the actual HTTPS certificate and no unsafe redirect. Test site assets and both language pages.

## 9. Finish local account and worker provisioning

Run on the actual installed project directory as the dedicated PHP service identity. The runtime gate validates the license on worker and owner operations.

```bash
php bin/selfhosted-license.php status
php bin/mail-worker.php
```

Schedule `php bin/mail-worker.php` using the host's cron/supervisor, for example once a minute with a protected working directory and restricted log destination. It processes a bounded number of jobs; do not use migration credentials or log mail bodies/passwords. Verify actual delivery with an authorized test mailbox. Register the intended local owner email, follow the verification link and create an Argon2id password. Promote that existing verified customer from the trusted CLI:

```bash
php bin/grant-owner.php verified-owner@example.com
```

Sign in again (older sessions are invalidated). The owner view is at /en/account/owner or /de/account/owner. This is a role verification page; full owner administration/tickets are future work. Keep the owner account separate from central developer credentials.

## 10. Optionally connect one or more applications

The standalone license does not require an app. To enable the shop for one or more approved applications, obtain each application's public UUID and its OEM connection key for the same registered origin using the Custom Domains / OEM flow. Use the installed directory, same PHP service identity with safely managed binding storage and the exact central API base:

```bash
read -rs -p 'OEM connection key: ' key
printf '\n'
printf '%s\n' "$key" | php bin/fonitas-connect.php "$application_public_uuid"
unset key

# Repeat with another application UUID to bind additional applications, or inspect/remove:
php bin/fonitas-connect.php --list
php bin/fonitas-connect.php --remove "$application_public_uuid"
```

The binding store is private (mode 0600 on creation) and holds per-application OEM tokens without exposing them to the browser. Keep the binding directory protected; an operator-managed path may be used if the runtime service can safely read it and the responsible operator can perform CLI rotation with the same license-state access. The browser has no app-binding mutation route (the owner view at `/en/account/owner` displays only connected application UUIDs). Test `/en/shop`, `/en/shop/<application-uuid>`, and the local checkout history. A customer-bound purchase requires central signed purchase delivery and a per-purchase grant; do not use the installation runtime token to access customer invoices.

For full operational validation and recovery use the [development and operations guide](selfhosted-development-operations.md). The first real pilot requires owner approval for the target domain, deployment and any test-mode provider activity. Do not send real charges during routine development.

