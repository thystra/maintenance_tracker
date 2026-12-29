# Releasing

This is the step-by-step process for publishing a new version of Maintenance
Tracker. It assumes you work in a clone of the Forgejo repository with the
`forgejo` remote; adjust the remote name if yours is called `origin`.

The app version (for example `0.2.0`) must agree across `appinfo/info.xml`,
`Application::APP_VERSION`, `package.json` and both root versions in
`package-lock.json`. In addition, each release needs:

- `<version>` in `appinfo/info.xml`
- a `## [0.2.0] - YYYY-MM-DD` section in `CHANGELOG.md`
- the git tag `v0.2.0`

The release workflow refuses to publish if they differ.

## One-time setup

### 1. Sign tags with your SSH key

Git can sign tags with the SSH key you already use for pushing.

```bash
git config --global gpg.format ssh
git config --global user.signingkey ~/.ssh/id_ed25519.pub   # your public key
git config --global tag.gpgSign true                         # sign every annotated tag
```

To let `git tag -v` verify signatures locally, list trusted keys:

```bash
echo "alan@argentwolf.org $(cat ~/.ssh/id_ed25519.pub)" >> ~/.ssh/allowed_signers
git config --global gpg.ssh.allowedSignersFile ~/.ssh/allowed_signers
```

In Forgejo, open **Settings → SSH / GPG Keys** and make sure the same key is
listed and verified; Forgejo then shows tags and commits signed with it as
verified.

### 2. Get an App Store certificate and signing key

The Nextcloud App Store identifies the app by a certificate issued by Nextcloud.

1. Create a private key and a certificate request. Keep the key secret and back
   it up somewhere safe; it cannot be recovered.

   ```bash
   mkdir -p ~/.nextcloud/certificates && cd ~/.nextcloud/certificates
   openssl req -nodes -newkey rsa:4096 -keyout maintenance_tracker.key \
     -out maintenance_tracker.csr -subj "/CN=maintenance_tracker"
   ```

2. Request the certificate by opening a pull request with the `.csr` file at
   <https://github.com/nextcloud/app-certificate-requests>, following that
   repository's instructions. You receive `maintenance_tracker.crt`.
3. Register the app at <https://apps.nextcloud.com/developer/apps/new>. The form
   asks for the certificate and for a signature of the app id:

   ```bash
   echo -n "maintenance_tracker" | openssl dgst -sha512 \
     -sign ~/.nextcloud/certificates/maintenance_tracker.key | openssl base64
   ```

See Nextcloud's [publishing](https://docs.nextcloud.com/server/stable/developer_manual/app_publishing_maintenance/publishing.html)
and [code signing](https://docs.nextcloud.com/server/stable/developer_manual/app_publishing_maintenance/code_signing.html)
documentation for details.

### 3. Add secrets and the App Store publish switch to Forgejo

In the Forgejo repository open **Settings → Actions → Secrets → Add secret**
for each of these (three separate secrets; do not reuse values):

| Secret | Value | Purpose |
| --- | --- | --- |
| `APP_SIGNING_KEY` | Full PEM of `maintenance_tracker.key`, including the `BEGIN`/`END` lines | Builds `maintenance_tracker.tar.gz.sig` for the App Store |
| `RELEASE_TOKEN` | Optional Forgejo personal access token with *repository: read and write* | Only if the job token returns `403` creating the Forgejo release |
| `APPSTORE_TOKEN` | Token from [apps.nextcloud.com](https://apps.nextcloud.com) (account → API token; GitHub-login accounts must use a token) | Authenticates `POST /api/v1/apps/releases` |
| `GH_RELEASE_TOKEN` | GitHub fine-grained personal access token for `thystra/maintenance_tracker` with *Contents: read and write* (see below) | Creates the public GitHub release and uploads the same assets |

Without `APP_SIGNING_KEY` the release workflow still creates the Forgejo
release, but the archive has no `.sig` and cannot be submitted to the App
Store.

Public release downloads come from the GitHub mirror
<https://github.com/thystra/maintenance_tracker>. Forgejo pushes every branch
and tag there with its push mirror. `GH_RELEASE_TOKEN` is required: the
workflow checks for it before creating any release and fails if it is missing.

To create it, sign in to GitHub as `thystra`, open **Settings → Developer
settings → Personal access tokens → Fine-grained tokens → Generate new token**,
and set:

- **Resource owner:** `thystra`;
- **Repository access:** *Only select repositories* → `thystra/maintenance_tracker`;
- **Permissions → Repository permissions → Contents:** *Read and write*
  (Metadata read is added automatically);
- an expiry you will renew before it passes.

Then add it in Forgejo under **Settings → Actions → Secrets → Add secret** as
`GH_RELEASE_TOKEN`. Never commit it or paste it into logs or issues.

Forgejo rejects secret names beginning with `GITHUB_`/`GITEA_`/`FORGEJO_`, so this secret is named `GH_RELEASE_TOKEN`.

App Store publish from the workflow is **off by default**. After the secrets
above are in place, also add a repository **variable** (not a secret) under
**Settings → Actions → Variables**:

- **Name:** `APPSTORE_PUBLISH`
- **Value:** `true` only when you want a `v*` tag push to also submit the
  release to the App Store automatically.

Leave `APPSTORE_PUBLISH` unset (or set it to anything other than `true`) to
publish the Forgejo and GitHub releases without submitting to the App Store.
The publish step requires *both*
`APPSTORE_PUBLISH=true` *and* a non-empty `APPSTORE_TOKEN`; if the variable is
true and the token is missing, the workflow fails rather than silently
skipping. Turn the variable back off after a release if you want the next tag
to publish the releases without submitting to the App Store.

## Each release

1. **Start a branch** from an up-to-date `main`:

   ```bash
   git switch main
   git pull forgejo main
   git switch -c release/0.2.0
   ```

2. **Bump the version.** Change `<version>` in `appinfo/info.xml`. In
   `CHANGELOG.md`, rename the `## [Unreleased]` heading to
   `## [0.2.0] - YYYY-MM-DD` with today's date, add a new empty
   `## [Unreleased]` section above it, and read through the entries so they
   describe what users get.

3. **Check locally** (see [development.md](development.md#checks) for the full
   list) and build the archive once to make sure it works:

   ```bash
   composer test
   npm run validate:project
   make appstore            # or: bash scripts/build-appstore.sh
   ```

4. **Commit and open a pull request:**

   ```bash
   git add appinfo/info.xml CHANGELOG.md
   git commit -m "Release 0.2.0"
   git push forgejo release/0.2.0
   ```

   Open the pull request in Forgejo, wait for CI to pass, and merge it.

5. **Tag the merged commit** and push the tag:

   ```bash
   git switch main
   git pull forgejo main
   git log -1 --oneline        # check this is the merged release commit
   git tag -s v0.2.0 -m "Maintenance Tracker 0.2.0"
   git tag -v v0.2.0           # optional: verify the signature
   git push forgejo v0.2.0
   ```

   Pushing the tag starts the **Release** workflow (`.forgejo/workflows/release.yml`).
   It checks that the tag matches the app version and that the changelog has a
   section for it, runs all checks, builds `maintenance_tracker.tar.gz`, signs
   it when `APP_SIGNING_KEY` is set, and creates a Forgejo release with the
   archive, its `.sha256`, and its `.sig`, using the changelog section as release
   notes. Versions below 1.0 are marked as pre-releases.

   It then publishes the **same byte-identical assets** as a GitHub release on
   `thystra/maintenance_tracker` for the same tag, with the same notes and
   pre-release flag. The tag reaches GitHub only through the push mirror, so the
   workflow first waits for `refs/tags/vX.Y.Z` to appear on GitHub (checking
   every 20 seconds for up to 15 minutes) and checks that it resolves to the
   tagged commit. It never creates a tag on GitHub, because the mirror would
   then conflict with it. If the tag does not show up in time, or points at a
   different commit, the job fails with an explanation; fix the mirror and retry
   with the manual dispatch below. Afterwards it checks that the GitHub archive
   downloads anonymously and matches the built archive's SHA-256.

   When the repository variable `APPSTORE_PUBLISH` is `true` and secret
   `APPSTORE_TOKEN` is set, it then submits that signed archive to the Nextcloud
   App Store (see step 6), using the GitHub download URL; otherwise App Store
   upload stays manual. The App Store step runs only after the GitHub release
   step succeeded.

   **Retrying a failed release without retagging:** after a workflow repair is
   merged, open Actions → Release → Run workflow, select branch `main`, and
   enter the existing tag (for example `v0.1.26`). The workflow validates that
   tag's version/changelog and main ancestry, then checks out its exact commit
   in `release-source`. Workflow tools come from the selected main commit;
   application bytes and archive timestamp come from the tag, not newer main.
   Never delete, move or re-push an existing version tag to retry a job.

   Manual dispatch defaults to **no App Store submission**. To submit on a
   manual retry, explicitly enable `publish_appstore` as well as repository
   variable `APPSTORE_PUBLISH=true`; the signing key and App Store token must
   both exist. This dispatch still creates/resumes the Forgejo release and the
   public GitHub release, waiting for the mirrored tag as above.
   Existing attachments are reused only when byte-identical; mismatched assets
   fail closed and are never deleted or replaced. If a release's application
   bytes genuinely need to change, make a new patch version and a new tag.

   For the failed `v0.1.26` toolchain run, dispatching from repaired main with
   tag `v0.1.26` is preferred: no application version bump is necessary. A new
   `v0.1.27` is an alternative only if intentionally releasing changed app code.

6. **Upload to the App Store.** The App Store must already have the app
   registered (one-time setup above). It downloads the archive over HTTPS,
   verifies the SHA-512 signature against your certificate, and reads version
   and compatibility from `appinfo/info.xml`.

   **Automatic (opt-in).** If `APPSTORE_PUBLISH=true` and `APPSTORE_TOKEN` are
   set, the Release workflow's final step runs
   `scripts/publish-appstore.sh` against
   `POST https://apps.nextcloud.com/api/v1/apps/releases` with the public
   GitHub asset URL
   (`https://github.com/thystra/maintenance_tracker/releases/download/vX.Y.Z/maintenance_tracker.tar.gz`)
   and the `.sig` file. Before submitting, it downloads that GitHub asset
   anonymously and checks that it is identical to the signed archive. Leave the
   variable unset to skip this step.

   **Manual UI.** At
   <https://apps.nextcloud.com/developer/apps/releases/new> enter:

   - **Download URL:** the link to `maintenance_tracker.tar.gz` on the GitHub
     release page, <https://github.com/thystra/maintenance_tracker/releases>
     (right-click the asset and copy the link);
   - **Signature:** the contents of `maintenance_tracker.tar.gz.sig`;
   - leave **Nightly** unchecked.

   **Manual API** (same payload the workflow uses):

   ```bash
   export APPSTORE_TOKEN='…'   # from apps.nextcloud.com account → API token
   bash scripts/publish-appstore.sh      --download "https://github.com/thystra/maintenance_tracker/releases/download/v0.2.0/maintenance_tracker.tar.gz"      --signature build/artifacts/maintenance_tracker.tar.gz.sig
   ```

   Use `--dry-run` to print the request without submitting. Do not point the
   download URL at a private or authentication-gated link; the App Store
   fetches it anonymously.

7. **Add the new tag to the upgrade test.** In `.forgejo/workflows/ci.yml`,
   update the `NC_UPGRADE_FROM` line so it holds the tag you just pushed plus the
   oldest supported release (see
   [development.md](development.md#upgrade-policy)), for example
   `NC_UPGRADE_FROM: 'v1.0.0 v1.2.0'`. Replace the previous latest tag rather
   than appending. On the first release, the tag replaces `6fc011d` unless
   upgrades from v0.1.10 are still supported. Commit it
   as its own pull request; it is a one-line change. CI already tests the newest
   tag automatically, so this only keeps the list honest.

## The archive

`make appstore` (or `bash scripts/build-appstore.sh`) writes
`build/artifacts/maintenance_tracker.tar.gz` and `.sha256`. It contains a single
top-level `maintenance_tracker/` directory with only the git-tracked runtime
files: `appinfo`, `lib`, `templates`, `img`, `js`, `css`, `l10n`, `profiles`,
`schemas`, `fitment/core-v1.json`, `openapi.json`, `LICENSE`, `README.md`, and
`CHANGELOG.md`. Sources, tests, documentation, and tooling are left out. The app
has no runtime Composer dependencies, so no `vendor/` directory is included.

The build is reproducible: entries are sorted, owned by `0:0`, and stamped with
the time of the last commit (override with `SOURCE_DATE_EPOCH`), so building the
same commit twice gives the same checksum. It refuses to run while runtime files
have uncommitted changes.

### Signing

- **Release signature (required by the App Store).** With
  `APP_SIGNING_KEY=/path/to/maintenance_tracker.key`, the script also writes
  `maintenance_tracker.tar.gz.sig`, equivalent to

  ```bash
  openssl dgst -sha512 -sign maintenance_tracker.key maintenance_tracker.tar.gz | openssl base64 -A
  ```

  This is the signature you paste when uploading a release.

- **Code signing (optional).** Nextcloud can also check every file of an
  installed app against an `appinfo/signature.json` made with
  `occ integrity:sign-app`. The App Store does not require it, and an app
  without `signature.json` is simply not checked. To include it, run the build on
  a machine with a Nextcloud installation and set:

  ```bash
  APP_SIGNING_KEY=~/.nextcloud/certificates/maintenance_tracker.key \
  APP_SIGNING_CERT=~/.nextcloud/certificates/maintenance_tracker.crt \
  NC_OCC="sudo -u www-data php /var/www/nextcloud/occ" \
  make appstore
  ```

  The script signs the staged files before packing them. Once an app ships
  `signature.json`, every later release must too, or administrators see
  integrity warnings after an upgrade from a signed version. The Forgejo
  workflow does not do code signing.

### Installing an archive by hand

```bash
tar -xzf maintenance_tracker.tar.gz -C /path/to/nextcloud/custom_apps
chown -R www-data:www-data /path/to/nextcloud/custom_apps/maintenance_tracker
sudo -u www-data php occ app:enable maintenance_tracker   # or occ upgrade for an update
```

## Release toolchain qualification

The workflow deliberately separates the existing digest-pinned, qualified Node
image (Node 24, npm and Python for frontend/validator checks) from the qualified
PHP 8.5 image (Composer, OpenAPI, packaging and signing). The PHP image includes
only the Node executable for Actions: it does not include npm or Python. No
mutable image tags or package-manager bootstrap are used. The released app
supports PHP 8.4 through 8.5; the minimum is PHP 8.4. The minimum will be raised to PHP 8.5
when Nextcloud 33 support is dropped after February 17, 2027. Both jobs fail early
with explicit command checks; PHP extensions and GNU tar are checked too.

`tests/release-workflow-selftest.sh` tests tag/ref safety in the Node job;
its `php` mode tests new/resumed/mismatched Forgejo and GitHub assets, waiting
for the mirrored tag, and App Store payloads with a mock curl transport, never a
real publisher or secret. Local qualification
also signs a disposable archive with a throwaway key and verifies its SHA-512
signature. This does not prove live tokens, repository permissions or App Store
registration, which remain publication-time gates. Optional `occ` code signing
still requires a separate certificate/Nextcloud installation and is not performed
by this workflow.
