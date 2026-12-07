<?php

/**
 * WP_Term for the Unit suite, which has no WordPress.
 *
 * Holds the properties the plugin reads, set from an array. Code that tests a value with
 * `instanceof \WP_Term` needs one. Required by the Unit tests that need it; the Integration suite
 * has WordPress' own.
 */

declare(strict_types=1);

if (! class_exists('WP_Term')) {
    final class WP_Term
    {
        public mixed $term_id = 0;

        public mixed $name = '';

        public mixed $slug = '';

        public string $taxonomy = '';

        /** @param array<string, mixed> $props */
        public function __construct(array $props = [])
        {
            foreach ($props as $name => $value) {
                $this->{$name} = $value;
            }
        }
    }
}
