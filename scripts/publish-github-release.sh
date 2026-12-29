#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Alan Johnson
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Publish the Forgejo release assets (archive, .sha256, .sig) as a GitHub release
# on the public mirror thystra/maintenance_tracker, for the same tag.
#
# The tag reaches GitHub only through Forgejo's push mirror. This script waits
# (bounded) until GitHub has refs/tags/$TAG and checks that it resolves to the
# expected commit. It never creates, moves or deletes a tag: the release is
# created only for the tag the mirror pushed, so GitHub never has to make one.
#
# Resume safely: an existing release and byte-identical assets are reused;
# mismatches fail closed. Nothing is ever deleted or replaced.
#
# Finally it checks that the public archive downloads anonymously and matches
# the local archive's SHA-256, because the App Store fetches it anonymously.
#
# Required env: GH_RELEASE_TOKEN, TAG, VERSION, COMMIT
# Optional env: ARTIFACT_DIR (build/artifacts), GITHUB_REPOSITORY_SLUG
#               (thystra/maintenance_tracker), MT_GITHUB_API_URL,
#               MT_GITHUB_UPLOAD_URL, MT_GITHUB_WEB_URL (self-test only),
#               GITHUB_TAG_WAIT_SECONDS (900),
#               GITHUB_TAG_POLL_SECONDS (20)
# shellcheck disable=SC2016 # PHP variables are intentionally single-quoted.
set -euo pipefail
: "${GH_RELEASE_TOKEN:?GH_RELEASE_TOKEN is required to publish the GitHub release.}"
: "${TAG:?}" "${VERSION:?}" "${COMMIT:?}"
[[ "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] && [ "$TAG" = "v$VERSION" ] || { echo 'Tag must be vMAJOR.MINOR.PATCH and match the version.' >&2; exit 2; }
[[ "$COMMIT" =~ ^[0-9a-f]{40}$ ]] || { echo 'COMMIT must be a full 40-character commit SHA.' >&2; exit 2; }
slug="${GITHUB_REPOSITORY_SLUG:-thystra/maintenance_tracker}"
[[ "$slug" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo 'Invalid GitHub repository slug.' >&2; exit 2; }
# Do not read GITHUB_API_URL / GITHUB_SERVER_URL: Forgejo Actions sets those to
# the Forgejo instance. Overrides exist only for the mock self-test.
api="${MT_GITHUB_API_URL:-https://api.github.com}"
uploads="${MT_GITHUB_UPLOAD_URL:-https://uploads.github.com}"
web="${MT_GITHUB_WEB_URL:-https://github.com}"
wait_seconds="${GITHUB_TAG_WAIT_SECONDS:-900}"
poll_seconds="${GITHUB_TAG_POLL_SECONDS:-20}"
[[ "$wait_seconds" =~ ^[0-9]+$ ]] && [[ "$poll_seconds" =~ ^[0-9]+$ ]] && [ "$poll_seconds" -ge 1 ] || { echo 'Wait and poll intervals must be whole seconds.' >&2; exit 2; }

# The workflow uses the relative default. Resolve it before any subshell changes
# directory, because later steps still read files from this path.
artifact_input="${ARTIFACT_DIR:-build/artifacts}"
if [ ! -d "$artifact_input" ] || ! artifacts="$(CDPATH='' cd -- "$artifact_input" && pwd)"; then
	echo "Artifacts directory not found or not accessible: $artifact_input" >&2
	exit 2
fi
archive=maintenance_tracker.tar.gz
files=("$archive" "$archive.sha256")
[ ! -f "$artifacts/$archive.sig" ] || files+=("$archive.sig")
(cd "$artifacts" && sha256sum -c "$archive.sha256")
for file in "${files[@]}"; do test -f "$artifacts/$file"; done

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
gh_api() { # gh_api METHOD PATH OUTFILE [extra curl args...] -> prints HTTP status
	curl -sS -o "$3" -w '%{http_code}' -X "$1" \
		-H "Authorization: Bearer $GH_RELEASE_TOKEN" \
		-H 'Accept: application/vnd.github+json' \
		-H 'X-GitHub-Api-Version: 2022-11-28' \
		"${@:4}" "$api/repos/$slug$2"
}

# 1. Wait for the push mirror to put the tag on GitHub, and check its commit.
deadline=$((SECONDS + wait_seconds))
while :; do
	code="$(gh_api GET "/git/ref/tags/$TAG" "$tmp/ref.json")"
	case "$code" in
	200) break ;;
	404)
		if [ "$SECONDS" -ge "$deadline" ]; then
			echo "GitHub $slug still has no tag $TAG after ${wait_seconds}s. The Forgejo push mirror has not pushed it; check the mirror status in Forgejo (Settings -> Repository -> Mirror settings) and sync it, then retry with a manual dispatch of this workflow for $TAG. No tag was created on GitHub." >&2
			exit 1
		fi
		echo "Tag $TAG is not on GitHub $slug yet; waiting for the push mirror (${poll_seconds}s)."
		sleep "$poll_seconds"
		;;
	*) echo "Cannot inspect GitHub tag $TAG: HTTP $code" >&2; exit 1 ;;
	esac
done
# Peel annotated tags (possibly nested) to the commit they name.
for _ in 1 2 3 4 5; do
	read -r obj_type obj_sha < <(php -r '$d=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); $o=$d["object"]??[]; if(!is_string($o["type"]??null)||!preg_match("/^[0-9a-f]{40}$/",$o["sha"]??""))exit(1); echo $o["type"]," ",$o["sha"],"\n";' "$tmp/ref.json")
	[ "$obj_type" = tag ] || break
	code="$(gh_api GET "/git/tags/$obj_sha" "$tmp/ref.json")"
	[ "$code" = 200 ] || { echo "Cannot read GitHub tag object $obj_sha: HTTP $code" >&2; exit 1; }
done
[ "$obj_type" = commit ] || { echo "GitHub tag $TAG does not resolve to a commit." >&2; exit 1; }
[ "$obj_sha" = "$COMMIT" ] || { echo "GitHub tag $TAG points at $obj_sha, expected $COMMIT; refusing to publish." >&2; exit 1; }
echo "GitHub $slug has tag $TAG at $COMMIT."

# 2. Create or resume the GitHub release for that existing tag.
code="$(gh_api GET "/releases/tags/$TAG" "$tmp/release.json")"
case "$code" in
200) echo "Resuming existing GitHub release $TAG" ;;
404)
	notes="$(awk -v v="$VERSION" '$0 ~ "^## \\[" v "\\]" {on=1; next} /^## \[/ {on=0} on' CHANGELOG.md)"
	# tag_name names the tag the mirror already pushed; GitHub only creates a
	# missing tag, so this attaches the release to the mirrored tag.
	php -r 'echo json_encode(["tag_name"=>$argv[1],"name"=>$argv[1],"body"=>$argv[2],"draft"=>false,"prerelease"=>str_starts_with($argv[3],"0.")]);' "$TAG" "$notes" "$VERSION" > "$tmp/body.json"
	code="$(gh_api POST "/releases" "$tmp/release.json" -H 'Content-Type: application/json' --data-binary "@$tmp/body.json")"
	case "$code" in
	201) echo "Created GitHub release $TAG" ;;
	422)
		# Lost a race with another run: resume the release it created.
		code="$(gh_api GET "/releases/tags/$TAG" "$tmp/release.json")"
		[ "$code" = 200 ] || { echo "GitHub refused to create release $TAG and it cannot be read: HTTP $code" >&2; exit 1; }
		;;
	*) echo "Cannot create GitHub release $TAG: HTTP $code" >&2; cat "$tmp/release.json" >&2; exit 1 ;;
	esac
	;;
*) echo "Cannot inspect GitHub release $TAG: HTTP $code" >&2; exit 1 ;;
esac
id="$(php -r '$d=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if(($d["tag_name"]??null)!==$argv[2]||!is_int($d["id"]??null)||$d["id"]<1)exit(1); if(($d["draft"]??false)===true){fwrite(STDERR,"GitHub release is a draft; refusing to touch it.\n");exit(1);} echo $d["id"];' "$tmp/release.json" "$TAG")"

# 3. Attach missing assets; existing ones must be byte-identical.
list_assets() {
	code="$(gh_api GET "/releases/$id/assets?per_page=100" "$tmp/assets.json")"
	[ "$code" = 200 ] || { echo "Cannot list GitHub release assets: HTTP $code" >&2; exit 1; }
}
asset_state() { # prints "yes" or "no"; fails on duplicates
	php -r '$a=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if(!is_array($a))exit(1); $m=array_filter($a,fn($v)=>($v["name"]??null)===$argv[2]); if(count($m)>1)exit(1); echo count($m)?"yes":"no";' "$tmp/assets.json" "$1"
}
# Public download URL built locally; no token is sent.
fetch_public() {
	curl -sS -L --fail --proto '=https' --proto-redir '=https' "$web/$slug/releases/download/$TAG/$1" -o "$2"
}
for file in "${files[@]}"; do
	list_assets
	if [ "$(asset_state "$file")" = yes ]; then
		fetch_public "$file" "$tmp/existing" || { echo "Existing GitHub asset $file is not publicly downloadable." >&2; exit 1; }
		cmp -s "$tmp/existing" "$artifacts/$file" || { echo "Existing GitHub asset $file differs; refusing to overwrite it." >&2; exit 1; }
		echo "Already attached identical $file"
	else
		case "$file" in
		*.tar.gz) ctype=application/gzip ;;
		*) ctype=application/octet-stream ;;
		esac
		code="$(curl -sS -o "$tmp/upload.json" -w '%{http_code}' -X POST \
			-H "Authorization: Bearer $GH_RELEASE_TOKEN" \
			-H 'Accept: application/vnd.github+json' \
			-H 'X-GitHub-Api-Version: 2022-11-28' \
			-H "Content-Type: $ctype" \
			--data-binary "@$artifacts/$file" \
			"$uploads/repos/$slug/releases/$id/assets?name=$file")"
		if [ "$code" != 201 ]; then
			# Possibly uploaded concurrently; accept only if identical bytes exist now.
			list_assets
			if [ "$(asset_state "$file")" = yes ] && fetch_public "$file" "$tmp/existing" && cmp -s "$tmp/existing" "$artifacts/$file"; then
				echo "Already attached identical $file"
				continue
			fi
			echo "Cannot upload $file to the GitHub release: HTTP $code" >&2
			exit 1
		fi
		echo "Attached $file"
	fi
done

# 4. The App Store downloads anonymously; prove that works and matches.
fetch_public "$archive" "$tmp/public" || { echo "GitHub asset $archive is not anonymously downloadable." >&2; exit 1; }
cmp -s "$tmp/public" "$artifacts/$archive" || { echo "Public GitHub asset $archive differs from the built archive." >&2; exit 1; }
(cd "$tmp" && cp "$artifacts/$archive.sha256" . && mv public "$archive" && sha256sum -c "$archive.sha256")
for file in "${files[@]}"; do
	list_assets
	[ "$(asset_state "$file")" = yes ] || { echo "GitHub release $TAG is missing $file." >&2; exit 1; }
done
echo "GitHub release $TAG is public: $web/$slug/releases/download/$TAG/$archive"
