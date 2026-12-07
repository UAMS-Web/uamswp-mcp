<?php

declare(strict_types=1);
/**
 * Per-user rate limit over fixed one-minute windows. Neither core, the Abilities API, nor the
 * MCP Adapter ships one, so it lives here and is checked inside every ability wrapper.
 */

namespace UAMSWP\MCP\Services;

use UAMSWP\MCP\Plugin;
use WP_Error;

defined('ABSPATH') || exit;

final class Rate_Limiter
{
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; RateLimiterTest pins the window at 60 seconds, and the bucket and TTL built from it.
    // @pest-mutate-ignore: IncrementInteger, DecrementInteger
    const WINDOW = 60; // seconds

    public static function check(string $ability, bool $is_write): true|WP_Error
    {
        $settings = Plugin::settings();
        $limit = Value::int($is_write ? $settings['rate_limit_writes'] : $settings['rate_limit_reads']);
        if ($limit <= 0) {
            return true;
        }

        $user = get_current_user_id();
        $bucket = intdiv(time(), self::WINDOW);
        $key = sprintf('uamswp_mcp_rl_%d_%s_%d', $user, $is_write ? 'w' : 'r', $bucket);
        $count = Value::int(wp_cache_get($key, 'uamswp_mcp'));
        if (wp_cache_get($key, 'uamswp_mcp') === false) {
            $count = Value::int(get_transient($key));
        }

        $count++;
        wp_cache_set($key, $count, 'uamswp_mcp', self::WINDOW * 2);
        set_transient($key, $count, self::WINDOW * 2);
        if ($count > $limit) {
            return new WP_Error(
                'uamswp_rate_limited',
                sprintf('Rate limit exceeded: %d %s calls per minute.', $limit, $is_write ? 'write' : 'read'),
                [
                    'status' => 429,
                    'retry_after' => self::WINDOW - (time() % self::WINDOW),
                ]
            );
        }

        return true;
    }
}
