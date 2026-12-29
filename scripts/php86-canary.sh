#!/usr/bin/env bash

# SPDX-FileCopyrightText: 2026 Alan Johnson
# SPDX-License-Identifier: AGPL-3.0-or-later

# Informational PHP 8.6 canary for the PHP checks (composer test).
#
# Nextcloud 35 does not support PHP 8.6: lib/versioncheck.php of 35.0.x
# refuses PHP >= 8.6, and the Nextcloud wiki lists 8.3, 8.4 and 8.5 for 35.
# The Nextcloud integration matrix therefore cannot run on PHP 8.6, and
# appinfo/info.xml keeps php max-version 8.5. This canary only runs the
# app's own PHP lint and unit tests on PHP 8.6, so incompatibilities show up
# early. CI runs it with continue-on-error, so a failure is reported but
# never blocks a pull request.
#
# No qualified PHP 8.6 CI image is published yet, so the job builds the same
# ci/images/php/Dockerfile locally on the runner's isolated Docker daemon and
# never pushes it. Once a qualified ci-php 8.6 image exists, the canary can
# become a normal pinned matrix entry of the php job.
#
# The runner's Docker daemon is separate from the job container, so the
# checkout is copied in with docker cp (as the Nextcloud harness does)
# instead of bind-mounted.

set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# Reviewed upstream multi-platform identity: php:8.6.1-nts-bookworm.
# The default php:8.6-cli images are ZTS builds; use the NTS variant.
php86_base="${PHP86_CANARY_BASE:-php:8.6.1-nts-bookworm@sha256:cbb8f3803a71d38d6b6075247df00b982eefdeae8ff8e40e755fda85e14c4ae1}"
run_id="$(printf '%s-%s-%s' "${GITHUB_RUN_ID:-local}" "${GITHUB_JOB:-job}" "$$" | tr -c 'a-zA-Z0-9-' '-')"
image="mt-php86-canary-${run_id}"
container="mt-php86-canary-${run_id}"
label="org.argentwolf.maintenance-tracker.php86-canary=${run_id}"

cleanup() {
	docker rm --force "$container" >/dev/null 2>&1 || true
	docker image rm "$image" >/dev/null 2>&1 || true
}
trap cleanup EXIT

command -v docker >/dev/null 2>&1 || { echo 'ERROR: docker is required.' >&2; exit 1; }
test -n "${DOCKER_HOST:-}" || echo 'NOTE: DOCKER_HOST is not set; using the local Docker daemon.'

echo "Building the PHP 8.6 canary image from ${php86_base}"
docker build \
	--file "$root/ci/images/php/Dockerfile" \
	--build-arg "PHP_BASE=$php86_base" \
	--build-arg PHP_SERIES=8.6 \
	--label "$label" \
	--tag "$image" \
	"$root/ci/images"

docker run --rm "$image" bash -ceu '
	actual="$(php -r "echo PHP_MAJOR_VERSION . chr(46) . PHP_MINOR_VERSION;")"
	test "$actual" = 8.6
	php -r '\''foreach (["dom", "libxml", "mbstring", "xml", "xmlwriter", "zip"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing PHP extension: {$ext}\\n"); exit(1); } }'\''
	composer --version
'

docker create --name "$container" --label "$label" --workdir /w "$image" sleep infinity >/dev/null
docker start "$container" >/dev/null

# Copy tracked files only, so local vendor/ or node_modules/ never leak in.
git -C "$root" ls-files -z | tar -C "$root" --null --files-from=- -cf - \
	| docker cp - "$container:/w"

set +e
docker exec --workdir /w "$container" bash -ceu '
	php --version
	composer install --no-interaction --no-progress --prefer-dist
	composer test
'
status=$?
set -e
if [ "$status" -ne 0 ]; then
	echo "PHP 8.6 canary: composer test failed (exit ${status}). Informational only." >&2
	exit "$status"
fi
echo 'PHP 8.6 canary: composer test passed.'
