<?php

declare(strict_types=1);
/**
 * Keep the site-search plugins out of this plugin's own post queries.
 *
 * Relevanssi and Ajax Search Pro take over any WP_Query that has a search term. For this plugin
 * that is wrong: they return results from other sites of the network and other post types,
 * return post objects where 'fields' => 'ids' was asked for, and return nothing for post types
 * they do not index (People). Found on uamshealth.com on September 27, 2026.
 *
 * - 'suppress_filters' skips Relevanssi's posts_request block and Ajax Search Pro's
 *   posts_results override.
 * - posts_pre_query runs even with suppress_filters, so Relevanssi is told through its own
 *   relevanssi_search_ok filter to leave a flagged query alone.
 *
 * The result is WordPress's own search: this site only, the asked-for post type, title and
 * content matches, title matches first.
 */

namespace UAMSWP\MCP\Services;

defined('ABSPATH') || exit;

final class Plain_Search
{
    const FLAG = 'uamswp_mcp_plain_search';

    public static function hooks(): void
    {
        add_filter('relevanssi_search_ok', [self::class, 'relevanssi_search_ok'], 10, 2);
    }

    /**
     * The statuses content can be in on this site: every registered public or editorial status,
     * which on uamshealth.com includes Edit Flow's inactive, pending-review, and
     * temporarily-removed (2,112 providers are inactive). ACF's internal acf-disabled is left out.
     *
     * @return string[]
     */
    public static function content_statuses(): array
    {
        return array_values(array_diff(get_post_stati(['internal' => false]), ['acf-disabled']));
    }

    /**
     * WP_Query / get_posts() arguments, marked for WordPress's own search.
     *
     * @param  array<mixed>  $args
     * @return array<mixed>
     */
    public static function args(array $args): array
    {
        $args['suppress_filters'] = true;
        $args[self::FLAG] = true;

        return $args;
    }

    /**
     * @param  bool  $ok
     * @param  mixed  $query
     * @return mixed
     */
    public static function relevanssi_search_ok($ok, $query)
    {
        return ($query instanceof \WP_Query && $query->get(self::FLAG)) ? false : $ok;
    }
}
