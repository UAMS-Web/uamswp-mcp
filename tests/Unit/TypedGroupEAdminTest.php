<?php

/**
 * Narrowing on the settings page: every listed user is an object.
 *
 * @see admin/class-settings.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Admin\Settings;

// Plugin::boot() requires the admin classes by path in wp-admin; the autoloader only maps includes/.
require_once dirname(__DIR__, 2).'/admin/class-settings.php';

it('stops where the users are read when one is not an object', function (): void {
    Functions\when('get_post_type_object')->justReturn(null);
    Functions\when('get_users')->justReturn([null]);
    $eligible = new ReflectionMethod(Settings::class, 'eligible_users');

    expect(static fn () => $eligible->invoke(null))->toThrow(TypeError::class, 'Expected an object, null given');
});
