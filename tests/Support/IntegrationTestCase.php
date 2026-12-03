<?php

/**
 * Base case for every Integration test.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Support;

use WP_UnitTest_Factory;
use WP_UnitTestCase;

/**
 * WordPress' test case, unchanged, on the PHPUnit 9.6 its test suite supports.
 *
 * Loaded by tests/Integration/bootstrap.php once WordPress is up; it cannot be
 * autoloaded earlier, because its parent does not exist until then.
 *
 * The Integration suite runs from its own Composer setup on PHPUnit 9.6, so it
 * needs no adapter: core's expectDeprecated() and checkRequirements() work as
 * shipped. A suite moved onto PHPUnit 10 or later would need one, and that move
 * waits on WordPress supporting it (UAMS-Web/uams-claude-skills#124).
 */
abstract class IntegrationTestCase extends WP_UnitTestCase
{
    /**
     * The fixture factory, typed for callers that want a named return type.
     *
     * @return WP_UnitTest_Factory
     */
    public static function factory()
    {
        return parent::factory();
    }

    /**
     * Wait for the next minute when $seconds or fewer are left in this one.
     *
     * Rate_Limiter counts calls in one-minute windows, so calls a test expects
     * counted together must not straddle a minute. Call this right before the
     * first of them; they then have at least 57 seconds by default.
     */
    protected static function same_minute(int $seconds = 3): void
    {
        $left = 60 - (time() % 60);
        if ($left <= $seconds) {
            sleep($left);
        }
    }
}

// cspell:ignore autoloaded
