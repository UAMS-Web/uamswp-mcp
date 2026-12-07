<?php

/**
 * Unit bootstrap.
 *
 * The Unit suite runs on Pest with no WordPress: WordPress functions are mocked
 * per test with Brain Monkey. The Integration suite does not come through here;
 * it has its own Composer setup and bootstrap under tests/Integration, on
 * Pest 3.8 and PHPUnit 11.5 (composer test:integration).
 */

declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';

/*
 * Patchwork first: it can only redefine functions declared in files loaded
 * after it, so loading it before the plugin is what lets a test mock one of the
 * plugin's own functions, not only WordPress'.
 */
require_once dirname(__DIR__).'/vendor/antecedent/patchwork/Patchwork.php';

/*
 * Plugin files open with `defined('ABSPATH') || exit;`. Define it so they load,
 * pointing at a directory that is not a WordPress install: code that requires a
 * core file through ABSPATH fails loudly here, which is the sign it belongs in
 * the Integration suite.
 *
 * One directory per process: a test that writes a stand-in core file there and
 * removes it afterward (PluginBootTest, AuditLogTest) must not remove it from
 * under a run in another worktree or a parallel mutation child.
 */
if (! defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir().'/uamswp-mcp-tests-no-wordpress-'.getmypid().'/');
}

/*
 * Load the files that DEFINE functions and classes, never the main plugin file:
 * it registers hooks at file scope, and Brain Monkey's add_action() and
 * add_filter() exist only inside a test. Hook registration is tested in the
 * Integration suite, or in a unit test that calls a registering function.
 * Composer-autoloaded classes need no line here.
 *
 * When the main file must load in the Unit suite (definitions and registrations
 * still mixed), wrap that require in a Brain Monkey session and stub every
 * WordPress function it calls at file scope; see the tests skill.
 *
 * This plugin's main file mixes them, so it loads that way below. Keep every
 * stub inside the session: a WordPress function defined here outside it is
 * defined too early for Brain Monkey to redefine in a test (Patchwork's
 * DefinedTooEarly).
 */
Brain\Monkey\setUp();

Brain\Monkey\Functions\when('plugin_dir_path')->justReturn(dirname(__DIR__).'/');
Brain\Monkey\Functions\when('plugin_dir_url')->justReturn('https://example.test/wp-content/plugins/'.basename(dirname(__DIR__)).'/');
Brain\Monkey\Functions\when('plugin_basename')->alias(static function ($file) {
    return basename(dirname($file)).'/'.basename($file);
});
/*
 * get_file_data() as core runs it: the same per-field pattern over the first 8 KB of the file.
 * The main file reads its version constant through it at file scope.
 */
Brain\Monkey\Functions\when('get_file_data')->alias(static function ($file, $headers) {
    $source = substr((string) file_get_contents($file), 0, 8192);
    $data = [];
    foreach ($headers as $field => $regex) {
        $pattern = '/^(?:[ \t]*<\?php)?[ \t\/*#@]*'.preg_quote($regex, '/').':(.*)$/mi';
        $data[$field] = preg_match($pattern, $source, $m) === 1
            ? trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $m[1]))
            : '';
    }
    return $data;
});
Brain\Monkey\Functions\when('is_multisite')->justReturn(false);
Brain\Monkey\Functions\when('get_site_option')->alias(static function ($key, $default = false) {
    return $default;
});
Brain\Monkey\Functions\when('get_option')->alias(static function ($key, $default = false) {
    return $default;
});
Brain\Monkey\Functions\when('update_option')->justReturn(null);
Brain\Monkey\Functions\when('register_activation_hook')->justReturn(null);
Brain\Monkey\Functions\when('register_deactivation_hook')->justReturn(null);
Brain\Monkey\Functions\when('register_uninstall_hook')->justReturn(null);
Brain\Monkey\Functions\when('load_plugin_textdomain')->justReturn(null);
Brain\Monkey\Functions\when('is_admin')->justReturn(false);
Brain\Monkey\Functions\when('wp_enqueue_script')->justReturn(null);
Brain\Monkey\Functions\when('wp_enqueue_style')->justReturn(null);
Brain\Monkey\Functions\when('wp_register_script')->justReturn(null);
Brain\Monkey\Functions\when('wp_register_style')->justReturn(null);
Brain\Monkey\Functions\when('wp_localize_script')->justReturn(null);
Brain\Monkey\Functions\when('esc_html')->returnArg();
Brain\Monkey\Functions\when('esc_attr')->returnArg();
Brain\Monkey\Functions\when('esc_url')->returnArg();
Brain\Monkey\Functions\when('__')->returnArg();
Brain\Monkey\Functions\when('_e')->justReturn(null);
Brain\Monkey\Functions\when('esc_html__')->returnArg();
Brain\Monkey\Functions\when('esc_attr__')->returnArg();

if (is_readable(dirname(__DIR__).'/uamswp-mcp.php')) {
    require_once dirname(__DIR__).'/uamswp-mcp.php';
}

Brain\Monkey\tearDown();

// cspell:ignore ABSPATH autoloaded
