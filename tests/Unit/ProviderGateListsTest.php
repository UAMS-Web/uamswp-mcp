<?php

/**
 * Provider_Gate's two helpers that need no database: without_id(), which takes
 * a gate twin's ID out of a stored list, and mapped_columns(), which reads the
 * columns ACF Custom Database Tables still writes from its definition file.
 *
 * remove_twin() and compare() call them on real rows; GateCleanupTest and
 * ProviderGateTablesTest (Integration) cover those calls. This file pins every
 * branch of the two helpers on their own.
 *
 * mapped_columns() reads the ACFCDT_JSON_DIR constant, which Find-a-Doc defines
 * in a real install. A constant cannot be undefined, so the first of those
 * tests checks the call without it, and each later one defines it, if it is not
 * yet, to a directory this file owns.
 *
 * Mutation: 58 mutants on the two helpers (Pest 5.3.0 with pest-plugin-mutate
 * 5.0.2, PHP 8.4 with Herd's Xdebug, macOS; October 8, 2026), run as `pest
 * tests/Unit/ProviderGateListsTest.php --mutate --covered-only
 * --path=includes/services/class-provider-gate.php --no-cache`. Every
 * killable mutant is dead. Three survive as equivalent, all removed string
 * casts:
 *
 * - (string) on wp_json_encode() in without_id(): the list it encodes holds
 *   only what json_decode() or unserialize() produced, so encoding cannot
 *   fail and the result is already a string.
 * - (string) on ACFCDT_JSON_DIR: the constant is a path string wherever it is
 *   defined (Find-a-Doc's class.fad-acf-functions.php).
 * - (string) on file_get_contents(): it runs only after is_readable(), so it
 *   returns the file's text, never false.
 *
 * @see includes/services/class-provider-gate.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Provider_Gate;
use UamswpMcp\Tests\Support\UnitTestCase;

final class ProviderGateListsTest extends UnitTestCase
{
    /** The directory ACFCDT_JSON_DIR points at, without its trailing slash. */
    private static function dir(): string
    {
        return sys_get_temp_dir().'/uamswp-mcp-provider-gate-'.getmypid();
    }

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // WordPress' own behavior, for the three functions the helpers call.
        Functions\when('maybe_unserialize')->alias(static function ($v) {
            // is_serialized(), reduced to the shapes these tests store.
            if (! is_string($v) || ! preg_match('/^(N;|[abdis]:)/', trim($v))) {
                return $v;
            }

            return unserialize(trim($v)); // phpcs:ignore
        });
        Functions\when('wp_json_encode')->alias(static fn ($v) => json_encode($v));
        Functions\when('trailingslashit')->alias(static fn (string $s): string => rtrim($s, '/\\').'/');
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ((array) glob(self::dir().'/*') as $f) {
            unlink((string) $f);
        }

        parent::tearDown();
    }

    /**
     * Point ACFCDT_JSON_DIR at this file's directory, if no earlier test has. Every test that
     * reads a definition calls this itself: a mutation run may run one test alone.
     */
    private static function define_dir(): void
    {
        if (! defined('ACFCDT_JSON_DIR')) {
            // No trailing slash: the helper adds it, as Find-a-Doc's definition has none.
            define('ACFCDT_JSON_DIR', self::dir());
        }
    }

    /** Write a definition file for $table into the constant's directory. */
    private static function definition(string $table, string $body): void
    {
        self::define_dir();
        if (! is_dir(self::dir())) {
            mkdir(self::dir(), 0700, true);
        }

        file_put_contents(self::dir().'/table_'.$table.'.json', $body);
    }

    /**
     * mapped_columns() for $table, failing the test on any PHP warning or notice it raises.
     *
     * @return string[]
     */
    private function columns(string $table): array
    {
        $raised = [];
        set_error_handler(static function (int $no, string $str) use (&$raised): bool {
            $raised[] = $str;

            return true;
        });
        try {
            $out = Provider_Gate::mapped_columns($table);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $raised, 'PHP warnings: '.implode(' | ', $raised));

        return $out;
    }

    /* without_id() ------------------------------------------------------- */

    /**
     * @return void
     */
    public function test_serialized_lists_lose_the_id_and_keep_their_order(): void
    {
        $this->assertSame(serialize(['5', '7']), Provider_Gate::without_id(serialize(['5', '99', '7']), 99));
        $this->assertSame(serialize([5]), Provider_Gate::without_id(serialize([5, 99]), 99), 'integers match too');
        $this->assertSame(serialize(['5']), Provider_Gate::without_id(serialize(['a' => '5', 'b' => '99']), 99), 'keys are not kept');
        $this->assertSame(serialize(['5', '5']), Provider_Gate::without_id(serialize(['99', '5', '99', '5']), 99), 'every copy goes');
    }

    /**
     * @return void
     */
    public function test_json_lists_and_objects_come_back_as_json_lists(): void
    {
        $this->assertSame('["5"]', Provider_Gate::without_id('["5","99"]', 99));
        $this->assertSame('[5]', Provider_Gate::without_id('{"0":5,"3":99}', 99));
        $this->assertSame('[5]', Provider_Gate::without_id("  \n[5,99]", 99), 'leading whitespace before JSON');
        $this->assertSame('[5]', Provider_Gate::without_id('  {"a":5,"b":99}', 99));
    }

    /**
     * @return void
     */
    public function test_a_list_left_empty_is_stored_empty(): void
    {
        $this->assertSame('', Provider_Gate::without_id(serialize(['99']), 99));
        $this->assertSame('', Provider_Gate::without_id('["99",99]', 99));
    }

    /**
     * @return void
     */
    public function test_null_when_the_id_is_not_in_the_list(): void
    {
        $this->assertNull(Provider_Gate::without_id(serialize(['990', '9', '199']), 99), 'no partial match');
        $this->assertNull(Provider_Gate::without_id('[990,9]', 99));
        $this->assertNull(Provider_Gate::without_id(serialize([]), 99), 'empty list');
        $this->assertNull(Provider_Gate::without_id('[]', 99));
    }

    /**
     * @return void
     */
    public function test_null_for_anything_that_is_not_a_list(): void
    {
        $this->assertNull(Provider_Gate::without_id('', 99));
        $this->assertNull(Provider_Gate::without_id('   ', 99));
        $this->assertNull(Provider_Gate::without_id('plain text with 99 in it', 99));
        $this->assertNull(Provider_Gate::without_id('99', 99), 'a bare ID is a value, not a list');
        $this->assertNull(Provider_Gate::without_id(serialize('99'), 99), 'a serialized string');
        $this->assertNull(Provider_Gate::without_id('[99, not json', 99), 'broken JSON');
        $this->assertNull(Provider_Gate::without_id('"99"', 99), 'a JSON string');
    }

    /**
     * @return void
     */
    public function test_nested_entries_are_kept_as_they_are(): void
    {
        // A nested list is not an ID, even when it holds the twin's ID; only top-level IDs are links.
        $this->assertSame(serialize([['99'], '5']), Provider_Gate::without_id(serialize([['99'], '99', '5']), 99));
        $this->assertSame('[[99],5]', Provider_Gate::without_id('[[99],99,5]', 99));
        $this->assertNull(Provider_Gate::without_id(serialize([['99']]), 99), 'only nested: nothing to take out');
    }

    /* mapped_columns() --------------------------------------------------- */

    /**
     * @return void
     */
    public function test_no_definition_directory_means_no_columns(): void
    {
        if (defined('ACFCDT_JSON_DIR')) {
            $this->markTestSkipped('ACFCDT_JSON_DIR was defined before this test.');
        }

        $this->assertSame([], $this->columns('uamswp_physicians'));
    }

    /**
     * @return void
     */
    public function test_columns_are_read_from_the_tables_definition_file(): void
    {
        self::definition('uamswp_physicians', json_encode(['name' => 'uamswp_physicians', 'columns' => [['name' => 'physician_npi'], ['name' => 'physician_locations']]]));
        self::definition('uamswp_locations', json_encode(['columns' => [['name' => 'location_address_1']]]));

        $this->assertSame(['physician_npi', 'physician_locations'], $this->columns('uamswp_physicians'));
        $this->assertSame(['location_address_1'], $this->columns('uamswp_locations'), 'each table its own file');
    }

    /**
     * @return void
     */
    public function test_entries_without_a_name_are_skipped(): void
    {
        self::definition('t', json_encode(['columns' => [
            ['name' => 'a'],
            ['type' => 'text'],
            ['name' => ''],
            'b',
            ['name' => 5],
            ['name' => 'c'],
        ]]));

        $this->assertSame(['a', '5', 'c'], $this->columns('t'));
    }

    /**
     * @return void
     */
    public function test_an_unreadable_or_empty_definition_means_no_columns(): void
    {
        self::define_dir();
        $this->assertSame([], $this->columns('no_such_table'), 'no file');

        self::definition('t', '{not json');
        $this->assertSame([], $this->columns('t'), 'broken JSON');

        self::definition('t', '"a string"');
        $this->assertSame([], $this->columns('t'), 'JSON that is not an object');

        self::definition('t', json_encode(['name' => 't']));
        $this->assertSame([], $this->columns('t'), 'no columns key');

        self::definition('t', json_encode(['columns' => []]));
        $this->assertSame([], $this->columns('t'), 'no columns');

        self::definition('t', json_encode(['columns' => [['type' => 'text']]]));
        $this->assertSame([], $this->columns('t'), 'no named columns');

        self::definition('t', json_encode(['columns' => 'physician_npi']));
        $this->assertSame([], $this->columns('t'), 'columns that are not a list');

        self::definition('t', '5');
        $this->assertSame([], $this->columns('t'), 'a JSON number');
    }
}
