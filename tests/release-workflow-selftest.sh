#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Alan Johnson
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mode="${1:-frontend}"
if [ "$mode" = frontend ]; then
 python3 - "$root" <<'CHECK'
import json,sys
from pathlib import Path
root=Path(sys.argv[1]); s=(root/'.forgejo/workflows/release.yml').read_text()
images=json.loads((root/'ci/images/qualified-images.json').read_text())['images']
assert images['nextcloud']['reference'] in s and images['php82']['reference'] in s
assert 'workflow_dispatch:' in s and 'publish_appstore:' in s and 'default: false' in s
assert 'needs: frontend' in s and 'path: release-source' in s
assert 'ref: ${{ needs.frontend.outputs.commit }}' in s
assert 'RELEASE_TAG_INPUT: ${{ forgejo.event.inputs.tag }}' in s
assert "tag='${{" not in s
assert 'npm ci' in s.split('  release:',1)[0]
assert 'npm ci' not in s.split('  release:',1)[1]
assert "trap 'rm -f" in s
CHECK
 mkdir -p "$tmp/repo/appinfo"
 cd "$tmp/repo"
 git init -q
 printf '<info><version>1.2.3</version></info>\n' > appinfo/info.xml
 printf '## [1.2.3]\n\nTagged notes.\n' > CHANGELOG.md
 git add .
 git -c user.name=Fixture -c user.email=fixture@example.invalid -c commit.gpgSign=false commit -qm fixture
 commit="$(git rev-parse HEAD)"
 git -c tag.gpgSign=false tag v1.2.3
 git -c tag.gpgSign=false tag v1.2.4
 git update-ref refs/remotes/origin/main "$commit"
 export RELEASE_EVENT=workflow_dispatch WORKFLOW_REF=refs/heads/main RELEASE_TAG_INPUT=v1.2.3 GITHUB_OUTPUT="$tmp/output"
 bash "$root/scripts/resolve-release-tag.sh"
 grep -Fx "commit=$commit" "$tmp/output" >/dev/null
 [ "$(git rev-parse 'refs/tags/v1.2.3^{commit}')" = "$commit" ]
 RELEASE_TAG_INPUT='v1.2.3; touch injected' bash "$root/scripts/resolve-release-tag.sh" >"$tmp/rejected" 2>&1 && exit 1
 test ! -e injected
 RELEASE_TAG_INPUT=v1.2.4 bash "$root/scripts/resolve-release-tag.sh" >"$tmp/rejected" 2>&1 && exit 1
 WORKFLOW_REF=refs/heads/untrusted bash "$root/scripts/resolve-release-tag.sh" >"$tmp/rejected" 2>&1 && exit 1
 RELEASE_EVENT=push WORKFLOW_REF=refs/tags/v1.2.3 bash "$root/scripts/resolve-release-tag.sh"
 echo 'Release frontend/tag safety self-tests passed.'
 exit 0
fi
[ "$mode" = php ] || exit 2
mkdir -p "$tmp/bin" "$tmp/artifacts"
printf 'archive fixture\n' > "$tmp/artifacts/maintenance_tracker.tar.gz"
printf 'c2lnbmF0dXJl\n' > "$tmp/artifacts/maintenance_tracker.tar.gz.sig"
(cd "$tmp/artifacts" && sha256sum maintenance_tracker.tar.gz > maintenance_tracker.tar.gz.sha256)
cat > "$tmp/bin/curl" <<'CURL'
#!/usr/bin/env bash
set -euo pipefail
out=''; write=0; method=GET; url=''; follow=0
while [ $# -gt 0 ]; do
 case "$1" in
  -o) out="$2"; shift 2 ;;
  -w) write=1; shift 2 ;;
  -X) method="$2"; shift 2 ;;
  -L) follow=1; shift ;;
  -H|-F|-d) shift 2 ;;
  -sS|--fail-with-body) shift ;;
  https://*) url="$1"; shift ;;
  *) echo "Unexpected mock argument: $1" >&2; exit 2 ;;
 esac
done
printf '%s %s\n' "$method" "$url" >> "$MOCK_LOG"
status=200; body='{}'
case "$url" in
 */apps/releases) status="${MOCK_APPSTORE_STATUS:-201}" ;;
 */releases/tags/*)
  if [ "$MOCK_MODE" = new ]; then status=404
  elif [ "$MOCK_MODE" = denied ]; then status=403
  else body='{"id":42,"tag_name":"v1.2.3"}'; fi ;;
 */releases/42/assets) body='[]'
  if [ "$MOCK_MODE" != new ]; then body='[{"name":"maintenance_tracker.tar.gz"},{"name":"maintenance_tracker.tar.gz.sha256"},{"name":"maintenance_tracker.tar.gz.sig"}]'; fi ;;
 */releases/download/*)
  [ "$follow" = 1 ] || { echo "Public asset redirects must be followed." >&2; exit 22; }
  if [ "$MOCK_MODE" = mismatch ]; then printf 'different bytes\n' > "$out"
  else cp "$MOCK_ARTIFACTS/${url##*/}" "$out"; fi
  exit 0 ;;
 */releases) body='{"id":42,"tag_name":"v1.2.3"}' ;;
 */assets\?name=*) body='{"id":1}' ;;
 *) echo "Unexpected mock URL: $url" >&2; exit 2 ;;
esac
printf '%s' "$body" > "$out"
[ "$write" -eq 0 ] || printf '%s' "$status"
CURL
chmod +x "$tmp/bin/curl"
export PATH="$tmp/bin:$PATH" TOKEN=fixture-token API=https://forgejo.example.invalid/api/v1/repos/owner/app TAG=v1.2.3 VERSION=1.2.3 ARTIFACT_DIR="$tmp/artifacts" MOCK_ARTIFACTS="$tmp/artifacts" MOCK_LOG="$tmp/requests"
cd "$tmp"
printf '## [1.2.3]\n\nFixture notes.\n' > CHANGELOG.md
MOCK_MODE=new bash "$root/scripts/publish-forgejo-release.sh"
[ "$(grep -c '^POST ' "$MOCK_LOG")" = 4 ]
: > "$MOCK_LOG"
MOCK_MODE=resume bash "$root/scripts/publish-forgejo-release.sh"
if grep -q '^POST ' "$MOCK_LOG"; then exit 1; fi
: > "$MOCK_LOG"
MOCK_MODE=mismatch bash "$root/scripts/publish-forgejo-release.sh" > "$tmp/rejected" 2>&1 && exit 1
if grep -q '^POST ' "$MOCK_LOG"; then exit 1; fi
MOCK_MODE=denied bash "$root/scripts/publish-forgejo-release.sh" > "$tmp/rejected" 2>&1 && exit 1
export APPSTORE_TOKEN=fixture-token MOCK_MODE=new
bash "$root/scripts/publish-appstore.sh" --download https://forgejo.example.invalid/app.tar.gz --signature "$ARTIFACT_DIR/maintenance_tracker.tar.gz.sig" --dry-run
bash "$root/scripts/publish-appstore.sh" --download https://forgejo.example.invalid/app.tar.gz --signature "$ARTIFACT_DIR/maintenance_tracker.tar.gz.sig"
MOCK_APPSTORE_STATUS=403 bash "$root/scripts/publish-appstore.sh" --download https://forgejo.example.invalid/app.tar.gz --signature "$ARTIFACT_DIR/maintenance_tracker.tar.gz.sig" > "$tmp/rejected" 2>&1 && exit 1
echo 'Release publication self-tests passed (mock transport only).'

# --- GitHub release publication (mock transport only) ---
gh="$tmp/gh"
mkdir -p "$gh/uploaded"
cat > "$tmp/bin/curl" <<'CURL'
#!/usr/bin/env bash
# Mock GitHub API, uploads and public downloads. State lives in $GH.
set -euo pipefail
out=''; write=0; method=GET; url=''; follow=0; data=''; auth=0
while [ $# -gt 0 ]; do
 case "$1" in
  -o) out="$2"; shift 2 ;;
  -w) write=1; shift 2 ;;
  -X) method="$2"; shift 2 ;;
  -L) follow=1; shift ;;
  -H) [[ "$2" == Authorization:* ]] && auth=1; shift 2 ;;
  --data-binary) data="$2"; shift 2 ;;
  --proto|--proto-redir) shift 2 ;;
  -sS|--fail|--fail-with-body) shift ;;
  https://*) url="$1"; shift ;;
  *) echo "Unexpected mock argument: $1" >&2; exit 2 ;;
 esac
done
printf '%s %s auth=%s\n' "$method" "$url" "$auth" >> "$MOCK_LOG"
status=200; body='{}'
commit="$MOCK_COMMIT"; other=ffffffffffffffffffffffffffffffffffffffff
tagobj=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
case "$url" in
 https://api.github.com/repos/thystra/maintenance_tracker/git/ref/tags/v1.2.3)
  n=$(( $(cat "$GH/refcalls" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$GH/refcalls"
  if [ "$GH_MODE" = missing ] || { [ "$GH_MODE" = delayed ] && [ "$n" -lt 3 ]; }; then status=404; body='{"message":"Not Found"}'
  elif [ "$GH_MODE" = lightweight ]; then body="{\"ref\":\"refs/tags/v1.2.3\",\"object\":{\"type\":\"commit\",\"sha\":\"$commit\"}}"
  else body="{\"ref\":\"refs/tags/v1.2.3\",\"object\":{\"type\":\"tag\",\"sha\":\"$tagobj\"}}"; fi ;;
 https://api.github.com/repos/thystra/maintenance_tracker/git/tags/$tagobj)
  if [ "$GH_MODE" = wrongcommit ]; then body="{\"sha\":\"$tagobj\",\"object\":{\"type\":\"commit\",\"sha\":\"$other\"}}"
  else body="{\"sha\":\"$tagobj\",\"object\":{\"type\":\"commit\",\"sha\":\"$commit\"}}"; fi ;;
 https://api.github.com/repos/thystra/maintenance_tracker/releases/tags/v1.2.3)
  if [ -f "$GH/release" ]; then body="$(cat "$GH/release")"
  elif [ "$GH_MODE" = denied ]; then status=403; body='{"message":"denied"}'
  else status=404; body='{"message":"Not Found"}'; fi ;;
 https://api.github.com/repos/thystra/maintenance_tracker/releases)
  [ "$method" = POST ] || exit 2
  cp "${data#@}" "$GH/created-body.json"
  printf '{"id":77,"tag_name":"v1.2.3","draft":false}' > "$GH/release"
  status=201; body="$(cat "$GH/release")" ;;
 https://api.github.com/repos/thystra/maintenance_tracker/releases/77/assets\?per_page=100)
  body='['; sep=''
  for f in "$GH/uploaded"/*; do [ -e "$f" ] || continue; body="$body$sep{\"name\":\"$(basename "$f")\"}"; sep=','; done
  body="$body]" ;;
 https://uploads.github.com/repos/thystra/maintenance_tracker/releases/77/assets\?name=*)
  [ "$method" = POST ] || exit 2
  cp "${data#@}" "$GH/uploaded/${url##*name=}"
  status=201; body='{"id":1}' ;;
 https://github.com/thystra/maintenance_tracker/releases/download/v1.2.3/*)
  [ "$follow" = 1 ] || { echo "Public asset redirects must be followed." >&2; exit 22; }
  [ "$auth" = 0 ] || { echo "Public downloads must be anonymous." >&2; exit 2; }
  name="${url##*/}"
  if [ "$GH_MODE" = mismatch ] || { [ "$GH_MODE" = publicdiff ] && [ "$name" = maintenance_tracker.tar.gz ]; }; then printf 'different bytes\n' > "$out"
  else cp "$GH/uploaded/$name" "$out"; fi
  exit 0 ;;
 *) echo "Unexpected mock URL: $url" >&2; exit 2 ;;
esac
printf '%s' "$body" > "$out"
[ "$write" -eq 0 ] || printf '%s' "$status"
CURL
chmod +x "$tmp/bin/curl"
export GH="$gh" MOCK_COMMIT=0123456789abcdef0123456789abcdef01234567
export GH_RELEASE_TOKEN=fixture-gh-token COMMIT="$MOCK_COMMIT" GITHUB_TAG_POLL_SECONDS=1
gh_reset() { rm -rf "$gh"; mkdir -p "$gh/uploaded"; : > "$MOCK_LOG"; }
gh_run() { GH_MODE="$1" bash "$root/scripts/publish-github-release.sh"; }
posts() { grep -c '^POST ' "$MOCK_LOG" || true; }

# New release: annotated tag already mirrored, nothing published yet.
gh_reset
gh_run new > "$tmp/gh-new.out"
[ "$(posts)" = 4 ]
php -r '$d=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); exit(($d["tag_name"]??"")==="v1.2.3"&&($d["prerelease"]??null)===false&&($d["draft"]??null)===false&&str_contains($d["body"]??"","Fixture notes.")&&!str_contains($d["body"]??"","## [")?0:1);' "$gh/created-body.json"
for f in maintenance_tracker.tar.gz maintenance_tracker.tar.gz.sha256 maintenance_tracker.tar.gz.sig; do cmp "$gh/uploaded/$f" "$ARTIFACT_DIR/$f"; done
if grep -Eq 'POST .*/git/(refs|tags)' "$MOCK_LOG"; then echo 'The GitHub publisher must never create a tag.' >&2; exit 1; fi

# Tag arrives late through the mirror: poll until it appears.
gh_reset
gh_run delayed > "$tmp/gh-delayed.out"
grep -q 'waiting for the push mirror' "$tmp/gh-delayed.out"
[ "$(cat "$gh/refcalls")" = 3 ]
[ "$(posts)" = 4 ]

# Lightweight tag pointing at the commit is accepted too.
gh_reset
gh_run lightweight > /dev/null
[ "$(posts)" = 4 ]

# Resume: existing release and identical assets are reused without writes.
gh_reset
gh_run new > /dev/null
: > "$MOCK_LOG"
gh_run resume > "$tmp/gh-resume.out"
[ "$(posts)" = 0 ]
[ "$(grep -c 'Already attached identical' "$tmp/gh-resume.out")" = 3 ]

# Existing asset differs: fail closed, no writes.
gh_reset
gh_run new > /dev/null
: > "$MOCK_LOG"
gh_run mismatch > "$tmp/gh-mismatch.out" 2>&1 && exit 1
grep -q 'refusing to overwrite' "$tmp/gh-mismatch.out"
[ "$(posts)" = 0 ]

# Tag never mirrored: bounded wait, clear failure, nothing created on GitHub.
gh_reset
GITHUB_TAG_WAIT_SECONDS=2 gh_run missing > "$tmp/gh-missing.out" 2>&1 && exit 1
grep -q 'still has no tag v1.2.3' "$tmp/gh-missing.out"
grep -q 'No tag was created on GitHub' "$tmp/gh-missing.out"
[ "$(posts)" = 0 ]

# Mirrored tag points elsewhere: refuse.
gh_reset
gh_run wrongcommit > "$tmp/gh-wrong.out" 2>&1 && exit 1
grep -q 'refusing to publish' "$tmp/gh-wrong.out"
[ "$(posts)" = 0 ]

# Token cannot read GitHub: fail, do not create.
gh_reset
gh_run denied > "$tmp/gh-denied.out" 2>&1 && exit 1
[ "$(posts)" = 0 ]

# Public download differs from the built archive: fail before the App Store step.
gh_reset
gh_run publicdiff > "$tmp/gh-public.out" 2>&1 && exit 1
grep -q 'differs from the built archive' "$tmp/gh-public.out"

# Missing token: fail before any request.
gh_reset
GH_RELEASE_TOKEN='' GH_MODE=new bash "$root/scripts/publish-github-release.sh" > "$tmp/gh-notoken.out" 2>&1 && exit 1
[ ! -s "$MOCK_LOG" ]

# Workflow-style paths: the release workflow runs in release-source and leaves
# ARTIFACT_DIR unset, so the relative default build/artifacts is used.
ws="$tmp/release-source"
mkdir -p "$ws/build/artifacts" "$ws/custom artifacts"
cp "$tmp/artifacts/"* "$ws/build/artifacts/"
cp "$tmp/artifacts/"* "$ws/custom artifacts/"
cp "$tmp/CHANGELOG.md" "$ws/CHANGELOG.md"
gh_path_run() { # gh_path_run relative|default MODE
 local path_case="$1" run_mode="$2"
 (
  cd "$ws"
  if [ "$path_case" = default ]; then
   unset ARTIFACT_DIR
  else
   export ARTIFACT_DIR="custom artifacts"
  fi
  gh_run "$run_mode"
 )
}
for path_case in relative default; do
 gh_reset
 if ! gh_path_run "$path_case" new > "$tmp/gh-path.out" 2>&1; then
  cat "$tmp/gh-path.out" >&2; echo "GitHub publisher failed with $path_case artifact path." >&2; exit 1
 fi
 [ "$(posts)" = 4 ]
 grep -q '^maintenance_tracker.tar.gz: OK$' "$tmp/gh-path.out"
 grep -q 'GitHub release v1.2.3 is public:' "$tmp/gh-path.out"
 for f in maintenance_tracker.tar.gz maintenance_tracker.tar.gz.sha256 maintenance_tracker.tar.gz.sig; do cmp "$gh/uploaded/$f" "$tmp/artifacts/$f"; done

 # The original run already created the release and uploaded all three assets.
 : > "$MOCK_LOG"
 if ! gh_path_run "$path_case" resume > "$tmp/gh-path-resume.out" 2>&1; then
  cat "$tmp/gh-path-resume.out" >&2; exit 1
 fi
 [ "$(posts)" = 0 ]
 grep -q 'Resuming existing GitHub release v1.2.3' "$tmp/gh-path-resume.out"
 [ "$(grep -c 'Already attached identical' "$tmp/gh-path-resume.out")" = 3 ]
 grep -q '^maintenance_tracker.tar.gz: OK$' "$tmp/gh-path-resume.out"
 grep -q 'GitHub release v1.2.3 is public:' "$tmp/gh-path-resume.out"

 # A different existing signature must still stop the resume without writes.
 printf 'different signature\n' > "$gh/uploaded/maintenance_tracker.tar.gz.sig"
 : > "$MOCK_LOG"
 gh_path_run "$path_case" resume > "$tmp/gh-path-mismatch.out" 2>&1 && exit 1
 grep -q 'refusing to overwrite' "$tmp/gh-path-mismatch.out"
 [ "$(posts)" = 0 ]
done

# Missing artifact directory: clear error before any request, explicit or default.
gh_reset
ARTIFACT_DIR="$ws/missing" GH_MODE=new bash "$root/scripts/publish-github-release.sh" > "$tmp/gh-missing-dir.out" 2>&1 && exit 1
grep -Fq "Artifacts directory not found or not accessible: $ws/missing" "$tmp/gh-missing-dir.out"
( cd "$tmp" && unset ARTIFACT_DIR && gh_run new ) > "$tmp/gh-missing-default.out" 2>&1 && exit 1
grep -Fq 'Artifacts directory not found or not accessible: build/artifacts' "$tmp/gh-missing-default.out"
[ ! -s "$MOCK_LOG" ]

# Workflow wiring: GitHub release after the Forgejo release, App Store after GitHub, GitHub download URL.
# The PHP release image has no Python, so check with shell tools only.
wf="$root/.forgejo/workflows/release.yml"
forgejo_line="$(grep -n 'scripts/publish-forgejo-release.sh' "$wf" | head -1 | cut -d: -f1)"
github_line="$(grep -n 'scripts/publish-github-release.sh' "$wf" | head -1 | cut -d: -f1)"
appstore_line="$(grep -n 'scripts/publish-appstore.sh' "$wf" | head -1 | cut -d: -f1)"
[ -n "$forgejo_line" ] && [ -n "$github_line" ] && [ -n "$appstore_line" ]
[ "$forgejo_line" -lt "$github_line" ] && [ "$github_line" -lt "$appstore_line" ]
grep -q 'secrets.GH_RELEASE_TOKEN' "$wf"
grep -Fq 'download="https://github.com/thystra/maintenance_tracker/releases/download/$TAG/' "$wf"
if grep -Fq '$SERVER/$REPO/releases/download' "$wf"; then exit 1; fi
grep -Fq 'COMMIT: ${{ needs.frontend.outputs.commit }}' "$wf"
echo 'GitHub release publication self-tests passed (mock transport only).'
