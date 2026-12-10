<?php

declare(strict_types=1);
/**
 * Creates the curated MCP server on top of the registered abilities.
 */

namespace UAMSWP\MCP\Mcp;

use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Transport\HttpTransport;

defined('ABSPATH') || exit;

final class Server
{
    const ID = 'uamswp';

    const ROUTE = 'uamswp';

    /** @var bool Whether a request to this server's route is being dispatched. */
    // A property default is not an executable line, so no run can pick a test for its mutant.
    // @pest-mutate-ignore: FalseToTrue
    private static bool $serving = false;

    /**
     * @param  McpAdapter  $adapter
     */
    public static function register($adapter): void
    {
        add_filter('mcp_adapter_tool_call_result', [self::class, 'error_details'], 10, 3);

        // Abilities register lazily; force registration so the tool list is complete.
        if (function_exists('wp_get_abilities')) {
            wp_get_abilities();
        }

        $adapter->create_server(
            self::ID,
            'mcp',
            self::ROUTE,
            'UAMS Web Services',
            'Create and update UAMS WordPress content: pages, posts, knowledge base articles, and uamshealth.com clinical content. New content is always a draft. '.Review_Queue::HOLD_RULE.' Tell the user when that happens. To find out later what happened to a change, call uamswp-get-change with its change number; do not assume it is still waiting. An administrator can undo an applied change, except a provider or location change made before ACF Custom Database Tables was turned off.',
            Value::expect_string(UAMSWP_MCP_VERSION),
            [HttpTransport::class],
            ErrorLogMcpErrorHandler::class,
            null,
            Registry::registered_names(),
            [],
            [],
            [self::class, 'transport_permission']
        );
    }

    /**
     * The MCP Adapter sends only a WP_Error's message to the client and drops its data, which is
     * where this plugin puts field-level validation errors, unresolved-reference candidates, and
     * allowed-block lists. Fold that data into the message for this plugin's tools, so the client
     * can see what to fix.
     *
     * @param  mixed  $result
     * @param  mixed  $args
     * @param  string  $tool_name
     * @return mixed
     */
    // The default name is only compared with this plugin's prefix, so any other text behaves the same.
    // @pest-mutate-ignore: EmptyStringToNotEmpty
    public static function error_details($result, $args = null, $tool_name = '')
    {
        if (! is_wp_error($result) || ! str_starts_with((string) $tool_name, Registry::NS.'-')) {
            return $result;
        }

        // Refused before it ran (invalid input, or a permission failure inside WordPress's execute):
        // this plugin's execute wrapper never saw it, so log it here.
        Audit_Log::refused(Registry::NS.'/'.substr((string) $tool_name, strlen(Registry::NS) + 1), is_array($args) ? $args : [], $result);
        $data = $result->get_error_data();
        if (is_array($data)) {
            unset($data['status']);
        }

        if (empty($data)) {
            return $result;
        }

        $details = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new \WP_Error($result->get_error_code(), $result->get_error_message().' Details: '.$details, $result->get_error_data());
    }

    /**
     * Transport gate. Runs before any tool call: the user must be logged in (Application
     * Password over HTTPS), able to edit posts or providers, and on the allowlist when one is set.
     */
    public static function transport_permission(): bool
    {
        return self::refusal() === null;
    }

    /** Why the current user may not use this server, in words for them, or null when they may (#71). */
    public static function refusal(): ?string
    {
        if (! is_user_logged_in()) {
            return 'Log in first: connect with an Application Password.';
        }

        if (! Plugin::can_edit_any_content()) {
            return 'Your account cannot edit pages, posts or providers on this site, so it cannot use these tools.';
        }

        $allowed = Plugin::settings()['allowed_users'];
        if (empty($allowed)) {
            // No allowlist configured: administrators only, so a fresh install is safe by default.
            return current_user_can('manage_options') ? null : 'Only administrators can use these tools on this site until a site administrator lists other people in Settings > UAMSWP MCP.';
        }

        return in_array(get_current_user_id(), array_map(Value::int(...), Value::expect_array($allowed)), true) ? null : 'Your account is not on the list of people who may use these tools on this site. A site administrator can add it in Settings > UAMSWP MCP.';
    }

    /** Whether a request to this server is being handled: only then does a refused tool say why. */
    public static function serving(): bool
    {
        return self::$serving;
    }

    /**
     * Whether a REST request is for this server's route.
     *
     * @param  mixed  $request
     */
    private static function ours($request): bool
    {
        return $request instanceof \WP_REST_Request && str_starts_with($request->get_route(), '/mcp/'.self::ROUTE);
    }

    /**
     * @param  mixed  $response
     * @param  array<mixed>  $handler
     * @param  \WP_REST_Request<array<mixed>>  $request
     * @return mixed
     */
    public static function enter($response, $handler, $request)
    {
        if (self::ours($request)) {
            self::$serving = true;
        }

        return $response;
    }

    /**
     * After this server's route is handled: stop serving, and give a refused connection its reason.
     * The adapter turns a refused transport check into WordPress' bare rest_forbidden, which does
     * not say whether the account is not allowed or cannot edit at all.
     *
     * @param  mixed  $response
     * @param  array<mixed>  $handler
     * @param  \WP_REST_Request<array<mixed>>  $request
     * @return mixed
     */
    public static function leave($response, $handler, $request)
    {
        if (! self::ours($request)) {
            return $response;
        }

        self::$serving = false;
        $reason = is_user_logged_in() ? self::refusal() : null;
        if ($reason !== null && is_wp_error($response) && $response->get_error_code() === 'rest_forbidden') {
            return new \WP_Error('rest_forbidden', $reason, $response->get_error_data());
        }

        return $response;
    }
}
