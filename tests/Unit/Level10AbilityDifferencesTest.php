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

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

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

it('hands current_user_can the publish capability as a string, whatever type the post type stores', function (): void {
    $asked = [];
    Functions\when('get_post')->justReturn((object) ['ID' => 41, 'post_type' => 'page']);
    Functions\when('get_post_type_object')->justReturn((object) [
        'cap' => (object) ['publish_posts' => 5],
        'labels' => (object) ['name' => 'Pages'],
    ]);
    Functions\when('get_post_status_object')->justReturn(false);
    Functions\when('current_user_can')->alias(static function (mixed $capability) use (&$asked): bool {
        $asked[] = get_debug_type($capability);

        return false;
    });

    $result = Content::set_status(['post_id' => 41, 'status' => 'publish']);

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_code())->toBe('uamswp_forbidden')
        ->and($asked)->toBe(['string']);
});
