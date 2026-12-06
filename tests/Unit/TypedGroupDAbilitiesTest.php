<?php

/**
 * Narrowing in the ability definitions: a permission check takes the input array the registry
 * hands it.
 *
 * @see includes/abilities/class-content.php
 * @see includes/abilities/class-registry.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Content;
use UAMSWP\MCP\Abilities\People;

it('stops with a TypeError for permission input that is not an array', function (): void {
    Functions\expect('current_user_can')->once()->with('edit_post', 41)->andReturn(true);
    $permission = Content::definitions()['update-page']['permission'];

    expect($permission(['post_id' => '41']))->toBeTrue()
        ->and(static fn () => $permission('41'))->toThrow(TypeError::class);
});

it('reads a custom field a filter hands back as an ArrayAccess object', function (): void {
    Functions\when('apply_filters')->justReturn(['x' => new ArrayObject(['key' => '_x', 'label' => 'X'])]);

    expect(People::fields())->toBe(['x' => ['key' => '_x', 'label' => 'X', 'type' => 'text']]);
});
