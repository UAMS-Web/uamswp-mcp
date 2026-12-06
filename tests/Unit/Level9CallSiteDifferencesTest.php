<?php

/**
 * Level 9 differences at call sites, for input a site would not normally produce: what each one
 * now does that it did not do before (#55).
 *
 * @see includes/abilities/class-discovery.php
 * @see includes/abilities/class-clinical.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Clinical;
use UAMSWP\MCP\Abilities\Discovery;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

it('reads a taxonomy that is an array as "Array", with one warning at user level', function (): void {
    Functions\when('taxonomy_exists')->justReturn(false);

    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = [$level, $message];

        return true;
    });
    try {
        $result = Discovery::list_terms(['taxonomy' => ['x']]);
    } finally {
        restore_error_handler();
    }

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_message())->toBe('Taxonomy Array is not registered on this site.')
        ->and($warnings)->toBe([[E_USER_WARNING, 'Array to string conversion']]);
});

it('hands current_user_can() capabilities as strings, whatever the post type object holds', function (): void {
    Functions\when('get_post_type_object')->justReturn((object) ['cap' => (object) ['edit_posts' => true, 'publish_posts' => 5]]);

    $caps = (new ReflectionMethod(Clinical::class, 'caps'))->invoke(null, 'provider');

    expect($caps)->toBe(['edit' => '1', 'publish' => '5']);
});
