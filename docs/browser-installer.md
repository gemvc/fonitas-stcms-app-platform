# SH-06B — standalone browser installer

The installer generator creates one `install.php` containing the independent package verifier and browser bootstrap. It needs no Composer, Node or application code on the target host. It is generated for one canonical HTTPS origin, release version/commit, signed artifact base URL, public signing key and high-entropy setup authorization. Release distribution and key provisioning remain operator tasks; there is no production artifact service in this change.

## Prepare a bootstrap host

- Use PHP 8.4/8.5 with cURL, sodium, ZIP, PDO MySQL, session and Argon2id.
- Use an empty, dedicated HTTPS Apache DocumentRoot. TLS must be terminated by the actual PHP-serving virtual host (HTTPS=on); the installer does not trust forwarded headers. The host must allow a private writable sibling directory outside every served web root. An existing site or installation is refused.
- Generate a random 32-byte token, encoded as 64 lowercase hex characters, using a reliable CSPRNG. Keep the token private and deliver it separately from the generated installer. Only its SHA-256 digest is embedded. The key hex argument is the independently trusted Ed25519 **public** release signing key. Never reuse the runtime certificate key or the CI test key.

Run the generator from a trusted checkout on a deployment machine. The release base is a preselected HTTPS location containing the three exact files defined in [signed release package](signed-release-package.md). The version and 40-character commit must match the signed manifest.

```bash
read -rs -p 'Setup authorization: ' setup_token
printf '\n'
printf '%s\n' "$setup_token" | php tools/build-installer.php \
  https://app.example.com https://releases.example.com/selfhosted/1.0.0 \
  1.0.0 <commit-sha> <public-key-hex> /private/output/install.php
unset setup_token
```

Replace the placeholder arguments before running. Upload the generated file as install.php in the dedicated bootstrap DocumentRoot, readable by the PHP identity. Open its registered HTTPS origin at /install.php and enter the setup authorization. No selectable URL, filesystem path or key is accepted by the browser. The forms post from the exact registered Origin; the token is never echoed or put into a cookie, URL, application log or setup state. Configure the web server and any WAF not to log POST bodies.

The bootstrap locks a mode-0700 sibling directory named fonitas-setup-<origin hash>, obtains the manifest and detached signature over verified HTTPS (no redirects/proxy), verifies the pinned version/commit, downloads the exact bounded archive and stages using the existing extractor. The private staged.json records the verified release identity and private release directory. Existing data and public files are preserved. Failed downloads may be retried; a completed or interrupted extraction with a release directory cannot be repeated over that state. Keep any partial state for explicit operator recovery. A failed or incomplete activation can continue with the same setup authorization and matching configuration. Remove the bootstrap from public access after completion.

## Activate the verified release

In the second form, enter the setup authorization again, the one-time central enrollment key (leave empty when recovering an already persisted runtime credential), and connection details for a new empty MySQL 8.4 database. The database and two non-root accounts must be provisioned by the authorized hosting operator. Use distinct accounts: runtime SELECT on migration/installation tables and scoped DML for application tables; migration account may perform DDL only on this dedicated database. For remote MySQL provide an absolute readable trusted CA path; localhost uses the MySQL Unix socket. Enter the local sender address and SMTPS DSN. No credentials for the migration account are written to disk.

Setup validates the effective production configuration, the accounts and database identity, and records the exact runtime configuration in a private mode-0600 .env (atomic exclusive creation; no replacement). It enrolls or recovers using the existing central runtime license manager. Only after a valid domain-bound certificate does it reserve the database and invoke the existing immutable migrations. A private activation record ties retries to the same staged root, database server UUID/name and configuration. A dedicated setup reservation row (only the migration account needs access) prevents a second installation from adopting a nonempty database; an empty reservation table left by interrupted DDL can be completed when no other tables exist. Never manually clear a reservation to reinstall. No schema or user data is deleted. A changed DB or runtime config requires operator recovery; ordinary interrupted license/migration attempts can resume unchanged. Explicitly denied or expired runtime licenses cannot install.

After migration, setup verifies schema readiness through the runtime account, built assets, SMTP configuration (not mail delivery), and a valid runtime certificate. It closes the setup transaction with a private activated.json marker. The successful authorized response displays the exact staged public directory. Configure the registered HTTPS Apache virtual host DocumentRoot to that public directory using the production routing and private-root restrictions described in [scaffold installation](scaffold-installation.md). Remove the old bootstrap from public access and check /health/ready. This explicit hosting configuration step is required because the installer cannot safely modify arbitrary shared-host Apache configuration. Do not copy the private application root into a public directory. Use the existing worker schedule and verified-account owner promotion procedure.

## Verification and boundaries

CI builds a signed package and standalone installer, verifies HTTPS download and setup authorization, then exercises the activation transaction with real disposable MySQL 8.4 and a signed synthetic runtime authority. It checks refusal of unrelated existing data, rejection before migrations on license denial, private runtime credentials, recovery via the persisted credential, checksummed schema readiness and replay protection. A separate loopback-only Docker Apache fixture executes the generated installer using actual HTTP and verified HTTPS requests under the web service account on PHP 8.4/8.5. It checks response security headers, host/origin/form restrictions, refusal of forwarded HTTPS on plaintext, preservation of existing files, private stage ownership and permissions, replay refusal and inaccessible private paths. Downloads come from a static HTTPS vhost inside the same network-disabled container. This qualifies the first browser staging step only. The request harness additionally supplies synthetic PHP server variables in tests; the synthetic runtime authority is injected in a direct test of the activation class and is not HTTP-configurable. The actual central client and Apache runtime gates are independently covered by the existing isolated HTTPS smoke suite.

No production artifact publication, real enrollment/payment, automatic Apache reconfiguration, deployment, or GEMVC Core v6 work is introduced. Validate a real hosted pilot and owner/worker setup separately.
