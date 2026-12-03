<?php

declare(strict_types=1);
use UAMSWP\MCP\Plugin;

/**
 * Plugin Name:       UAMSWP MCP
 * Plugin URI:        https://github.com/UAMS-Web/uamswp-mcp
 * Description:       Registers UAMS content operations as WordPress Abilities and exposes a curated MCP server for pages, posts, Find-a-Doc clinical content, MinervaKB articles, and People Showcase entries.
 * Version:           0.5.6
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Requires Plugins:  mcp-adapter
 * Author:            UAMS Web Services
 * Author URI:        https://communications.uams.edu/web/
 * License:           GPL-2.0-or-later
 * Text Domain:       uamswp-mcp
 */
defined('ABSPATH') || exit;

// The header's Version is the only place the release number is written.
define('UAMSWP_MCP_VERSION', get_file_data(__FILE__, ['Version' => 'Version'])['Version']);
define('UAMSWP_MCP_FILE', __FILE__);
define('UAMSWP_MCP_DIR', plugin_dir_path(__FILE__));
define('UAMSWP_MCP_URL', plugin_dir_url(__FILE__));

/**
 * Minimal PSR-4 style autoloader for the UAMSWP\MCP namespace.
 *
 * Class UAMSWP\MCP\Services\Acf_Writer maps to includes/services/class-acf-writer.php.
 */
spl_autoload_register(
    static function (string $class_name): void {
        $prefix = 'UAMSWP\\MCP\\';
        if (! str_starts_with($class_name, $prefix)) {
            return;
        }

        $relative = substr($class_name, strlen($prefix));
        $parts = explode('\\', $relative);
        $name = array_pop($parts);
        $dir = strtolower(implode('/', $parts));
        $file = 'class-'.strtolower(str_replace('_', '-', $name)).'.php';
        $path = UAMSWP_MCP_DIR.'includes/'.($dir ? $dir.'/' : '').$file;
        if (is_readable($path)) {
            require_once $path;
        }
    }
);

register_activation_hook(__FILE__, [Plugin::class, 'activate']);

add_action('plugins_loaded', [Plugin::class, 'instance'], 20);
