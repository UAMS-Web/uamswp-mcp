<?php

/**
 * WP_Error for the Unit suite, which has no WordPress.
 *
 * Carries the constructor and the three readers the plugin's admin pages use.
 * Brain Monkey's is_wp_error() checks for this class. Required by the Unit
 * tests that need it; the Integration suite has WordPress' own.
 */

declare(strict_types=1);

if (! class_exists('WP_Error')) {
    final class WP_Error
    {
        public function __construct(private string $code = '', private string $message = '', private mixed $data = '') {}

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_data(): mixed
        {
            return $this->data;
        }
    }
}
