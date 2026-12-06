<?php

/**
 * Provider_Gate::write_twin() with a reference that is not there.
 *
 * @see includes/services/class-provider-gate.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Provider_Gate;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

it('writes no twin of a provider that does not exist', function (): void {
    Functions\when('get_post')->justReturn(null);
    Functions\expect('get_post_thumbnail_id')->never();

    $twin = (new Provider_Gate)->write_twin(999, []);

    expect($twin)->toBeInstanceOf(WP_Error::class)
        ->and($twin->get_error_code())->toBe('uamswp_no_post');
});
