<?php

/**
 * Plugin: start-up and install. instance() boots once; boot() checks the two
 * dependencies, then wires the abilities, the MCP server, the upgrade check,
 * the services, the multisite, admin and WP-CLI hooks. activate(),
 * maybe_upgrade() and on_new_site() create the tables and the default
 * settings on every site that needs them.
 *
 * PluginIntegrationTest covers integration(); this file covers the rest.
 *
 * The services' own hooks() and install() are replaced with Patchwork: they
 * are tested in their own files. instance() keeps one Plugin for the process,
 * so each test that boots clears it first.
 *
 * Some state lasts for the process and cannot be undone: a function Brain
 * Monkey has defined (wp_register_ability), a declared class (the MCP Adapter
 * stand-in) and a constant (WP_CLI). The tests that need one absent come
 * first and are skipped if it is already there; each later test defines what
 * it needs itself, because a mutation run may run one test alone.
 *
 * The require of wp-admin/includes/plugin.php in boot() runs only on a multisite where that file is
 * not loaded yet. This suite's ABSPATH is not a WordPress install, so a test writes a stand-in file at
 * that path for the one boot that needs it (#116). The ABSPATH guard runs as the file loads, before
 * any test, and is annotated in the source.
 *
 * Mutation (#116): every mutant of the class is killed by this file or annotated at its line. Run as
 * `pest tests/Unit/PluginBootTest.php --mutate --path=includes/class-plugin.php --no-cache`. The three
 * that drop UAMSWP_MCP_DIR from the admin requires survive unless the test runs from a folder other
 * than the plugin's, which is why the admin test changes to one, as wp-admin does.
 *
 * @see includes/class-plugin.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Admin\Gate_Page;
use UAMSWP\MCP\Admin\Review_Page;
use UAMSWP\MCP\Admin\Settings;
use UAMSWP\MCP\Cli\Command;
use UAMSWP\MCP\Mcp\Server;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Brand_Org;
use UAMSWP\MCP\Services\Plain_Search;
use UamswpMcp\Tests\Support\UnitTestCase;
use WP_CLI;

// Plugin::boot() requires the admin classes by path in wp-admin; the autoloader only maps includes/.
require_once dirname(__DIR__, 2).'/admin/class-settings.php';
require_once dirname(__DIR__, 2).'/admin/class-gate-page.php';
require_once dirname(__DIR__, 2).'/admin/class-review-page.php';
require_once dirname(__DIR__).'/Support/WpCliStandIn.php';

final class PluginBootTest extends UnitTestCase
{
    /** @var list<string> Calls to the replaced service methods, in order. */
    private array $calls = [];

    /** @var array<string, mixed> Options by name, as get_option() and add_option() see them. */
    private array $options = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Functions\stubEscapeFunctions();
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('is_admin')->justReturn(false);
        $calls = &$this->calls;
        foreach ([[Audit_Log::class, 'hooks'], [Plain_Search::class, 'hooks'], [Brand_Org::class, 'hooks'], [Settings::class, 'hooks'], [Gate_Page::class, 'hooks'], [Review_Page::class, 'hooks'], [Audit_Log::class, 'install'], [\UAMSWP\MCP\Services\Review_Queue::class, 'install']] as $m) {
            \Patchwork\redefine($m, static function () use (&$calls, $m): void {
                $calls[] = substr(strrchr($m[0], '\\') ?: $m[0], 1).'::'.$m[1];
            });
        }
        $options = &$this->options;
        Functions\when('get_option')->alias(static function (string $name, mixed $default = false) use (&$options): mixed {
            return array_key_exists($name, $options) ? $options[$name] : $default;
        });
        Functions\when('add_option')->alias(static function (string $name, mixed $value) use (&$options): bool {
            $options[$name] = $value;

            return true;
        });
        Functions\when('update_option')->alias(static function (string $name, mixed $value, mixed $autoload = null) use (&$options, &$calls): bool {
            $options[$name] = $value;
            $calls[] = 'update_option '.$name.' autoload='.var_export($autoload, true);

            return true;
        });
        self::reset();
    }

    /** Forget the booted Plugin, so the next instance() boots again. */
    private static function reset(): void
    {
        \Closure::bind(static function (): void {
            Plugin::$instance = null;
        }, null, Plugin::class)();
    }

    /** Make both dependencies present: the Abilities API and the MCP Adapter. */
    private static function dependencies(): void
    {
        Functions\when('wp_register_ability')->justReturn(true);
        if (! class_exists('WP\\MCP\\Core\\McpAdapter')) {
            eval('namespace WP\\MCP\\Core; final class McpAdapter {}'); // phpcs:ignore Squiz.PHP.Eval
        }
    }

    /**
     * Plugin::instance(), ignoring one warning from Brain Monkey: it cannot bind an object to a
     * static closure, and boot() hooks a static closure to admin_notices. Any other warning still
     * fails the test.
     */
    private static function boot_with_static_notice(): Plugin
    {
        set_error_handler(static function (int $no, string $str, string $file): bool {
            return str_contains($file, 'brain/monkey') && str_contains($str, 'static closure');
        }, E_WARNING);
        try {
            return Plugin::instance();
        } finally {
            restore_error_handler();
        }
    }

    /* Dependencies (absent first) ---------------------------------------- */

    /**
     * @return void
     */
    public function test_without_either_dependency_it_says_so_and_wires_nothing(): void
    {
        if (function_exists('wp_register_ability') || class_exists('WP\\MCP\\Core\\McpAdapter')) {
            $this->markTestSkipped('A dependency was defined by an earlier test.');
        }

        $printed = null;
        \Brain\Monkey\Actions\expectAdded('admin_notices')->once()->whenHappen(static function (callable $cb) use (&$printed): void {
            ob_start();
            $cb();
            $printed = ob_get_clean();
        });

        $plugin = self::boot_with_static_notice();

        $this->assertInstanceOf(Plugin::class, $plugin);
        $this->assertSame('<div class="notice notice-error"><p><strong>UAMSWP MCP</strong> is inactive. Missing: WordPress 6.9 or later (Abilities API), MCP Adapter plugin.</p></div>', $printed);
        $this->assertFalse(has_action('init', [Plugin::class, 'maybe_upgrade']));
        $this->assertSame([], $this->calls);
    }

    /**
     * @return void
     */
    public function test_with_the_abilities_api_but_no_adapter_it_names_only_the_adapter(): void
    {
        if (class_exists('WP\\MCP\\Core\\McpAdapter')) {
            $this->markTestSkipped('The MCP Adapter stand-in was declared by an earlier test.');
        }

        Functions\when('wp_register_ability')->justReturn(true);
        $printed = null;
        \Brain\Monkey\Actions\expectAdded('admin_notices')->once()->whenHappen(static function (callable $cb) use (&$printed): void {
            ob_start();
            $cb();
            $printed = ob_get_clean();
        });

        self::boot_with_static_notice();

        $this->assertSame('<div class="notice notice-error"><p><strong>UAMSWP MCP</strong> is inactive. Missing: MCP Adapter plugin.</p></div>', $printed);
        $this->assertFalse(has_action('mcp_adapter_init', [Server::class, 'register']));
    }

    /**
     * @return void
     */
    public function test_with_both_dependencies_it_wires_abilities_server_upgrade_and_services(): void
    {
        self::dependencies();
        \Brain\Monkey\Actions\expectAdded('admin_notices')->never();
        Filters\expectAdded('rest_request_before_callbacks')->once()->with([Server::class, 'enter'], 10, 3);
        Filters\expectAdded('rest_request_after_callbacks')->once()->with([Server::class, 'leave'], 10, 3);

        Plugin::instance();

        $this->assertSame(10, has_action('wp_abilities_api_categories_init', [Registry::class, 'register_categories']));
        $this->assertSame(10, has_action('wp_abilities_api_init', [Registry::class, 'register_abilities']));
        $this->assertSame(10, has_action('mcp_adapter_init', [Server::class, 'register']));
        $this->assertSame(10, has_filter('mcp_adapter_create_default_server', '__return_false'));
        $this->assertSame(5, has_action('init', [Plugin::class, 'maybe_upgrade']), 'before other init work');
        $this->assertSame(['Audit_Log::hooks', 'Plain_Search::hooks', 'Brand_Org::hooks'], $this->calls);
        $this->assertFalse(has_action('wp_initialize_site', [Plugin::class, 'on_new_site']), 'single site');
    }

    /**
     * @return void
     */
    public function test_it_boots_once(): void
    {
        self::dependencies();

        $first = Plugin::instance();
        $second = Plugin::instance();

        $this->assertSame($first, $second);
        $this->assertSame(['Audit_Log::hooks', 'Plain_Search::hooks', 'Brand_Org::hooks'], $this->calls);
    }

    /**
     * On a multisite boot() loads wp-admin/includes/plugin.php when its functions are missing, as
     * they are outside wp-admin. A stand-in file at that path under ABSPATH records that it loaded.
     * Brain Monkey's function stand-ins last for the process, so this runs before any test here
     * defines is_plugin_active_for_network(), and skips if something already has.
     *
     * @return void
     */
    public function test_on_a_multisite_the_plugin_api_is_loaded_when_missing(): void
    {
        if (function_exists('is_plugin_active_for_network')) {
            $this->markTestSkipped('is_plugin_active_for_network() is already defined in this process.');
        }

        $dir = ABSPATH.'wp-admin/includes';
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/plugin.php', "<?php\n\$GLOBALS['uamswp_mcp_test_plugin_api_loaded'] = true;\n");
        self::dependencies();
        Functions\when('is_multisite')->justReturn(true);

        try {
            Plugin::instance();
        } finally {
            unlink($dir.'/plugin.php');
        }

        $this->assertTrue($GLOBALS['uamswp_mcp_test_plugin_api_loaded'] ?? false);
        $this->assertSame(20, has_action('wp_initialize_site', [Plugin::class, 'on_new_site']));
    }

    /**
     * @return void
     */
    public function test_on_a_multisite_new_sites_get_installed(): void
    {
        self::dependencies();
        Functions\when('is_multisite')->justReturn(true);
        // Already loaded, as it is in wp-admin: boot() requires wp-admin/includes/plugin.php only when it is not.
        Functions\when('is_plugin_active_for_network')->justReturn(true);

        Plugin::instance();

        $this->assertSame(20, has_action('wp_initialize_site', [Plugin::class, 'on_new_site']));
    }

    /**
     * @return void
     */
    public function test_in_wp_admin_the_admin_screens_are_wired(): void
    {
        self::dependencies();
        Functions\when('is_admin')->justReturn(true);
        // WordPress runs wp-admin pages from wp-admin/, not from this plugin's folder: the admin
        // classes must be required by full path, or the require finds nothing there.
        $cwd = (string) getcwd();
        chdir(sys_get_temp_dir());
        try {
            Plugin::instance();
        } finally {
            chdir($cwd);
        }

        $this->assertSame(['Audit_Log::hooks', 'Plain_Search::hooks', 'Brand_Org::hooks', 'Settings::hooks', 'Gate_Page::hooks', 'Review_Page::hooks'], $this->calls);
    }

    /* WP-CLI (absent first) ---------------------------------------------- */

    /**
     * @return void
     */
    public function test_without_wp_cli_no_command_is_added(): void
    {
        if (defined('WP_CLI')) {
            $this->markTestSkipped('WP_CLI was defined by an earlier test.');
        }

        self::dependencies();
        WP_CLI::reset();

        Plugin::instance();

        $this->assertSame([], WP_CLI::$calls);
    }

    /**
     * @return void
     */
    public function test_under_wp_cli_the_command_is_added(): void
    {
        if (! defined('WP_CLI')) {
            define('WP_CLI', true);
        }

        self::dependencies();
        WP_CLI::reset();

        Plugin::instance();

        $this->assertSame([['add_command', 'uamswp-mcp', Command::class]], WP_CLI::$calls);
    }

    /* Install ------------------------------------------------------------ */

    /**
     * @return void
     */
    public function test_install_creates_the_tables_and_the_default_settings_once(): void
    {
        Plugin::install_site();

        $this->assertSame(['Audit_Log::install', 'Review_Queue::install'], $this->calls);
        $this->assertSame(Plugin::default_settings(), $this->options[Plugin::OPTION]);

        $this->options[Plugin::OPTION] = ['allowed_users' => [7]];
        Plugin::install_site();

        $this->assertSame(['allowed_users' => [7]], $this->options[Plugin::OPTION], 'saved settings are kept');
    }

    /**
     * @return void
     */
    public function test_an_empty_saved_setting_is_still_kept(): void
    {
        $this->options[Plugin::OPTION] = [];

        Plugin::install_site();

        $this->assertSame([], $this->options[Plugin::OPTION], 'only a missing option is filled in');
    }

    /**
     * @return void
     */
    public function test_activation_on_one_site_installs_there(): void
    {
        Functions\expect('get_sites')->never();

        Plugin::activate();
        Plugin::activate(false);

        $this->assertSame(['Audit_Log::install', 'Review_Queue::install', 'Audit_Log::install', 'Review_Queue::install'], $this->calls);
    }

    /**
     * @return void
     */
    public function test_activation_on_a_multisite_without_the_network_flag_installs_on_this_site_only(): void
    {
        Functions\when('is_multisite')->justReturn(true);
        Functions\expect('get_sites')->never();

        Plugin::activate();

        $this->assertSame(['Audit_Log::install', 'Review_Queue::install'], $this->calls);
    }

    /**
     * @return void
     */
    public function test_a_network_activation_installs_on_every_site(): void
    {
        Functions\when('is_multisite')->justReturn(true);
        Functions\expect('get_sites')->once()->with(['fields' => 'ids', 'number' => 0])->andReturn(['1', '3']);
        $calls = &$this->calls;
        Functions\when('switch_to_blog')->alias(static function ($id) use (&$calls): bool {
            $calls[] = 'switch_to_blog '.var_export($id, true);

            return true;
        });
        Functions\when('restore_current_blog')->alias(static function () use (&$calls): bool {
            $calls[] = 'restore_current_blog';

            return true;
        });

        Plugin::activate(true);

        $this->assertSame(
            ['switch_to_blog 1', 'Audit_Log::install', 'Review_Queue::install', 'restore_current_blog', 'switch_to_blog 3', 'Audit_Log::install', 'Review_Queue::install', 'restore_current_blog'],
            $this->calls,
            'each site once, as an integer, and nothing more on the current site'
        );
    }

    /**
     * @return void
     */
    public function test_a_network_activation_without_multisite_installs_once(): void
    {
        Functions\when('is_multisite')->justReturn(false);
        Functions\expect('get_sites')->never();

        Plugin::activate(true);

        $this->assertSame(['Audit_Log::install', 'Review_Queue::install'], $this->calls);
    }

    /**
     * @return void
     */
    public function test_an_upgrade_installs_and_records_the_version_once(): void
    {
        $this->options['uamswp_mcp_db_version'] = '0.4.5';

        Plugin::maybe_upgrade();
        Plugin::maybe_upgrade();

        $this->assertSame(['Audit_Log::install', 'Review_Queue::install', 'update_option uamswp_mcp_db_version autoload=false'], $this->calls);
        $this->assertSame(UAMSWP_MCP_VERSION, $this->options['uamswp_mcp_db_version']);
    }

    /**
     * @return void
     */
    public function test_a_fresh_site_without_a_recorded_version_is_installed(): void
    {
        Plugin::maybe_upgrade();

        $this->assertSame(['Audit_Log::install', 'Review_Queue::install', 'update_option uamswp_mcp_db_version autoload=false'], $this->calls);
    }

    /**
     * @return void
     */
    public function test_a_new_site_is_installed_only_when_the_plugin_is_network_active(): void
    {
        $asked = [];
        $active = false;
        Functions\when('plugin_basename')->alias(static fn (string $file): string => basename(dirname($file)).'/'.basename($file));
        Functions\when('is_plugin_active_for_network')->alias(static function (string $basename) use (&$asked, &$active): bool {
            $asked[] = $basename;

            return $active;
        });
        $calls = &$this->calls;
        Functions\when('switch_to_blog')->alias(static function ($id) use (&$calls): bool {
            $calls[] = 'switch_to_blog '.var_export($id, true);

            return true;
        });
        Functions\when('restore_current_blog')->alias(static function () use (&$calls): bool {
            $calls[] = 'restore_current_blog';

            return true;
        });
        $site = (object) ['blog_id' => '12'];

        Plugin::on_new_site($site);
        $this->assertSame([], $this->calls);

        $active = true;
        Plugin::on_new_site($site);

        $this->assertSame(['switch_to_blog 12', 'Audit_Log::install', 'Review_Queue::install', 'restore_current_blog'], $this->calls);
        $basename = basename(dirname(UAMSWP_MCP_FILE)).'/uamswp-mcp.php';
        $this->assertSame([$basename, $basename], $asked, 'asked about this plugin');
    }

    /* Settings ----------------------------------------------------------- */

    /**
     * @return void
     */
    public function test_the_default_settings(): void
    {
        $this->assertSame(
            [
                'allowed_users' => [],
                'enabled_categories' => [],
                'rate_limit_reads' => 120,
                'rate_limit_writes' => 20,
                'audit_retention' => 180,
                'brandorg_editable' => false,
            ],
            Plugin::default_settings()
        );
    }

    /**
     * @return void
     */
    public function test_saved_settings_are_laid_over_the_defaults(): void
    {
        $this->options[Plugin::OPTION] = ['rate_limit_reads' => 30, 'allowed_users' => [7], 'extra' => 'kept'];

        $this->assertSame(
            ['allowed_users' => [7], 'enabled_categories' => [], 'rate_limit_reads' => 30, 'rate_limit_writes' => 20, 'audit_retention' => 180, 'brandorg_editable' => false, 'extra' => 'kept'],
            Plugin::settings()
        );
    }

    /**
     * @return void
     */
    public function test_saved_settings_that_are_not_an_array_read_as_the_defaults(): void
    {
        $this->options[Plugin::OPTION] = 'broken';
        $this->assertSame(Plugin::default_settings(), Plugin::settings());

        unset($this->options[Plugin::OPTION]);
        $this->assertSame(Plugin::default_settings(), Plugin::settings(), 'never saved');
    }

    /* Who may use the tools ---------------------------------------------- */

    /**
     * @return void
     */
    public function test_anyone_who_can_edit_posts_can_edit_content(): void
    {
        Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_posts');
        Functions\expect('get_post_type_object')->never();

        $this->assertTrue(Plugin::can_edit_any_content());
    }

    /**
     * @return void
     */
    public function test_a_provider_editor_can_edit_content(): void
    {
        Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_physicians');
        Functions\when('get_post_type_object')->alias(static fn (string $type): ?object => $type === 'provider' ? (object) ['cap' => (object) ['edit_posts' => 'edit_physicians']] : null);

        $this->assertTrue(Plugin::can_edit_any_content());
    }

    /**
     * @return void
     */
    public function test_without_either_right_or_without_find_a_doc_nobody_can(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('get_post_type_object')->justReturn((object) ['cap' => (object) ['edit_posts' => 'edit_physicians']]);
        $this->assertFalse(Plugin::can_edit_any_content());

        Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_physicians');
        Functions\when('get_post_type_object')->justReturn(null);
        $this->assertFalse(Plugin::can_edit_any_content(), 'no provider type: the provider right means nothing');
    }
}
