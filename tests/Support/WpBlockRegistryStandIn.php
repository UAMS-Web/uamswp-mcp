<?php

/**
 * WP_Block_Type_Registry for the Unit suite, which has no WordPress.
 *
 * A singleton holding the registered block names, set by the test through $names. Required by the
 * Unit tests that need it; the Integration suite has WordPress' own.
 */

declare(strict_types=1);

if (! class_exists('WP_Block_Type_Registry')) {
    final class WP_Block_Type_Registry
    {
        /** @var list<string> */
        public static array $names = [];

        private static ?self $instance = null;

        public static function get_instance(): self
        {
            return self::$instance ??= new self;
        }

        public function is_registered(string $name): bool
        {
            return in_array($name, self::$names, true);
        }

        /** @return array<string, object> */
        public function get_all_registered(): array
        {
            $all = [];
            foreach (self::$names as $name) {
                $all[$name] = new stdClass;
            }

            return $all;
        }
    }
}
