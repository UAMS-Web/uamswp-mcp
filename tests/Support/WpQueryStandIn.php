<?php

/**
 * WP_Query for the Unit suite, which has no WordPress.
 *
 * Answers get() from the query variables it was built with, as WP_Query does. Code that tests a
 * value with `instanceof \WP_Query` and reads a query variable needs one. Required by the Unit
 * tests that need it; the Integration suite has WordPress' own.
 */

declare(strict_types=1);

if (! class_exists('WP_Query')) {
    final class WP_Query
    {
        /** @var array<mixed> The posts a test sets after construction. */
        public array $posts = [];

        /** @param array<string, mixed> $query_vars */
        public function __construct(public array $query_vars = []) {}

        public function get(string $name, mixed $default = ''): mixed
        {
            return $this->query_vars[$name] ?? $default;
        }
    }
}
