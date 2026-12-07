<?php

/**
 * Base case for every Integration test.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Support;

use WP_UnitTest_Factory;
use WP_UnitTestCase;

/**
 * WordPress' test case, adapted to run on PHPUnit 11 under Pest 3 (#128).
 *
 * Loaded by tests/Integration/bootstrap.php once WordPress is up; it cannot be
 * autoloaded earlier, because its parent does not exist until then.
 *
 * Two of core's methods reach PHPUnit APIs that PHPUnit 10 removed, and both are
 * replaced here: expectDeprecated() and checkRequirements(). The same two
 * overrides let UAMS-Web/aether-wordpress-migration-api run wp-phpunit on
 * PHPUnit 11.5.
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
     * Wire the deprecation hooks without parsing docblock annotations.
     *
     * Core reads the expected-deprecation annotations here through
     * PHPUnit\Util\Test::parseTestMethodAnnotations(), which PHPUnit 10
     * removed, so every test would error in set_up(). No test in this suite
     * uses those annotations: the ones that expect a deprecation call
     * setExpectedDeprecated() or setExpectedIncorrectUsage(), which fill the
     * same lists. The hooks are core's, unchanged, because
     * expectedDeprecated() reconciles against what they record after each test.
     */
    public function expectDeprecated(): void
    {
        add_action('deprecated_function_run', [$this, 'deprecated_function_run'], 10, 3);
        add_action('deprecated_argument_run', [$this, 'deprecated_function_run'], 10, 3);
        add_action('deprecated_class_run', [$this, 'deprecated_function_run'], 10, 3);
        add_action('deprecated_file_included', [$this, 'deprecated_function_run'], 10, 4);
        add_action('deprecated_hook_run', [$this, 'deprecated_function_run'], 10, 4);
        add_action('doing_it_wrong_run', [$this, 'doing_it_wrong_run'], 10, 3);

        add_action('deprecated_function_trigger_error', '__return_false');
        add_action('deprecated_argument_trigger_error', '__return_false');
        add_action('deprecated_class_trigger_error', '__return_false');
        add_action('deprecated_file_trigger_error', '__return_false');
        add_action('deprecated_hook_trigger_error', '__return_false');
        add_action('doing_it_wrong_trigger_error', '__return_false');
    }

    /**
     * Replace a core method that has done nothing since PHPUnit 7.
     *
     * Core marks it deprecated as of WordPress 5.9. Its docblock names a group
     * annotation in prose, which PHPUnit's metadata parser reads as real
     * metadata: a deprecation on every run under PHPUnit 11.
     */
    protected function checkRequirements(): void {}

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
