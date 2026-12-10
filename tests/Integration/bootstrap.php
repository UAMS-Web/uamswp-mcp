<?php

/**
 * Integration bootstrap: boots WordPress through wp-phpunit.
 *
 * tests/Integration/phpunit.xml's bootstrap. The Integration suite has its own
 * Composer setup in this directory (Pest 3.8 on PHPUnit 11.5, wp-phpunit, the polyfills),
 * separate from the root's Pest 5, so this file loads that setup's autoloader
 * and never the root's. Configuration comes from WP_TESTS_* environment
 * variables, read in tests/Integration/wp-tests-config.php.
 */

declare(strict_types=1);

if (! is_readable(__DIR__.'/vendor/autoload.php')) {
    fwrite(
        STDERR,
        PHP_EOL."Refusing to run: the Integration suite's own Composer setup is not installed.".PHP_EOL
        .'Run `composer setup:integration` (or `composer install` in tests/Integration) first.'.PHP_EOL.PHP_EOL
    );

    exit(1);
}

require_once __DIR__.'/vendor/autoload.php';

/*
 * Locate WordPress. Unset, WP_TESTS_ABSPATH defaults to the install this
 * checkout sits in (<wordpress>/wp-content/plugins/<plugin>/tests/Integration),
 * five levels up. Exported so wp-tests-config.php reads the same answer.
 *
 * A checkout that is not inside a WordPress install must set WP_TESTS_ABSPATH
 * to a core copy, for example one fetched with:
 *   wp core download --path=/tmp/wordpress
 *   WP_TESTS_ABSPATH=/tmp/wordpress composer test:integration
 */
$wordpress = rtrim((string) (getenv('WP_TESTS_ABSPATH') ?: dirname(__DIR__, 5)), '/').'/';

putenv('WP_TESTS_ABSPATH='.$wordpress);

if (! is_readable($wordpress.'wp-settings.php')) {
    fwrite(
        STDERR,
        PHP_EOL."Refusing to run: no WordPress at {$wordpress}.".PHP_EOL
        .'Check this plugin out inside a WordPress install, or set WP_TESTS_ABSPATH to one'.PHP_EOL
        .'(for example a copy fetched with `wp core download --path=<dir>`).'.PHP_EOL.PHP_EOL
    );

    exit(1);
}

/*
 * Refuse to run against the working install's database.
 *
 * WordPress' test installer DROPS EVERY TABLE it finds and rebuilds the schema.
 * Pointed at the development site's database it destroys it, with no prompt.
 */
$testDatabase = (string) (getenv('WP_TESTS_DB_NAME') ?: 'uamswp_mcp_tests');
$liveConfig = $wordpress.'wp-config.php';

if (is_readable($liveConfig)) {
    $matched = preg_match(
        '/define\(\s*[\'"]DB_NAME[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/',
        (string) file_get_contents($liveConfig),
        $liveDatabase
    );

    if ($matched === 1 && $liveDatabase[1] === $testDatabase) {
        fwrite(
            STDERR,
            PHP_EOL."Refusing to run: WP_TESTS_DB_NAME is '{$testDatabase}', the database the".PHP_EOL
            ."WordPress install at {$wordpress} uses. The test installer drops every table it".PHP_EOL
            .'finds. Point WP_TESTS_DB_NAME at a database you can afford to lose.'.PHP_EOL.PHP_EOL
        );

        exit(1);
    }
}

/*
 * Point core's bootstrap at this configuration. Left undefined, it looks in its
 * own package directory and fails with a list of missing constants.
 */
define('WP_TESTS_CONFIG_FILE_PATH', __DIR__.'/wp-tests-config.php');

// Set by wp-phpunit's own autoloaded file.
$wpPhpunit = (string) getenv('WP_PHPUNIT__DIR');

require_once $wpPhpunit.'/includes/functions.php';

/*
 * Load the plugin the way WordPress would, before anything runs: on
 * muplugins_loaded, the earliest hook the test bootstrap fires. A plugin that
 * depends on another plugin requires that one first, in the same closure.
 */
tests_add_filter('muplugins_loaded', static function () {
    /*
     * The plugins this one works with, each loaded only when the test install
     * has it, and the tests that need a missing one skip themselves. CI fetches
     * all of them (bin/fetch-companions.sh) except on a run with no secrets.
     */
    $companions = [
        'mcp-adapter/mcp-adapter.php',
        'advanced-custom-fields-pro/acf.php',
        'uamswp-find-a-doc/uamswp-find-a-doc.php',
        'uamswp-people-showcase/uamspeople.php',
        'uamswp-minervakb/uamswp-minervakb.php',
    ];

    foreach ($companions as $companion) {
        if (file_exists(WP_PLUGIN_DIR.'/'.$companion)) {
            require_once WP_PLUGIN_DIR.'/'.$companion;
        }
    }

    require dirname(__DIR__, 2).'/uamswp-mcp.php';
});

/*
 * MinervaKB leaves its FAQ post type off until a setting turns it on. The sites these tests stand
 * for have it, so it is on while no settings are stored.
 */
tests_add_filter('default_option_uamswp-minerva-kb-options', static function () {
    return '{"disable_faq":false}';
});

/*
 * The UAMS 2020 theme (a Genesis child theme) registers the ACF blocks the
 * compiler targets. Use it when both are installed in the test site.
 */
$themes = $wordpress.'wp-content/themes/';

if (is_dir($themes.'uams-2020') && is_dir($themes.'genesis')) {
    tests_add_filter('pre_option_template', static function () {
        return 'genesis';
    });
    tests_add_filter('pre_option_stylesheet', static function () {
        return 'uams-2020';
    });
}

require $wpPhpunit.'/includes/bootstrap.php';

/*
 * Refuse to run when the plugin cannot boot. Without the Abilities API
 * (WordPress 6.9 or later) or the MCP Adapter plugin, Plugin::boot() returns
 * before registering anything, and every test that needs an ability or one of
 * the plugin's hooks would error or fail as if the plugin were broken. These
 * are the plugin's stated requirements, so a run without them tests nothing it
 * ships. The checks match Plugin::dependencies_met().
 */
$missing = [];

if (! function_exists('wp_register_ability')) {
    $missing[] = 'WordPress 6.9 or later (Abilities API); the test site runs '.get_bloginfo('version');
}

if (! class_exists('\\WP\\MCP\\Core\\McpAdapter')) {
    $adapter = WP_PLUGIN_DIR.'/mcp-adapter/mcp-adapter.php';
    $missing[] = file_exists($adapter)
        ? "the MCP Adapter plugin: {$adapter} is present but did not load"
        : "the MCP Adapter plugin: no {$adapter}";
}

/*
 * A companion that is installed but did not register what it provides would leave its tests
 * skipping, and the run green.
 */
$registers = [
    'advanced-custom-fields-pro/acf.php' => static fn () => function_exists('acf_save_post'),
    'uamswp-find-a-doc/uamswp-find-a-doc.php' => static fn () => post_type_exists('provider'),
    'uamswp-people-showcase/uamspeople.php' => static fn () => post_type_exists('uamspeople'),
    'uamswp-minervakb/uamswp-minervakb.php' => static fn () => post_type_exists('kb'),
];

foreach ($registers as $plugin => $registered) {
    if (file_exists(WP_PLUGIN_DIR.'/'.$plugin) && ! $registered()) {
        $missing[] = "{$plugin} is installed but did not register what it provides";
    }
}

if ($missing !== []) {
    fwrite(
        STDERR,
        PHP_EOL.'Refusing to run: the plugin cannot boot in this test site. Missing:'.PHP_EOL
        .'  - '.implode(PHP_EOL.'  - ', $missing).PHP_EOL.PHP_EOL
    );

    exit(1);
}

/*
 * ACF creates its block-data helper on the first block render and hooks it up
 * then. The test suite removes hooks added during a test, so a later test's
 * block render could not read its own fields. Create it now, before the suite
 * saves the hooks.
 */
if (function_exists('acf_get_instance')) {
    acf_get_instance('ACF_Local_Meta');
}

/*
 * Neither plugin activation nor wp-admin runs here, and both companions grant their capabilities
 * there. Without them an administrator may not assign a Find-a-Doc term (ACF PRO 6.8.13 then drops
 * the value from a save) or edit a knowledge base article.
 */
if (function_exists('add_theme_caps')) {
    add_theme_caps();
}
if (class_exists('MKB_Users')) {
    MKB_Users::create_users_and_caps();
}

// Plugin activation does not run in the test install; create the audit table it would create.
\UAMSWP\MCP\Services\Audit_Log::install();

require_once dirname(__DIR__).'/Support/IntegrationTestCase.php';
require_once dirname(__DIR__).'/Support/ProviderFixture.php';
require_once dirname(__DIR__).'/Support/FindADocTables.php';
require_once dirname(__DIR__).'/Support/SetsAsideSiteTables.php';

// cspell:ignore ABSPATH autoloaded muplugins uamspeople
