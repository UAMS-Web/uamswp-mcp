<?php

/**
 * The two Relevanssi functions the plugin calls after an undo, for the
 * Integration suite, whose test install does not have Relevanssi. They record
 * the call instead of indexing, in $GLOBALS['relevanssi_stand_in_indexed'].
 *
 * Like FacetWpStandIn.php, once a test file requires this the functions exist
 * for the whole run. Nothing in the plugin or the test site's other plugins
 * changes behavior when they exist; only the UAMS 2020 theme's search template
 * checks for Relevanssi, and the tests never load it.
 */

declare(strict_types=1);

if (! function_exists('relevanssi_index_doc')) {
    /**
     * @param  int|\WP_Post  $post
     * @param  mixed  $custom_fields
     */
    function relevanssi_index_doc($post, bool $remove_first = false, $custom_fields = '', bool $bypass_global_post = false): void
    {
        $GLOBALS['relevanssi_stand_in_indexed'][] = [
            'post' => $post instanceof \WP_Post ? $post->ID : (int) $post,
            'remove_first' => $remove_first,
            'custom_fields' => $custom_fields,
            'bypass_global_post' => $bypass_global_post,
        ];
    }
}

if (! function_exists('relevanssi_get_custom_fields')) {
    /** @return string[] */
    function relevanssi_get_custom_fields(): array
    {
        return ['zz_stand_in_field'];
    }
}
