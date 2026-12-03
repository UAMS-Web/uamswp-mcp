<?php

/**
 * People::fields() and People::taxonomies(): the field list and the group
 * taxonomies the People tools offer, read from People Showcase.
 *
 * fields() reads People Showcase's uamspeople_custom_fields filter.
 * taxonomies() uses People Showcase's slot table, uamspeople_taxonomy_slots(),
 * where the plugin has it; the released 2.2.6.4 on the sites does not, so it
 * falls back to the four taxonomies People Showcase registers. PeopleTest
 * (Integration) runs both against the real plugin.
 *
 * A function Brain Monkey defines lasts for the process, so the test that
 * needs uamspeople_taxonomy_slots() absent comes first and is skipped if it is
 * already defined.
 *
 * @see includes/abilities/class-people.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\People;
use UamswpMcp\Tests\Support\UnitTestCase;

final class PeopleSchemaTest extends UnitTestCase
{
    /* taxonomies() (absent first) ----------------------------------------- */

    /**
     * @return void
     */
    public function test_without_the_slot_table_it_uses_the_taxonomies_registered_for_people(): void
    {
        if (function_exists('uamspeople_taxonomy_slots')) {
            $this->markTestSkipped('uamspeople_taxonomy_slots() was defined by an earlier test.');
        }

        $asked = [];
        Functions\when('get_taxonomy')->alias(static function (string $tax) use (&$asked) {
            $asked[] = $tax;

            return match ($tax) {
                'uamspeople-categories' => (object) ['object_type' => ['uamspeople'], 'label' => 'Departments'],
                'uamspeople-taxonomy' => (object) ['object_type' => ['post'], 'label' => 'Not for people'],
                'uamspeople-ctaxonomy' => false,
                'uamspeople-dtaxonomy' => (object) ['object_type' => 'uamspeople', 'label' => 7],
                default => false,
            };
        });

        $this->assertSame(
            [
                'uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Departments'],
                'uamspeople-dtaxonomy' => ['tax' => 'uamspeople-dtaxonomy', 'label' => '7'],
            ],
            People::taxonomies(),
            'only taxonomies registered for people; a single object type and a non-string label are read too'
        );
        $this->assertSame(['uamspeople-categories', 'uamspeople-taxonomy', 'uamspeople-ctaxonomy', 'uamspeople-dtaxonomy'], $asked);
    }

    /**
     * @return void
     */
    public function test_with_the_slot_table_it_uses_that(): void
    {
        $slots = ['uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Groups']];
        Functions\when('uamspeople_taxonomy_slots')->justReturn($slots);
        Functions\expect('get_taxonomy')->never();

        $this->assertSame($slots, People::taxonomies());
    }

    /* fields() ------------------------------------------------------------ */

    /**
     * @return void
     */
    public function test_fields_are_read_from_people_showcases_filter(): void
    {
        Filters\expectApplied('uamspeople_custom_fields')->once()->with([])->andReturn([
            'position' => ['key' => '_psposition', 'label' => 'Position', 'type' => 'text'],
            'freehtml' => ['key' => '_psfreehtml', 'label' => 'Short Bio', 'type' => 'wysiwyg'],
            'plain' => ['key' => '_psplain'],
            'nokey' => ['label' => 'No key'],
            'blank' => ['key' => '', 'label' => 'Blank key'],
            'number' => ['key' => 42, 'label' => 5, 'type' => 9],
        ]);

        $this->assertSame(
            [
                'position' => ['key' => '_psposition', 'label' => 'Position', 'type' => 'text'],
                'freehtml' => ['key' => '_psfreehtml', 'label' => 'Short Bio', 'type' => 'wysiwyg'],
                'plain' => ['key' => '_psplain', 'label' => 'plain', 'type' => 'text'],
                'number' => ['key' => '42', 'label' => '5', 'type' => '9'],
            ],
            People::fields(),
            'no key: skipped; no label: the slug; no type: text; values as strings'
        );
    }

    /**
     * @return void
     */
    public function test_a_filter_that_returns_nothing_usable_gives_no_fields(): void
    {
        Filters\expectApplied('uamspeople_custom_fields')->once()->andReturn(null);

        $this->assertSame([], People::fields());
    }
}
