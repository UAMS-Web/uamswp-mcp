<?php

/**
 * WP_Post for the Unit suite, which has no WordPress.
 *
 * Holds the properties the plugin reads, set from an array. Code that types a parameter as
 * \WP_Post, or tests a value with `instanceof \WP_Post`, needs one. Required by the Unit tests that
 * need it; the Integration suite has WordPress' own.
 */

declare(strict_types=1);

if (! class_exists('WP_Post')) {
    final class WP_Post
    {
        public mixed $ID = 0;

        public string $post_type = 'post';

        public string $post_status = 'publish';

        public string $post_title = '';

        public string $post_name = '';

        public mixed $post_parent = 0;

        public mixed $post_author = 0;

        public string $post_modified_gmt = '';

        public string $post_excerpt = '';

        public string $post_content = '';

        public string $filter = '';

        /** @param array<string, mixed>|object $props */
        public function __construct(array|object $props = [])
        {
            foreach ((array) $props as $name => $value) {
                $this->{$name} = $value;
            }
        }
    }
}
