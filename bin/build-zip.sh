#!/usr/bin/env bash
#
# Build the plugin's installable zips. One source, two packages:
#
#   directory  dist/sellaigo-for-woocommerce-<version>.zip
#              for WordPress.org. No updater: WordPress delivers the updates.
#   github     dist/aisooq-connector-<version>.zip
#              for shops that installed the plugin from GitHub under its earlier
#              name. It keeps that folder and main file, or WordPress would
#              deactivate the plugin on update, and brings its own updater.
#
# The version is read from the plugin header in sellaigo-for-woocommerce.php,
# so the header, SELLAIGO_VERSION and readme.txt's Stable tag are what a release
# edits; the build refuses when they disagree.
#
# Usage:
#   bin/build-zip.sh              # both
#   bin/build-zip.sh directory    # only one of them
#   bin/build-zip.sh github
#
set -euo pipefail

SLUG="sellaigo-for-woocommerce"
OLD_SLUG="aisooq-connector"
MAIN_FILE="${SLUG}.php"
UPDATER="class-sellaigo-updater.php"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

fail() { echo "error: $*" >&2; exit 1; }

VERSION="$(grep -m1 -Eo '^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*[0-9A-Za-z.\-]+' "$MAIN_FILE" | grep -Eo '[0-9A-Za-z.\-]+$' || true)"
[[ -n "${VERSION:-}" ]] || fail "could not read Version from the $MAIN_FILE header"
CONST_VERSION="$(grep -m1 -Eo "define\\( 'SELLAIGO_VERSION', '[^']+'" "$MAIN_FILE" | grep -Eo "[0-9A-Za-z.\\-]+'$" | tr -d "'" || true)"
[[ "$CONST_VERSION" == "$VERSION" ]] || fail "plugin header says $VERSION but SELLAIGO_VERSION says ${CONST_VERSION:-<unset>}"
README_VERSION="$(grep -m1 -Eo '^Stable tag:[[:space:]]*[0-9A-Za-z.\-]+' readme.txt | grep -Eo '[0-9A-Za-z.\-]+$' || true)"
[[ "$README_VERSION" == "$VERSION" ]] || fail "plugin header says $VERSION but readme.txt Stable tag says ${README_VERSION:-<unset>}"

STAGE_ROOT="$(mktemp -d)"
trap 'rm -rf -- "${STAGE_ROOT:?}"' EXIT
mkdir -p dist

# Ship only what runs, by name: a file nobody listed stays out. The main file is
# written by each package itself.
#   $1 folder name, then extra rsync flags
stage() {
	local dir="$STAGE_ROOT/$1"
	shift
	mkdir -p "$dir"
	rsync -a --exclude='.DS_Store' --exclude='languages/README.md' "$@" \
		assets includes languages LICENSE NOTICE.txt readme.txt uninstall.php "$dir/"
	for required in \
		assets/css/sellaigo-admin.css \
		assets/css/sellaigo-app.css \
		assets/js/sellaigo-daterange.js \
		assets/img/menu-icon.svg \
		includes/class-sellaigo-icons.php \
		includes/class-sellaigo-admin-shell.php \
		includes/class-sellaigo-settings-fields.php; do
		[[ -f "$dir/$required" ]] || fail "$required is missing from the package"
	done
	# Courier logos are the carriers' trademarks and are not shipped (NOTICE.txt).
	[[ ! -d "$dir/assets/img/couriers" ]] || fail "courier artwork is in the package, see NOTICE.txt"
}

pack() {
	local name="$1-$VERSION.zip"
	( cd "$STAGE_ROOT" && zip -rqX "$name" "$1" )
	mv -f "$STAGE_ROOT/$name" "$ROOT/dist/$name"
	echo "built: dist/$name ($(unzip -Z1 "dist/$name" | grep -c -v '/$') files)"
}

build_directory() {
	stage "$SLUG" --exclude="$UPDATER"
	local dir="$STAGE_ROOT/$SLUG"
	sed '/^\/\/ github-build:start$/,/^\/\/ github-build:end$/d' "$MAIN_FILE" > "$dir/$MAIN_FILE"
	if grep -rqE 'SellAIGo_Updater|update_plugins_|Update URI|github-build' "$dir" --include='*.php'; then
		fail "the directory package still holds part of the updater"
	fi
	php -l "$dir/$MAIN_FILE" >/dev/null
	pack "$SLUG"
}

build_github() {
	stage "$OLD_SLUG"
	local dir="$STAGE_ROOT/$OLD_SLUG"
	# Update URI stops WordPress.org from answering for this folder's name.
	awk '{ print } /^ \* Plugin URI:/ && !done { print " * Update URI:           https://github.com/allvee/aisooq-wp-connector"; done = 1 }' \
		"$MAIN_FILE" > "$dir/$OLD_SLUG.php"
	grep -q '^ \* Update URI:' "$dir/$OLD_SLUG.php" || fail "the GitHub package has no Update URI"
	php -l "$dir/$OLD_SLUG.php" >/dev/null
	pack "$OLD_SLUG"
}

case "${1:-both}" in
	directory) build_directory ;;
	github)    build_github ;;
	both)      build_directory; build_github ;;
	*)         fail "unknown package '$1' (directory, github)" ;;
esac
