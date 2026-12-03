<?php

declare(strict_types=1);

/**
 * PHPStan bootstrap for runtime-defined plugin constants.
 *
 * `UAMSWP_MCP_DIR` and `UAMSWP_MCP_URL` are defined at runtime in `uamswp-mcp.php`
 * from `plugin_dir_path()` and `plugin_dir_url()`, which PHPStan does not evaluate
 * when discovering symbols.
 */
if (! defined('UAMSWP_MCP_DIR')) {
    define('UAMSWP_MCP_DIR', __DIR__.'/');
}

if (! defined('UAMSWP_MCP_URL')) {
    define('UAMSWP_MCP_URL', 'https://example.test/wp-content/plugins/uamswp-mcp/');
}
