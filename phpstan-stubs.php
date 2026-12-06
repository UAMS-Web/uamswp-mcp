<?php

declare(strict_types=1);

/**
 * PHPStan symbol stubs for the WordPress 7.0 Abilities API, the MCP Adapter plugin and
 * ACF PRO, none of which php-stubs/wordpress-stubs 6.8 includes. The plugin calls each of
 * them only where the integration is active, so the analysis needs the symbols, not the code.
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

    if (! function_exists('wp_register_ability')) {
        /**
         * @param  array<string, mixed>  $args
         */
        function wp_register_ability(string $name, array $args): ?WP_Ability
        {
            return null;
        }
    }

    if (! function_exists('wp_register_ability_category')) {
        /**
         * @param  array<string, mixed>  $args
         */
        function wp_register_ability_category(string $slug, array $args): mixed
        {
            return null;
        }
    }

    if (! function_exists('wp_get_abilities')) {
        /**
         * @return array<string, WP_Ability>
         */
        function wp_get_abilities(): array
        {
            return [];
        }
    }

    if (! function_exists('wp_get_ability')) {
        function wp_get_ability(string $name): ?WP_Ability
        {
            return null;
        }
    }

    if (! function_exists('get_field')) {
        /** ACF PRO: a field's value by field key or name. */
        function get_field(mixed $selector, mixed $post_id = false, bool $format_value = true, bool $escape_html = false): mixed
        {
            return null;
        }
    }

    if (! function_exists('acf_get_fields')) {
        /**
         * ACF PRO: the fields of a group or parent field, or false when it has none.
         *
         * @return array<int, array<string, mixed>>|false
         */
        function acf_get_fields(mixed $parent): array|false
        {
            return false;
        }
    }

    if (! function_exists('acf_get_validation_errors')) {
        /**
         * ACF PRO: the validation errors recorded by acf_validate_values(), or false when there are none.
         *
         * @return array<int, array<string, mixed>>|false
         */
        function acf_get_validation_errors(): array|false
        {
            return false;
        }
    }

    if (! function_exists('acf_save_post')) {
        /**
         * ACF PRO: saves submitted values the way the admin form save does.
         *
         * @param  array<mixed>|null  $values
         */
        function acf_save_post(int|string $post_id = 0, ?array $values = null): bool
        {
            return true;
        }
    }

    if (! function_exists('acf_validate_values')) {
        /**
         * ACF PRO: validates values and records the errors for acf_get_validation_errors().
         *
         * @param  array<mixed>  $values
         */
        function acf_validate_values(array $values, string $input_prefix = ''): bool
        {
            return true;
        }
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

namespace WP\MCP\Transport {
    if (! class_exists(HttpTransport::class)) {
        class HttpTransport {}
    }
}

namespace WP\MCP\Infrastructure\ErrorHandling {
    if (! class_exists(ErrorLogMcpErrorHandler::class)) {
        class ErrorLogMcpErrorHandler {}
    }
}
