<?php

/**
 * Pest configuration, for the Unit suite.
 *
 * The Integration suite is class-based PHPUnit 11.5 under tests/Integration, run
 * by its own Composer setup's Pest 3.8; this file never loads it.
 */

declare(strict_types=1);

use UamswpMcp\Tests\Support\UnitTestCase;

/*
 * Every Unit test, Pest function or PHPUnit class, runs on UnitTestCase.
 *
 * The existing classes already extend it; this binds new Pest tests to the
 * same case, so there is one Brain Monkey setup and teardown, not two.
 * UnitTestCase's setUp() defines WordPress' hook functions and arms Patchwork;
 * its tearDown() verifies every expectation a test set (a `->once()` that never
 * happened fails there) and removes every mock. MockeryPHPUnitIntegration adds
 * those expectations to the assertion count, so a test whose only check is
 * `Functions\expect(...)->once()` is not reported as risky under failOnRisky.
 */
pest()->extend(UnitTestCase::class)->in('Unit');
