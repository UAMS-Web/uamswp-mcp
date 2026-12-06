<?php

/**
 * Capabilities a post type stores as something other than a string reach current_user_can() as
 * strings since the level 10 change (#64, #85).
 *
 * @see includes/class-plugin.php
 * @see includes/abilities/class-discovery.php
 * @see admin/class-gate-page.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Admin\Gate_Page;
use UAMSWP\MCP\Plugin;

require_once dirname(__DIR__, 2).'/admin/class-gate-page.php';

/**
 * A post type whose capabilities are integers, and a current_user_can() that records the type of
 * each capability it is asked about and grants only the named ones.
 *
 * @param  array<string>  $grant
 * @return ArrayObject<int, string> the recorded types, filled as the code under test runs
 */
function capability_cast_test_stubs(array $grant = []): ArrayObject
{
    $asked = new ArrayObject;
    Functions\when('get_post_type_object')->justReturn((object) ['cap' => (object) ['edit_posts' => 7, 'create_posts' => 5, 'delete_posts' => 6, 'publish_posts' => 8]]);
    Functions\when('current_user_can')->alias(static function (mixed $capability) use ($asked, $grant): bool {
        $asked[] = get_debug_type($capability);

        return in_array($capability, $grant, true);
    });

    return $asked;
}

it('asks Plugin::can_edit_any_content() about the provider capability as a string', function (): void {
    $asked = capability_cast_test_stubs();

    expect(Plugin::can_edit_any_content())->toBeFalse()
        ->and($asked->getArrayCopy())->toBe(['string', 'string']);
});

it('asks the gate page about the provider create and delete capabilities as strings', function (): void {
    $asked = capability_cast_test_stubs(['manage_options']);

    $allowed = (new ReflectionMethod(Gate_Page::class, 'allowed'))->invoke(null);

    expect($allowed)->toBeFalse()
        ->and($asked->getArrayCopy())->toBe(['string', 'string']);
});

it('asks Discovery about a post type edit capability as a string', function (): void {
    $asked = capability_cast_test_stubs();

    $can = (new ReflectionMethod(Discovery::class, 'can_edit_type'))->invoke(null, 'provider');

    expect($can)->toBeFalse()
        ->and($asked->getArrayCopy())->toBe(['string']);
});
