# Maintenance Tracker CI images

Routine Forgejo CI should not spend runner time reconstructing the same PHP and
Docker-client toolchains on every run. These definitions build project-owned CI
images that are qualified separately, published to the Forgejo container
registry, and then pinned by immutable registry digest in routine workflows.

The images contain toolchains only. Application dependencies remain owned by
`composer.lock` and `package-lock.json` and continue to be installed from the
checked-out repository during CI.

## Shared PHP images

The PHP 8.5 CI and release jobs, and the informational PHP 8.6 canary, use the
shared images built, qualified and published by
[alan/ci-images](https://forgejo.argentwolf.org/alan/ci-images). Update those
images in that repository, copy the published entries from its
`qualified-images.json` into this directory's `qualified-images.json`, and pin
the same digests in the workflows. Their source revisions refer to
`alan/ci-images`, not to this repository.

The Nextcloud integration harness image is still built and published by this
repository as described below. The PHP definition under `php/` can still
build a project-owned PHP image, but no workflow consumes that image now.

## Images

- Legacy project-owned `ci-php:8.5-v2` — PHP 8.5, required PHP extensions including `ext-zip` and
  `ext-mbstring`, Composer, Git, and the minimal Node runtime required by
  Forgejo JavaScript actions. The PHP 8.2 image is no longer built or used
  since the minimum PHP version was raised to 8.4. PHP 8.4 is covered by the
  official Nextcloud 33 images. The minimum PHP version will be raised to 8.5
  when Nextcloud 33 support is dropped after February 17, 2027.
- `ci-nextcloud:v1` — Node 24 plus the Docker client used by the disposable
  Nextcloud integration harness. It does not start a Docker daemon; jobs still
  use the isolated runner-provided `DOCKER_HOST` transport.

The upstream image references in `scripts/build-ci-images.sh` are pinned to
reviewed multi-platform index digests. Updating one is an explicit toolchain
change requiring rebuild and requalification.

## Build and qualify locally

From a clean repository checkout:

```bash
bash scripts/build-ci-images.sh
```

The script builds all three images and runs their self-tests. No registry
mutation occurs unless `--push` is supplied.

## Publish to Forgejo

Authenticate interactively with a Forgejo personal access token that is allowed
to publish packages for the `alan` owner. Do not store the token in this
repository or command history.

```bash
docker login forgejo.argentwolf.org
bash scripts/build-ci-images.sh --push
```

When qualifying only a new PHP image generation, use the narrower mode so an
unchanged Nextcloud discovery tag is not rebuilt or republished:

```bash
bash scripts/build-ci-images.sh --php-only --push
```

The image names are nested under the repository name so Forgejo can associate
them with this repository:

```text
forgejo.argentwolf.org/alan/maintenance_tracker_for_nextcloud/ci-php:8.5-v2
forgejo.argentwolf.org/alan/maintenance_tracker_for_nextcloud/ci-nextcloud:v1
```

After publication, capture the `RepoDigests` printed by the script. Routine CI
must consume those `@sha256:...` identities, not merely the mutable tags. The
machine-readable authority for the currently qualified set is
`ci/images/qualified-images.json`; the normal workflow is validated against it.


### Qualified identities

The PHP v2 images add `ext-zip`/`ZipArchive` so ZIP-backed application tests run
in the supported PHP lane. Each qualified image records its own source
revision because toolchain generations can be advanced independently; the
unchanged Nextcloud v1 harness therefore retains its original build provenance.

| Toolchain | Mutable discovery tag | Immutable routine-CI identity | Build source revision |
| --- | --- | --- | --- |
| PHP 8.5 (shared) | `forgejo.argentwolf.org/alan/ci-images/ci-php:8.5-v1` | `forgejo.argentwolf.org/alan/ci-images/ci-php@sha256:dd670eb2622646146354b2f98a07188043fc1ab4525341f9f74e493e2d668847` | `e421fbf2b816b23f685052806596e536f4e64056` |
| PHP 8.6 canary (shared) | `forgejo.argentwolf.org/alan/ci-images/ci-php:8.6-v1` | `forgejo.argentwolf.org/alan/ci-images/ci-php@sha256:86f977a403efab38154713c879f4da6ef81eb01c4caa19f226f5b5d2a8ea44e1` | `e421fbf2b816b23f685052806596e536f4e64056` |
| Nextcloud harness | `forgejo.argentwolf.org/alan/maintenance_tracker_for_nextcloud/ci-nextcloud:v1` | `forgejo.argentwolf.org/alan/maintenance_tracker_for_nextcloud/ci-nextcloud@sha256:3eea2dd55afb6004f7d8721a5c9e497cccc1e53ce476e997706aa9222d885d2c` | `4ac2406a87aa4070ed50e3e8164b593699f4d470` |

The shared PHP images were built and published by
[ci-images run 1](https://forgejo.argentwolf.org/alan/ci-images/actions/runs/1).
Do not edit `qualified-images.json` to point at a new digest until the
corresponding image definition has been built, self-tested, published, and its
registry digest has been observed. Tags are convenient discovery labels, not CI
authority.

Publishing is intentionally separate from pull-request execution. Forgejo
pull-request tokens are read-only, and registry publication is a maintainer
operation rather than something untrusted PR code may perform.
