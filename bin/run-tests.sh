#!/bin/bash
# Run the Unit suite (Pest 5) and the Integration suite (Pest 3.8 on PHPUnit 11.5, its own Composer setup in
# tests/Integration) on PHP 8.4, the development PHP. The supported floor, 8.2, is checked by the
# local CI runner's lint-floor job and the floor leg of CI's integration job, not here.
# Extra arguments go to both runners, e.g. bin/run-tests.sh --filter test_publish_requires_confirm
# UAMSWP_MCP_TEST_BASE picks the test site, as it does for bin/setup-local-tests.sh (default
# ~/uamshealth-local/wp-tests, WordPress 7.0.5), e.g. UAMSWP_MCP_TEST_BASE=~/uamshealth-local/wp-tests-7.1
set -euo pipefail
cd "$(dirname "$0")/.."
PHP="${PHP:-$HOME/Library/Application Support/Herd/bin/php84}"
BASE=${UAMSWP_MCP_TEST_BASE:-$HOME/uamshealth-local/wp-tests}
# Read by tests/Integration/bootstrap.php and wp-tests-config.php; bin/setup-local-tests.sh builds this site.
# Every test site shares the database, which the suite rebuilds on each run: never run two at once.
export WP_TESTS_ABSPATH="$BASE/wordpress" WP_TESTS_DB_NAME=uamswp_mcp_tests
# A filter aimed at one suite matches nothing in the other. Pest's failOnEmptyTestSuite would then
# stop the script before the Integration suite runs, so it is relaxed only when arguments are given.
if [ "$#" -gt 0 ]; then
    "$PHP" vendor/bin/pest --do-not-fail-on-empty-test-suite "$@"
else
    "$PHP" vendor/bin/pest
fi
echo "Integration suite: WordPress $(sed -n "s/^[$]wp_version = '\(.*\)';/\1/p" "$WP_TESTS_ABSPATH/wp-includes/version.php" 2>/dev/null || true) at $WP_TESTS_ABSPATH"
"$PHP" -d memory_limit=2G tests/Integration/vendor/bin/pest --configuration=tests/Integration/phpunit.xml "$@"
