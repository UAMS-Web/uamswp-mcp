#!/bin/bash
# Fetch ACF PRO and the three companion plugins into a CI WordPress test site (#129).
# Usage: bin/fetch-companions.sh <wp-content/plugins directory>
#
# Environment: ACF_PRO_KEY (the ACF PRO license key) and COMPANION_READ_TOKEN (Contents: read on
# UAMSWP-People-Showcase and UAMSWP-minervakb). The UAMS 2020 theme is not fetched, because its
# Genesis parent has no source CI can read.
#
# A pull request from a fork and a Dependabot run get no repository secrets. Set
# COMPANIONS_OPTIONAL=true there: with a secret missing the script then fetches nothing and the tests
# that need the companions skip. Anywhere else a missing secret is an error, so the suite cannot
# shrink to its skips unnoticed.
#
# Nothing fetched here may be cached or uploaded: the repository is public, and a fork's workflow can
# read the base branch's caches.
set -euo pipefail

plugins=${1:?usage: bin/fetch-companions.sh <plugins directory>}
test -d "$plugins" || { echo "::error::no plugins directory at $plugins"; exit 1; }

if [ -z "${ACF_PRO_KEY:-}" ] || [ -z "${COMPANION_READ_TOKEN:-}" ]; then
    if [ "${COMPANIONS_OPTIONAL:-}" = "true" ]; then
        echo "::notice::No repository secrets on this run; the companion plugins are not fetched."
        exit 0
    fi
    echo "::error::ACF_PRO_KEY and COMPANION_READ_TOKEN must both be set"
    exit 1
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# ACF PRO. The direct download takes the license key alone and activates no site.
curl -sSfL -o "$work/acf.zip" "https://connect.advancedcustomfields.com/v2/plugins/download?p=pro&k=${ACF_PRO_KEY}"
unzip -q "$work/acf.zip" -d "$plugins" || { echo "::error::the ACF PRO download is not a zip; check the license key"; exit 1; }

# One companion at a pinned commit: <repository> <commit> <folder the bootstrap loads> <token or empty>.
fetch() {
    local auth=()
    if [ -n "$4" ]; then auth=(-H "Authorization: Bearer $4"); fi
    curl -sSfL "${auth[@]+"${auth[@]}"}" -o "$work/$3.tar.gz" "https://api.github.com/repos/UAMS-Web/$1/tarball/$2"
    mkdir "$plugins/$3"
    tar -xzf "$work/$3.tar.gz" --strip-components=1 -C "$plugins/$3"
}

fetch UAMSWP-Find-a-Doc 63ed1d681df1378938cba8d9ae575281157189f8 uamswp-find-a-doc ''
fetch UAMSWP-People-Showcase d1981d26e159958a24b998ad0cdd262367267242 uamswp-people-showcase "$COMPANION_READ_TOKEN"
fetch UAMSWP-minervakb 0dc3f04f8e08e6a0b5a4899c8578f6f4603f3ce8 uamswp-minervakb "$COMPANION_READ_TOKEN"

# The files tests/Integration/bootstrap.php loads. A missing one would only show as skipped tests.
for entry in advanced-custom-fields-pro/acf.php uamswp-find-a-doc/uamswp-find-a-doc.php \
    uamswp-people-showcase/uamspeople.php uamswp-minervakb/uamswp-minervakb.php; do
    test -f "$plugins/$entry" || { echo "::error::$entry is missing after the fetch"; exit 1; }
    echo "$entry $(sed -n 's/^[ *]*Version:[[:space:]]*//p' "$plugins/$entry" | head -n 1)"
done
