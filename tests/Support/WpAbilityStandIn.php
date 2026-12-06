<?php

/**
 * WP_Ability for the Unit suite, which has no WordPress.
 *
 * An empty base class: a test's stand-in ability extends it and adds the methods
 * the code under test calls. The plugin tests an ability lookup with
 * `instanceof WP_Ability`, so a stand-in must be one. Required by the Unit tests
 * that need it; the Integration suite has WordPress' own.
 */

declare(strict_types=1);

if (! class_exists('WP_Ability')) {
    class WP_Ability {}
}
