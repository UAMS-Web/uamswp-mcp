<?php

/**
 * MKB_Options for the Unit suite, which has no MinervaKB.
 *
 * Answers option() from the static $options a test sets. The class lasts for the process once
 * defined, so a test that needs it absent must check class_exists() first. Required by the Unit
 * tests that need it; the Integration suite has no MinervaKB.
 */

declare(strict_types=1);

if (! class_exists('MKB_Options')) {
    final class MKB_Options
    {
        /** @var array<string, mixed> */
        public static array $options = [];

        public static function option(string $name): mixed
        {
            return self::$options[$name] ?? null;
        }
    }
}
