# SH-06B — standalone browser installer (download and staging)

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

Replace the placeholder arguments before running. Upload the generated file as install.php in the dedicated bootstrap DocumentRoot, readable by the PHP identity. Open its registered HTTPS origin at /install.php and enter the setup authorization. No selectable URL, filesystem path or key is accepted by the browser. The form posts from the exact registered Origin; the token is never echoed, put into a cookie, URL, log or setup state.

The bootstrap locks a mode-0700 sibling directory named fonitas-setup-<origin hash>, obtains the manifest and detached signature over verified HTTPS (no redirects/proxy), verifies the pinned version/commit, downloads the exact bounded archive and stages using the existing extractor. The private staged.json records the verified release identity and private release directory. Existing data and public files are preserved. Failed downloads may be retried; a completed or interrupted extraction with a release directory cannot be repeated over that state. Keep any partial state for explicit operator recovery. Remove the bootstrap from public access when no longer needed.

## Boundaries and next slice

A staged release is intentionally not an installed or activated application. The next slice must use the recorded private stage for a dedicated authorized setup transaction, perform domain/license enrollment with the existing runtime manager, configure MySQL with distinct runtime/migration credentials, apply the existing checksummed migrations and validate readiness, then close the bootstrap and configure Apache's public root. Do not serve the private stage, write secrets under DocumentRoot, or make normal CLI operations browser-callable. No arbitrary FTP/shared-host layout, real DNS/payment action, live download hosting, or production signing key is introduced.

CI generates an actual signed package and standalone installer and tests it against a synthetic HTTPS release server. It validates authorization, host/origin restrictions, rejection of forwarded-only HTTPS, TLS trust rejection, pinned version, refusal to overwrite a public site, staging and replay safety on PHP 8.4/8.5. The request harness supplies synthetic PHP server variables only in tests; it is not included in the deployed artifact.
