<?php

declare(strict_types=1);
/**
 * Plugin bootstrap.
 */

namespace UAMSWP\MCP;

use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Admin\Gate_Page;
use UAMSWP\MCP\Admin\Review_Page;
use UAMSWP\MCP\Admin\Settings;
use UAMSWP\MCP\Cli\Command;
use UAMSWP\MCP\Mcp\Server;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Brand_Org;
use UAMSWP\MCP\Services\Plain_Search;
use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;
use WP\MCP\Core\McpAdapter;

// Runs as the file loads, before any test starts, so no test covers it.
// @pest-mutate-ignore: BooleanOrToBooleanAnd
defined('ABSPATH') || exit;

/**
 * Wires dependency checks, ability registration, the MCP server, CLI, and admin.
 */
final class Plugin
{
    const OPTION = 'uamswp_mcp_settings';

    private static ?Plugin $instance = null;

    public static function instance(): Plugin
    {
        if (! self::$instance instanceof Plugin) {
            self::$instance = new self;
            self::$instance->boot();
        }

        return self::$instance;
    }

    /**
     * Activation. On a network activation, install per site; new sites are covered by the
     * wp_initialize_site hook registered in boot().
     */
    public static function activate(bool $network_wide = false): void
    {
        if ($network_wide && is_multisite()) {
            /** @var list<int|numeric-string> $site_ids */
            $site_ids = get_sites(
                [
                    'fields' => 'ids',
                    'number' => 0,
                ]
            );
            foreach ($site_ids as $blog_id) {
                switch_to_blog((int) $blog_id);
                self::install_site();
                restore_current_blog();
            }

            return;
        }

        self::install_site();
    }

    public static function install_site(): void
    {
        Audit_Log::install();
        Review_Queue::install();
        if (get_option(self::OPTION) === false) {
            add_option(self::OPTION, self::default_settings());
        }
    }

    public static function maybe_upgrade(): void
    {
        if (get_option('uamswp_mcp_db_version') !== UAMSWP_MCP_VERSION) {
            self::install_site();
            update_option('uamswp_mcp_db_version', UAMSWP_MCP_VERSION, false);
        }
    }

    /** @param \WP_Site $site */
    public static function on_new_site($site): void
    {
        if (! is_plugin_active_for_network(plugin_basename(UAMSWP_MCP_FILE))) {
            return;
        }

        switch_to_blog((int) $site->blog_id);
        self::install_site();
        restore_current_blog();
    }

    /**
     * @return array<mixed>
     */
    public static function default_settings(): array
    {
        return [
            'allowed_users' => [],   // user IDs permitted to reach the MCP transport.
            'enabled_categories' => [],   // empty = all detected categories enabled.
            'rate_limit_reads' => 120,       // per minute per user.
            'rate_limit_writes' => 20,        // per minute per user.
            'audit_retention' => 180,       // days.
            'brandorg_editable' => false,     // show providers' Brand organization in wp-admin (see Services\Brand_Org).
        ];
    }

    /**
     * Can the current user edit some content this plugin writes? edit_posts covers pages, posts,
     * and the KB; Find-a-Doc's provider capability covers roles such as doc_editor that edit
     * providers but not posts (decided September 27, 2026: allowlisted people with provider rights
     * may use the tools).
     */
    public static function can_edit_any_content(): bool
    {
        if (current_user_can('edit_posts')) {
            return true;
        }

        $provider = get_post_type_object('provider');

        return $provider && current_user_can(Value::str($provider->cap->edit_posts));
    }

    /**
     * @return array<mixed>
     */
    public static function settings(): array
    {
        $saved = get_option(self::OPTION, []);

        return array_merge(self::default_settings(), is_array($saved) ? $saved : []);
    }

    private function boot(): void
    {
        if (! $this->dependencies_met()) {
            return;
        }

        add_action('wp_abilities_api_categories_init', [Registry::class, 'register_categories']);
        add_action('wp_abilities_api_init', [Registry::class, 'register_abilities']);
        add_action('mcp_adapter_init', [Server::class, 'register']);
        // Know when a request to the uamswp server is being handled, and give its 403 a reason (#71).
        add_filter('rest_request_before_callbacks', [Server::class, 'enter'], 10, 3);
        add_filter('rest_request_after_callbacks', [Server::class, 'leave'], 10, 3);
        add_filter('mcp_adapter_create_default_server', '__return_false');

        // A zip upgrade does not rerun activation; create any new tables when the version changes.
        add_action('init', [self::class, 'maybe_upgrade'], 5);
        Audit_Log::hooks();
        Plain_Search::hooks();
        Brand_Org::hooks();

        if (is_multisite()) {
            if (! function_exists('is_plugin_active_for_network')) {
                require_once ABSPATH.'wp-admin/includes/plugin.php';
            }

            add_action('wp_initialize_site', [self::class, 'on_new_site'], 20);
        }

        if (is_admin()) {
            require_once UAMSWP_MCP_DIR.'admin/class-settings.php';
            Settings::hooks();
            require_once UAMSWP_MCP_DIR.'admin/class-gate-page.php';
            Gate_Page::hooks();
            require_once UAMSWP_MCP_DIR.'admin/class-review-page.php';
            Review_Page::hooks();
        }

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('uamswp-mcp', Command::class);
        }
    }

    /**
     * Integration detection is lazy because other plugins register their post types and
     * classes on init, after this plugin boots on plugins_loaded.
     */
    public function integration(string $name): bool
    {
        return match ($name) {
            'clinical' => function_exists('acf') && post_type_exists('provider'),
            'kb' => class_exists('MKB_Options'),
            // Not uamspeople_taxonomy_slots(): the released People Showcase (2.2.6.4) lacks it. See People::taxonomies().
            'people' => post_type_exists('uamspeople'),
            default => false,
        };
    }

    private function dependencies_met(): bool
    {
        $missing = [];
        if (! function_exists('wp_register_ability')) {
            $missing[] = 'WordPress 6.9 or later (Abilities API)';
        }

        if (! class_exists(McpAdapter::class)) {
            $missing[] = 'MCP Adapter plugin';
        }

        if ($missing !== []) {
            add_action(
                'admin_notices',
                static function () use ($missing): void {
                    echo '<div class="notice notice-error"><p><strong>UAMSWP MCP</strong> is inactive. Missing: '.esc_html(implode(', ', $missing)).'.</p></div>';
                }
            );

            return false;
        }

        return true;
    }
}
