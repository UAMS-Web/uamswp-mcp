<?php

declare(strict_types=1);

/**
 * PHPStan symbol stubs for WordPress 7.0 Abilities API and the MCP Adapter plugin,
 * which are not included in php-stubs/wordpress-stubs 6.8.
 */

namespace {
    if (! class_exists('WP_Ability')) {
        class WP_Ability
        {
            public function get_name(): string
            {
                return '';
            }
        }
    }

    if (! function_exists('uamspeople_save_info')) {
        /** External UAMSWP People Showcase save_post_uamspeople hook callback. */
        function uamspeople_save_info(): void {}
    }
}

namespace WP\MCP\Core {
    if (! class_exists(McpAdapter::class)) {
        class McpAdapter
        {
            /**
             * @param  array<int, class-string>  $transports
             * @param  array<int, string>  $tools
             * @param  array<int, string>  $resources
             * @param  array<int, string>  $prompts
             */
            public function create_server(
                string $server_id,
                string $server_route_namespace,
                string $server_route,
                string $server_name,
                string $server_description,
                string $server_version,
                array $transports,
                ?string $error_handler = null,
                ?string $observability_handler = null,
                array $tools = [],
                array $resources = [],
                array $prompts = [],
                ?callable $transport_permission_callback = null
            ): mixed {
                return null;
            }
        }
    }
}
