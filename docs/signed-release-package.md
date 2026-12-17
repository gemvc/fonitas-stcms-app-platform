# SH-06B — signed release package (first slice)

The package contains the locked production Composer dependencies, runtime PHP, migrations, Twig, and prebuilt Vite assets. No Composer or Node process is required on the installation host. This slice implements the distribution format and safe extraction. It does not expose a browser setup endpoint, create database credentials, enroll an installation, publish a release or provision a production signing key.

## Release format v1

- `manifest.json`: exact UTF-8 bytes signed by Ed25519; fields in order: format (1), version, commit (40 lowercase hex), archive (fixed fonitas-selfhosted.zip), bytes, sha256.
- `manifest.sig`: raw 64-byte detached signature.
- `fonitas-selfhosted.zip`: regular files only, no directory or symlink entries. Paths are limited to runtime directories and the built public entry point and assets. The release key must be pinned in the eventual trusted standalone installer and distributed independently of the manifest. Runtime license signing remains a separate key/contract.
- Package integrity does not imply upgrade authorization. The future installer must also enforce expected release/version, prevent rollback, bind the setup to the registered HTTPS origin, protect setup authorization, and verify enrollment before migrations. No arbitrary download URLs or key discovery from a package are part of this format.

Build from a clean checkout after `composer install --no-dev --no-plugins --no-scripts --optimize-autoloader` and `npm ci && npm run build`. The builder reads a 32-byte Ed25519 signing seed encoded as 64 lowercase hex characters via STDIN. Never place a real seed in command arguments, workflow logs, the source tree, or the release. Production signing and hosting are separate deployment decisions. CI signs with a public fixture key and never publishes artifacts.

The standalone PHP verifier requires sodium and ZIP. It verifies signature, archive digest and size before staging, bounds extraction, denies traversal/symlinks/duplicate paths and uses exclusive creation in a fresh private directory (0700 parent owned by the installer account). Input files must be downloaded into installer-controlled private storage. Stage and archive must remain outside Apache DocumentRoot. The returned stage is not a live installation; no existing install, database or configuration is overwritten. The future setup flow owns activation, recovery and promotion into a safe production layout.

Tests build the actual release on PHP 8.4 and 8.5 and exercise the real archive, invalid signatures and key, altered archives, signed unsafe entries, and preservation of pre-existing private data.
