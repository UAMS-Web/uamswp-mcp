<?php

/**
 * WP_Hook for the Unit suite, which has no WordPress: a bag of callbacks by priority, and a plugin
 * namespace class whose name Provider_Gate::custom_tables_write() looks for.
 *
 * Required by the tests that need it; the Integration suite has WordPress' own.
 */

declare(strict_types=1);

namespace {
    if (! class_exists('WP_Hook')) {
        final class WP_Hook
        {
            /** @param array<int, array<mixed>> $callbacks */
            public function __construct(public array $callbacks = []) {}
        }
    }
}

namespace ACFCustomDatabaseTables {
    if (! class_exists(Intercept::class)) {
        final class Intercept
        {
            public function save(): void {}
        }
    }
}
