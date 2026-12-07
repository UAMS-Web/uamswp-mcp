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
     * Make a PHP notice raised during a test an error, as PHPUnit 9 did.
     *
     * PHPUnit 9 converted notices to exceptions by default. PHPUnit 11 reports them instead, and
     * fails the run on one only under failOnNotice, which phpunit.xml sets but Pest 3.8 does not
     * read: its exit status ignores notices (#128). This handler restores the PHPUnit 9 behavior
     * under either runner, so a mutant whose only symptom is a notice is still killed. A notice
     * silenced with `@` is left to the previous handler. Silencing is read as PHPUnit's own
     * handler reads it: PHPUnit lowers error_reporting() for the whole test, so the notice bit
     * alone cannot tell; `@` leaves only levels that cannot be silenced. It is installed in
     * PHPUnit's setUp() before core's set_up() runs, and removed in a finally after core's
     * tear_down(), so it spans every set_up() and tear_down() and a notice in one cannot leave
     * it installed.
     */
    protected function setUp(): void
    {
        $insuppressible = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
        $previous = null;
        $previous = set_error_handler(
            static function (int $errno, string $message, string $file = '', int $line = 0) use (&$previous, $insuppressible): bool {
                $silenced = (error_reporting() & ~$insuppressible) === 0;
                if (($errno & (E_NOTICE | E_USER_NOTICE)) !== 0 && ! $silenced) {
                    throw new \ErrorException($message, 0, $errno, $file, $line);
                }

                return is_callable($previous) ? (bool) $previous($errno, $message, $file, $line) : false;
            }
        );

        parent::setUp();
    }

    /**
     * Remove the handler setUp() installed, even when a teardown step throws.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            restore_error_handler();
        }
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
