<?php

/**
 * Kb with MinervaKB absent: the defaults, and the definitions pinned against
 * tests/Unit/fixtures/kb-definitions.json.
 *
 * The file name sorts before every test that loads the MKB_Options stand-in (DiscoveryTest, KbTest),
 * because a class cannot be unloaded and class_exists() cannot be stubbed: each test here fails loudly
 * if the class is already defined, rather than quietly covering nothing.
 *
 * @see includes/abilities/class-kb.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Kb;

/**
 * A snapshot of an ability set with every callable replaced by a marker.
 *
 * @param  array<mixed>  $value
 * @return array<mixed>
 */
function kb_mark(array $value): array
{
    $out = [];
    foreach ($value as $key => $item) {
        if ($item instanceof Closure) {
            $out[$key] = '__closure__';
        } elseif (is_array($item) && count($item) === 2 && is_string($item[0] ?? null) && is_string($item[1] ?? null) && class_exists($item[0]) && method_exists($item[0], $item[1])) {
            $out[$key] = '__callable__:'.$item[0].'::'.$item[1];
        } elseif (is_array($item)) {
            $out[$key] = kb_mark($item);
        } else {
            $out[$key] = $item;
        }
    }

    return $out;
}

it('falls back to kb, kbtopic and kbtag when MinervaKB is not loaded', function (): void {
    expect(class_exists('MKB_Options'))->toBeFalse()
        ->and(Kb::article_type())->toBe('kb')
        ->and(Kb::topic_tax())->toBe('kbtopic')
        ->and(Kb::tag_tax())->toBe('kbtag');
});

it('defines no abilities when the article type is not registered, and asks for that type', function (): void {
    expect(class_exists('MKB_Options'))->toBeFalse();
    $asked = [];
    Functions\when('post_type_exists')->alias(static function (string $type) use (&$asked): bool {
        $asked[] = $type;

        return false;
    });

    expect(Kb::definitions())->toBe([])->and($asked)->toBe(['kb']);
});

it('defines the knowledge base abilities as they were pinned', function (): void {
    expect(class_exists('MKB_Options'))->toBeFalse();
    Functions\when('post_type_exists')->justReturn(true);
    $pinned = json_decode((string) file_get_contents(__DIR__.'/fixtures/kb-definitions.json'), true);

    expect(kb_mark(Kb::definitions()))->toBe($pinned);
});
