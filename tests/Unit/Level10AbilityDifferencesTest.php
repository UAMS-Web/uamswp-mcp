<?php

/**
 * Runtime differences the level 10 change to the abilities introduced (#64): what each one now
 * does that it did not do before.
 *
 * @see includes/abilities/class-content.php
 * @see includes/abilities/class-kb.php
 * @see includes/abilities/class-people.php
 * @see includes/abilities/class-discovery.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Content;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Abilities\Kb;
use UAMSWP\MCP\Abilities\People;

it('stops with a TypeError for permission input that is not an array, in every ability that reads input', function (): void {
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('post_type_exists')->justReturn(true);
    Functions\when('get_option')->justReturn([]);
    Functions\when('get_taxonomy')->justReturn(false);
    Functions\when('get_post_stati')->justReturn([]);

    $checked = [];
    $untyped = [];
    foreach ([Content::class, Kb::class, People::class, Discovery::class] as $class) {
        foreach ($class::definitions() as $name => $definition) {
            $permission = $definition['permission'] ?? null;
            if (! $permission instanceof Closure || (new ReflectionFunction($permission))->getNumberOfParameters() === 0) {
                continue;
            }

            $checked[] = $class.'::'.$name;
            try {
                $permission('41');
                $untyped[] = $class.'::'.$name;
            } catch (TypeError) {
                // The refusal this test asks for.
            }
        }
    }

    // At least the abilities named in the audit of #64: Content update-page, update-post,
    // set-status and trash-content, Kb update, People update.
    expect(count($checked))->toBeGreaterThanOrEqual(6)
        ->and($untyped)->toBe([]);
});

// cspell:ignore stati
