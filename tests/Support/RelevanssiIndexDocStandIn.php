<?php

/**
 * Relevanssi's relevanssi_index_doc(), recording the call instead of indexing, in
 * $GLOBALS['relevanssi_stand_in_indexed'].
 *
 * RelevanssiStandIn.php requires this and adds relevanssi_get_custom_fields(). It is a file of its
 * own so a Unit test can load this function without the other, the one case where the plugin must
 * not call it (ChangeJournalTest). Once required, the function exists for the whole run.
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
