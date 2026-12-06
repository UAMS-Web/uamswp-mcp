<?php

declare(strict_types=1);
/**
 * Audit trail for every ability invocation.
 *
 * Stores who, what, which post, an input hash and the field names touched, outcome, and
 * duration. Never stores full input payloads (a pasted PHI mistake must not be persisted
 * twice). WordPress 7.1's wp_ability_invoked also records denied and invalid attempts.
 */

namespace UAMSWP\MCP\Services;

use UAMSWP\MCP\Plugin;

defined('ABSPATH') || exit;

final class Audit_Log
{
    const TABLE = 'uamswp_mcp_audit';

    const META = '_uamswp_mcp_origin';

    public static function table(): string
    {
        $wpdb = Value::db();

        return $wpdb->prefix.self::TABLE;
    }

    public static function install(): void
    {
        $wpdb = Value::db();
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta(
            "CREATE TABLE {$table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				created_at DATETIME NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				ability VARCHAR(120) NOT NULL,
				post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				outcome VARCHAR(20) NOT NULL,
				input_hash CHAR(40) NOT NULL DEFAULT '',
				fields TEXT NULL,
				message TEXT NULL,
				duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
				request_id VARCHAR(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY user_ability (user_id, ability),
				KEY post_id (post_id)
			) {$charset};"
        );
    }

    public static function hooks(): void
    {
        // WP 7.1: fires for every invocation including denied/invalid ones.
        add_action('wp_ability_invoked', [self::class, 'on_invoked'], 10, 2);
        add_action('uamswp_mcp_daily', [self::class, 'purge']);
        if (! wp_next_scheduled('uamswp_mcp_daily')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'uamswp_mcp_daily');
        }
    }

    /** @var array<string,bool> "ability|user" pairs that already have a finished row in this request. */
    private static array $recorded = [];

    /** request_id()'s value, made once per request. */
    private static ?string $request_id = null;

    /** Has this ability already been recorded (not just attempted) for the current user in this request? */
    public static function recorded(string $ability): bool
    {
        return ! empty(self::$recorded[$ability.'|'.get_current_user_id()]);
    }

    /**
     * Record a call that was refused before it ran: permission denied or invalid input. WordPress
     * 7.1 reports these through wp_ability_invoked; 7.0 (uamshealth.com production) has no such
     * hook, so the permission check and the MCP result filter call this. Once per ability per
     * request, so a call is never logged twice.
     *
     * @param  array<mixed>  $input
     */
    public static function refused(string $ability, array $input, \WP_Error $why): void
    {
        if (! str_starts_with($ability, 'uamswp/') || self::recorded($ability)) {
            return;
        }

        self::record($ability, $input, $why, 0.0);
    }

    /**
     * @param  string|\WP_Ability  $ability
     * @param  mixed  $input
     */
    public static function on_invoked($ability, $input = null): void
    {
        $name = is_object($ability) ? $ability->get_name() : (string) $ability;
        // Already logged in this request (a refused call is logged from the permission check, which
        // the MCP Adapter runs before execute): an 'attempt' row now would never be filled in.
        if (! str_starts_with($name, 'uamswp/') || self::recorded($name)) {
            return;
        }

        // Only record here when the wrapped execute callback will not (denied or invalid).
        // The wrapper records success/error itself with richer data; to avoid duplicates we
        // tag the request and let record() overwrite the pending row.
        self::insert($name, $input, 'attempt', '', 0);
    }

    /**
     * Called by the ability wrapper after execution.
     *
     * @param  mixed  $result  array or WP_Error.
     */
    /**
     * @param  array<mixed>  $input
     * @param  mixed  $result
     * @param  string  $note  Message for a call that did not fail, such as "Change #4." on a review
     *                        action (#69). Never input text: IDs and fixed words only.
     */
    public static function record(string $ability, array $input, $result, float $seconds, string $note = ''): void
    {
        $wpdb = Value::db();
        self::$recorded[$ability.'|'.get_current_user_id()] = true;
        if (is_wp_error($result)) {
            $outcome = 'error';
        } elseif (is_array($result) && ! empty($result['held_for_review'])) {
            $outcome = 'held';
        } else {
            $outcome = ! empty($input['dry_run']) ? 'dry_run' : 'ok';
        }

        $message = is_wp_error($result) ? $result->get_error_message() : $note;
        $post_id = 0;
        if (is_array($result) && ! empty($result['post_id'])) {
            $post_id = Value::int($result['post_id']);
        } elseif (! empty($input['post_id'])) {
            $post_id = Value::int($input['post_id']);
        }

        // Upgrade the 'attempt' row written by wp_ability_invoked in this request, if any.
        $request_id = self::request_id();
        $pending = $wpdb->get_var(Value::prepare('SELECT id FROM '.self::table()." WHERE request_id = %s AND ability = %s AND outcome = 'attempt' ORDER BY id DESC LIMIT 1", $request_id, $ability)); // phpcs:ignore WordPress.DB
        if ($pending) {
            $wpdb->update( // phpcs:ignore WordPress.DB
                self::table(),
                [
                    'outcome' => $outcome,
                    'post_id' => $post_id,
                    'message' => mb_substr($message, 0, 2000),
                    'duration_ms' => (int) round($seconds * 1000),
                    'fields' => self::field_names($input),
                    'input_hash' => self::hash($input),
                ],
                ['id' => (int) $pending]
            );
        } else {
            self::insert($ability, $input, $outcome, $message, (int) round($seconds * 1000), $post_id);
        }

        if ($outcome === 'ok' && $post_id && ! str_starts_with($ability, 'uamswp/get') && ! str_starts_with($ability, 'uamswp/list')) {
            // Provenance badge for editors: this record was touched through MCP.
            update_post_meta(
                $post_id,
                self::META,
                wp_json_encode(
                    [
                        'user' => get_current_user_id(),
                        'ability' => $ability,
                        'time' => time(),
                    ]
                )
            );
        }
    }

    /**
     * @param  mixed  $input
     */
    private static function insert(string $ability, $input, string $outcome, string $message, int $ms, int $post_id = 0): void
    {
        $wpdb = Value::db();
        $input = is_array($input) ? $input : [];
        $wpdb->insert( // phpcs:ignore WordPress.DB
            self::table(),
            [
                'created_at' => current_time('mysql', true),
                'user_id' => get_current_user_id(),
                'ability' => $ability,
                'post_id' => $post_id ?: Value::int($input['post_id'] ?? 0),
                'outcome' => $outcome,
                'input_hash' => self::hash($input),
                'fields' => self::field_names($input),
                'message' => mb_substr($message, 0, 2000),
                'duration_ms' => $ms,
                'request_id' => self::request_id(),
            ]
        );
    }

    /**
     * @param  array<mixed>  $input
     */
    private static function hash(array $input): string
    {
        $json = wp_json_encode($input);

        // Input that cannot be encoded still gets a hash of its own.
        return sha1($json === false ? serialize($input) : $json); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
    }

    /**
     * @param  array<mixed>  $input
     */
    private static function field_names(array $input): string
    {
        $names = array_keys($input);
        if (isset($input['fields']) && is_array($input['fields'])) {
            $names = array_merge(
                $names,
                array_map(
                    static fn (int|string $n): string => 'fields.'.$n,
                    array_keys($input['fields'])
                )
            );
        }

        return implode(',', $names);
    }

    private static function request_id(): string
    {
        self::$request_id ??= isset($_SERVER['HTTP_MCP_SESSION_ID']) ? sanitize_text_field(Value::text(wp_unslash($_SERVER['HTTP_MCP_SESSION_ID']))).':'.substr(wp_generate_uuid4(), 0, 8) : wp_generate_uuid4(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() is applied.

        return self::$request_id;
    }

    public static function purge(): void
    {
        $wpdb = Value::db();
        $days = Value::int(Plugin::settings()['audit_retention']);
        $wpdb->query(Value::expect_string(Value::prepare('DELETE FROM '.self::table().' WHERE created_at < %s', gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)))); // phpcs:ignore WordPress.DB
    }

    /**
     * Recent rows for the admin screen and the list-audit ability.
     *
     * @return array<mixed>
     */
    public static function recent(int $limit = 100, int $user_id = 0): array
    {
        $wpdb = Value::db();
        $sql = 'SELECT * FROM '.self::table();
        if ($user_id) {
            $sql .= $wpdb->prepare(' WHERE user_id = %d', $user_id);
        }

        $sql .= $wpdb->prepare(' ORDER BY id DESC LIMIT %d', $limit);

        return (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB
    }
}
