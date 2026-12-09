<?php

/**
 * Plugin::integration(): which optional plugin each ability category waits for.
 *
 * Pinned before #29 turned its switch into a match. Each test builds its
 * own Plugin rather than calling instance(), which boots and registers hooks.
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Plugin;

it('detects Find-a-Doc from ACF and the provider post type', function (): void {
    // Defining acf() lasts for the process, so the false case leans on post_type_exists().
    Functions\when('acf')->justReturn(null);
    Functions\when('post_type_exists')->alias(static fn (string $type): bool => $type === 'provider');

    expect((new Plugin)->integration('clinical'))->toBeTrue();

    Functions\when('post_type_exists')->justReturn(false);

    expect((new Plugin)->integration('clinical'))->toBeFalse();
});

it('detects People Showcase from its post type', function (): void {
    Functions\when('post_type_exists')->alias(static fn (string $type): bool => $type === 'uamspeople');

    expect((new Plugin)->integration('people'))->toBeTrue();

    Functions\when('post_type_exists')->justReturn(false);

    expect((new Plugin)->integration('people'))->toBeFalse();
});

it('detects MinervaKB from its options class', function (): void {
    // A stand-in lasts for the process, and DiscoveryTest loads it too: the absent half only runs
    // when this test is the first to need the class.
    if (! class_exists('MKB_Options')) {
        expect((new Plugin)->integration('kb'))->toBeFalse();
    }

    require_once __DIR__.'/../Support/MkbOptionsStandIn.php';

    expect((new Plugin)->integration('kb'))->toBeTrue();
});

it('reports an unknown integration as missing', function (): void {
    Functions\when('post_type_exists')->justReturn(true);

    expect((new Plugin)->integration('unknown'))->toBeFalse()
        ->and((new Plugin)->integration(''))->toBeFalse();
});
