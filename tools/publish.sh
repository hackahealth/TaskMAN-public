#!/usr/bin/env bash
# Publishes the committed version to the public repository: source without the signing key, then the tag v<version>.
# The Actions of the public repository build and publish the release (docs/UPDATES.md). --dry-run: everything but the push.
set -euo pipefail
cd "$(dirname "$0")/.."
PUBLIC_REPO=${PUBLIC_REPO:-hackahealth/TaskMAN-public}
V=$(git show HEAD:app/pubspec.yaml | sed -nE 's/^version: *//p'); VER=${V%%+*}; BUILD=${V##*+}
git show HEAD:server/src/Guide.php | grep -q "SERVER_VERSION = '$V'" || { echo "server/src/Guide.php SERVER_VERSION is not $V"; exit 1; }
git cat-file -e "HEAD:docs/releases/$VER.md" || { echo "docs/releases/$VER.md is missing"; exit 1; }
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
git clone -q --depth 1 "https://github.com/$PUBLIC_REPO.git" "$W/pub"
if git -C "$W/pub" ls-remote --exit-code origin "refs/tags/v$VER" >/dev/null; then echo "v$VER is already in $PUBLIC_REPO"; exit 1; fi
mkdir "$W/keep"; for f in README.md README.fa.md LICENSE; do if [ -f "$W/pub/$f" ]; then cp "$W/pub/$f" "$W/keep/"; fi; done
git -C "$W/pub" rm -rq --ignore-unmatch .
git archive HEAD | tar -x -C "$W/pub"
rm -f "$W/pub/app/android/app/taskman-release.jks" "$W/pub/app/android/key.properties"
printf '\n# signing key of the official builds: never in the public repository\napp/android/app/*.jks\napp/android/key.properties\n' >> "$W/pub/.gitignore"
cp "$W/keep/"* "$W/pub/"
cd "$W/pub"
git add -A
if git ls-files | grep -E '\.jks$|key\.properties$|(^|/)config\.php$'; then echo "refusing: a secret file is in the public tree"; exit 1; fi
git diff --cached --quiet || git commit -qm "TaskMAN $VER (build $BUILD)"
git tag -a "v$VER" -m "TaskMAN $VER (build $BUILD)"
if [ "${1:-}" = "--dry-run" ]; then git show --stat --format=%s HEAD | tail -30; echo "dry run: v$VER not pushed"; exit 0; fi
git push origin HEAD "v$VER"
echo "pushed v$VER to $PUBLIC_REPO"
