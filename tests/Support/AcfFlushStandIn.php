<?php

/**
 * ACF's acf_flush_value_cache() for the Unit suite, recording each post ID in
 * $GLOBALS['acf_flush_stand_in_flushed'] instead of clearing a cache.
 *
 * A real function rather than a Brain Monkey stand-in: Brain Monkey's stand-ins last for the whole
 * process and refuse a call no later test expected, and Change_Journal::restore() calls this
 * whenever it exists.
 */

declare(strict_types=1);

if (! function_exists('acf_flush_value_cache')) {
    function acf_flush_value_cache(int|string $post_id = 0): void
    {
        $GLOBALS['acf_flush_stand_in_flushed'][] = $post_id;
    }
}
