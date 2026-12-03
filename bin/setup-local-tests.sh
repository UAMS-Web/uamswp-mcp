#!/bin/bash
# Set up (or rebuild) the WordPress test site for the integration suite on this Mac.
# Usage: bin/setup-local-tests.sh <site root> [WordPress version, default 7.0.5, the wp-phpunit version tests/Integration/composer.lock pins]
#   <site root> is the local WordPress install whose plugins and theme are linked in, for example
#   ~/Herd/uamshealthmu/app/public. It may come from UAMSWP_MCP_SITE instead of the first argument.
#   UAMSWP_MCP_TEST_BASE moves the test site (default ~/uamshealth-local/wp-tests, which bin/run-tests.sh reads).
#   UAMSWP_MCP_ADAPTER_VERSION is the MCP Adapter version the test site must have (default 0.7.0).
# Then run: bin/run-tests.sh
set -euo pipefail

fail() {
    printf 'setup-local-tests: %s\n' "$*" >&2
    exit 1
}

# The $wp_version a core's wp-includes/version.php declares, or nothing.
core_version() {
    sed -n "s/^[$]wp_version = '\([^']*\)';.*/\1/p" "$1/wp-includes/version.php" 2>/dev/null || true
}

# The Version header of a plugin file, or nothing. A missing file is an empty answer, not a
# failure: under set -e and pipefail a failing sed would end the script before it can say why.
plugin_version() {
    { sed -n 's/^[ *]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$1" 2>/dev/null || true; } | head -n 1
}

# WordPress names x.y.0 releases x.y.
normalize() {
    if [[ $1 =~ ^[0-9]+\.[0-9]+\.0$ ]]; then
        printf '%s' "${1%.0}"
    else
        printf '%s' "$1"
    fi
}

# Whether core version $1 satisfies request $2. bin/install-wp-tests.sh resolves an x.y request to
# the latest x.y.z release, so x.y accepts x.y and any x.y.z; a full version must match exactly.
matches() {
    if [[ $2 =~ ^[0-9]+\.[0-9]+$ ]]; then
        [ "$1" = "$2" ] || [[ $1 == "$2".* ]]
    else
        [ "$(normalize "$1")" = "$(normalize "$2")" ]
    fi
}

SITE=${1:-${UAMSWP_MCP_SITE:-}}
WP_VERSION=${2:-7.0.5}
ADAPTER_VERSION=${UAMSWP_MCP_ADAPTER_VERSION:-0.7.0}
BASE=${UAMSWP_MCP_TEST_BASE:-$HOME/uamshealth-local/wp-tests}

[ -n "$SITE" ] || fail "no site root. Pass the local WordPress install as the first argument (for example ~/Herd/uamshealthmu/app/public) or set UAMSWP_MCP_SITE."
[ -d "$SITE/wp-content/plugins" ] || fail "site root $SITE has no wp-content/plugins; it is not a WordPress install."
SITE=$(cd "$SITE" && pwd -P)

# bin/install-wp-tests.sh uses the core path unquoted, including in an rm -rf, so whitespace
# would split it and *, ? or [ would expand it to other paths. Refuse both rather than let the
# installer act on whatever the shell makes of it.
case "$BASE" in
    *[[:space:]]*) fail "test base '$BASE' contains whitespace, which bin/install-wp-tests.sh cannot handle." ;;
    *[*?[]*) fail "test base '$BASE' contains a glob character (*, ? or [), which bin/install-wp-tests.sh would expand." ;;
    '' | /) fail "test base '$BASE' is not a directory this script may manage." ;;
esac
mkdir -p "$BASE"
BASE=$(cd "$BASE" && pwd -P)
case "$SITE/" in
    "$BASE"/*) fail "site root $SITE is inside the test base $BASE." ;;
esac
case "$BASE/" in
    "$SITE"/*) fail "test base $BASE is inside the site root $SITE." ;;
esac

export WP_TESTS_DIR=$BASE/lib WP_CORE_DIR=$BASE/wordpress
C=$WP_CORE_DIR/wp-content
cd "$(dirname "$0")/.."

# Reuse the core only when it is the requested release. A numbered request is compared with the
# built core's version.php; latest, nightly and trunk cannot be compared, so they always rebuild.
# A core that does not match is moved aside inside the test base, never deleted.
ASIDE=
if [ -e "$WP_CORE_DIR" ]; then
    HAVE=$(core_version "$WP_CORE_DIR")
    if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] && [ -n "$HAVE" ] && matches "$HAVE" "$WP_VERSION"; then
        echo "Reusing the WordPress $HAVE core at $WP_CORE_DIR"
    else
        ASIDE=$BASE/wordpress-${HAVE:-unknown}-$(date +%Y%m%d%H%M%S)
        mv "$WP_CORE_DIR" "$ASIDE"
        echo "Moved the WordPress ${HAVE:-unknown} core aside to $ASIDE"
    fi
fi

# The installer creates the database with mysqladmin, which Herd does not ship; create it first.
mysql -h127.0.0.1 -uroot -e "CREATE DATABASE IF NOT EXISTS uamswp_mcp_tests"
# Only the WordPress core it downloads is used; wp-phpunit (Composer) supplies the test library.
bash bin/install-wp-tests.sh uamswp_mcp_tests root '' 127.0.0.1 "$WP_VERSION" true

BUILT=$(core_version "$WP_CORE_DIR")
[ -n "$BUILT" ] || fail "no \$wp_version in $WP_CORE_DIR/wp-includes/version.php after installing."
if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] && ! matches "$BUILT" "$WP_VERSION"; then
    fail "asked for WordPress $WP_VERSION, but $WP_CORE_DIR/wp-includes/version.php says $BUILT."
fi

# Use the real site's plugins and theme (read-only links): ACF PRO, Find-a-Doc, People Showcase,
# MinervaKB, and the UAMS 2020 theme with its Genesis parent. Each link is checked once made.
LINKS=(
    "plugins/advanced-custom-fields-pro|plugins/advanced-custom-fields-pro"
    "plugins/UAMSWP-Find-a-Doc|plugins/uamswp-find-a-doc"
    "plugins/UAMSWP-People-Showcase|plugins/uamswp-people-showcase"
    "plugins/UAMSWP-minervakb|plugins/uamswp-minervakb"
    "themes/uams-2020|themes/uams-2020"
    "themes/genesis|themes/genesis"
)
BROKEN=()
for pair in "${LINKS[@]}"; do
    from=$SITE/wp-content/${pair%%|*}
    to=$C/${pair#*|}
    if [ -e "$to" ] && [ ! -L "$to" ]; then
        BROKEN+=("$to is a real directory or file, not a link; move it aside and rerun")
        continue
    fi
    ln -sfn "$from" "$to"
    [ -e "$to" ] || BROKEN+=("$to links to $from, which does not exist")
done

# The MCP Adapter: an installed copy in the test site is kept (it is moved over from a core that
# was set aside); otherwise the site's copy is linked. Either way it must be the known version.
ADAPTER=$C/plugins/mcp-adapter
if [ ! -e "$ADAPTER" ] && [ ! -L "$ADAPTER" ] && [ -n "$ASIDE" ] && [ -d "$ASIDE/wp-content/plugins/mcp-adapter" ] && [ ! -L "$ASIDE/wp-content/plugins/mcp-adapter" ]; then
    cp -R "$ASIDE/wp-content/plugins/mcp-adapter" "$ADAPTER"
    echo "Copied the MCP Adapter installed in $ASIDE into the new core"
fi
if [ -L "$ADAPTER" ] || [ ! -e "$ADAPTER" ]; then
    ln -sfn "$SITE/wp-content/plugins/mcp-adapter" "$ADAPTER"
fi
FOUND=$(plugin_version "$ADAPTER/mcp-adapter.php")
if [ -z "$FOUND" ]; then
    BROKEN+=("the MCP Adapter: no $ADAPTER/mcp-adapter.php (install release v$ADAPTER_VERSION in $SITE/wp-content/plugins/mcp-adapter, or copy it to $ADAPTER)")
elif [ "$FOUND" != "$ADAPTER_VERSION" ]; then
    BROKEN+=("the MCP Adapter at $ADAPTER is version $FOUND, not $ADAPTER_VERSION")
fi

if [ "${#BROKEN[@]}" -gt 0 ]; then
    printf 'setup-local-tests: the test site at %s cannot run the suite:\n' "$WP_CORE_DIR" >&2
    printf '  - %s\n' "${BROKEN[@]}" >&2
    exit 1
fi

echo "Test site ready: WordPress $BUILT at $WP_CORE_DIR, MCP Adapter $FOUND"
