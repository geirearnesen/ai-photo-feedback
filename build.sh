#!/usr/bin/env bash
#
# Builds an installable plugin zip: dist/ai-photo-feedback-<version>.zip
#
# Works on a clean copy in a temporary folder, so your own vendor/ (and any
# dev dependencies in it) is never touched. Steps:
#   1. check that the header Version and AIPF_VERSION agree
#   2. copy the plugin files, run composer install --no-dev there
#   3. recompile the .mo translations (if msgfmt is available)
#   4. syntax-check PHP/JS and run tests/smoke.php against that copy
#   5. zip it (without tests/, doc/, composer files, CLAUDE.md, ...)
#
# Usage: ./build.sh

set -euo pipefail

SLUG="ai-photo-feedback"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DIST="$ROOT/dist"

cd "$ROOT"

for cmd in composer php zip; do
	command -v "$cmd" >/dev/null || { echo "Error: '$cmd' not found in PATH." >&2; exit 1; }
done

# --- 1. Version -------------------------------------------------------------
HEADER_VERSION="$(sed -n 's/^[ *]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$SLUG.php" | head -n1)"
CONST_VERSION="$(sed -n "s/.*define( *'AIPF_VERSION', *'\([^']*\)'.*/\1/p" "$SLUG.php" | head -n1)"

if [[ -z "$HEADER_VERSION" || "$HEADER_VERSION" != "$CONST_VERSION" ]]; then
	echo "Error: plugin header Version ($HEADER_VERSION) and AIPF_VERSION ($CONST_VERSION) differ." >&2
	exit 1
fi
VERSION="$HEADER_VERSION"
echo "==> Building $SLUG $VERSION"

# --- 2. Clean copy ----------------------------------------------------------
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
STAGE="$WORK/$SLUG"
mkdir -p "$STAGE"

# Whitelist of what goes into the plugin (+ what is needed to build/test it).
cp "$SLUG.php" uninstall.php composer.json composer.lock "$STAGE/"
cp -R includes assets languages tests "$STAGE/"

echo "==> composer install --no-dev"
composer install --working-dir="$STAGE" --no-dev --optimize-autoloader \
	--no-interaction --no-progress --quiet

# --- 3. Translations --------------------------------------------------------
if command -v msgfmt >/dev/null; then
	echo "==> Compiling translations"
	for po in "$STAGE"/languages/*.po; do
		[[ -e "$po" ]] || continue
		msgfmt --check -o "${po%.po}.mo" "$po"
	done
else
	echo "==> msgfmt not found: using the .mo files as they are (brew install gettext)"
fi

# --- 4. Checks --------------------------------------------------------------
echo "==> Checking syntax"
for f in "$STAGE/$SLUG.php" "$STAGE/uninstall.php" "$STAGE"/includes/*.php; do
	php -l "$f" >/dev/null
done
if command -v node >/dev/null; then
	for f in "$STAGE"/assets/*.js; do
		node --check "$f"
	done
fi

echo "==> Running tests/smoke.php"
php "$STAGE/tests/smoke.php" >/dev/null || {
	echo "Error: smoke test failed. Run 'php tests/smoke.php' to see details." >&2
	exit 1
}

# --- 5. Zip -----------------------------------------------------------------
# Not shipped: tests, composer files (composer.json holds author details).
rm -rf "$STAGE/tests" "$STAGE/composer.json" "$STAGE/composer.lock"
find "$STAGE" -name '.DS_Store' -delete

mkdir -p "$DIST"
ZIP="$DIST/$SLUG-$VERSION.zip"
rm -f "$ZIP"
(cd "$WORK" && zip -rq -X "$ZIP" "$SLUG")

echo "==> Done: $ZIP ($(du -h "$ZIP" | cut -f1))"
