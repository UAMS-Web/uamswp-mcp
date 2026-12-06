<?php

/**
 * Provider_Gate::short(), which writes one side of a difference for the gate report.
 *
 * @see includes/services/class-provider-gate.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Provider_Gate;

it('names a value that cannot be encoded instead of leaving it blank', function (): void {
    // wp_json_encode() returns false for NAN.
    Functions\when('wp_json_encode')->justReturn(false);

    $short = new ReflectionMethod(Provider_Gate::class, 'short');

    expect($short->invoke(new Provider_Gate, [NAN]))->toBe('UNENCODABLE');
});
