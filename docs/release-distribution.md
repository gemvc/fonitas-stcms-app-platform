# Prepare and distribute a signed Selfhosted release

The production distribution workflow is deliberately separate from ordinary pull-request CI. It produces a signed release bundle for the operator. It does not publish to a web server, create a GitHub Release, generate installation credentials or deploy an application.

## One-time release signing setup

Use an Ed25519 key dedicated to release distribution, separate from the central runtime license signing key. Generate a random 32-byte seed on a trusted offline machine; store a protected backup. Do not copy the seed into chat, Git, command arguments, workflow inputs, or any release asset. For example, on a private trusted directory:

```bash
umask 077
(set -C; openssl rand -hex 32 > fonitas-release-seed.hex)
php -r '$seed=hex2bin(trim(fgets(STDIN)));echo bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))),PHP_EOL;' < fonitas-release-seed.hex
```

Record the derived public key through an independent trusted channel. In GitHub create the protected environment `selfhosted-release`, restrict deployments to the main branch and enable required reviewers when supported. Set its secret `FONITAS_RELEASE_SIGNING_SEED` to the 64 lowercase hex characters from the private file and environment variable `FONITAS_RELEASE_PUBLIC_KEY` to the independently derived 64-character public key. Configure and review the environment before triggering a signing run. The ordinary CI fixture key is public and the release signer rejects its seed. A key rotation requires generating installers pinned to the new trusted public key; never accept a replacement key from the artifact itself.

## Prepare a release bundle

1. Merge the reviewed release code. Wait for successful **push** runs of both Scaffold CI and Selfhosted release package on the exact current main commit.
2. On Actions → Prepare signed Selfhosted release → Run workflow, select main, enter the exact 40-character current main SHA and a new version such as 0.1.0-rc.1 (or a stable semantic version).
3. The workflow checks both successful runs, builds production dependencies and Vite assets in a job without signing credentials, and uploads an unsigned internal artifact for one day. The separate signing job uses only the reviewed signer and verifier plus that artifact, matches the expected version/commit and pinned public key, and validates the archive with the actual installer staging rules. It does not run code extracted from the package or install application dependencies.
4. Download the `signed-selfhosted-VERSION-COMMIT` artifact (30-day retention). It contains exactly `manifest.json`, `manifest.sig`, `fonitas-selfhosted.zip`. Never distribute the unsigned intermediate artifact. Keep an immutable backup of the signed files and record version, commit, SHA-256 and signing key fingerprint. Use a new version for changed contents; never overwrite a published version.

Verify locally from the trusted source checkout before upload:

```bash
php tools/verify-release.php VERSION COMMIT PUBLIC_KEY_HEX /private/path/to/signed-bundle
```

## Artifact hosting and installer generation

Publish the three signed files at a preapproved immutable HTTPS release directory (for example https://releases.example.com/selfhosted/0.1.0-rc.1). The URLs must return the actual file bytes with status 200 and verified TLS, without redirection, authentication cookies, or content transformation. Ordinary GitHub release asset download links redirect and are not directly suitable for the existing installer transport. The Actions artifact is an operator transfer bundle, not an installer URL. No host is assumed by this workflow.

Before generating any installer, run the hosted-release readiness probe from a trusted operator machine using PHP 8.4/8.5 with cURL, sodium and ZIP:

```bash
php tools/check-release-host.php "$release_base" "$release_version" "$release_commit" "$release_public_key"
```

Set the variables to the approved HTTPS release directory and independently pinned version, commit and public key. Unlike the local bundle verification, this command downloads the three published files over the same direct HTTPS transport used by the generated installer and performs its actual signature, digest, size and safe-extraction checks. It reports the version, commit and SHA-256 on success and exits nonzero on failure. Compare that digest to the previously verified operator bundle. It creates a private randomly named temporary probe directory and removes it on normal completion, including handled failures; an abrupt process or host termination can leave private scratch files for operator cleanup. Allow space for both the bounded archive and extracted package. Run from a representative hosting network as well when possible. This is a package availability and integrity check, not a MySQL, SMTP, central enrollment or hosted-site acceptance test. No setup token or central credential is required.

Generate a separate single-file browser installer from the exact trusted source checkout using the independently pinned public key, signed version/commit and approved release directory. Follow [browser installer](browser-installer.md) for private setup authorization, domain/license enrollment, MySQL and Apache cutover. The enrollment key and local setup token remain separate.

## Isolated verification

The existing PHP 8.4/8.5 package CI additionally builds an unsigned bundle, rejects wrong signing key, commit and tampered archive, rejects the known fixture seed, signs with an ephemeral test key, validates extraction and verifies the expected signed version. It does not access the release environment or upload a production artifact. The production workflow is manually dispatched only after provisioning the protected release environment. No live artifact hosting or hosted pilot is performed by CI.
