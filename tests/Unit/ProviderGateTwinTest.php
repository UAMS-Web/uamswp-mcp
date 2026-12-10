<?php

/**
 * Provider_Gate end to end with every WordPress, ACF and database call stubbed: rebuilding the
 * reference as writer input, writing the twin, recognizing and removing a twin, comparing the twin
 * with the reference, and the helpers they share.
 *
 * Acf_Schema and Acf_Writer::write() are redefined, so each test pins what the gate itself decides.
 *
 * @see includes/services/class-provider-gate.php
 */

declare(strict_types=1);

use ACFCustomDatabaseTables\Intercept;
use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Provider_Gate;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpHookStandIn.php';

/** A post as the gate reads it: an object with the columns it uses. @param array<string, mixed> $props */
function gp(array $props = []): object
{
    return (object) ($props + ['post_excerpt' => '', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => '', 'post_type' => 'provider', 'post_status' => 'draft']);
}

defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

/** A $wpdb that records its calls and answers reads from a closure a test sets. */
final class GateTwinDb
{
    public string $prefix = 'wp_';

    public string $postmeta = 'wp_postmeta';

    /** @var list<array<int, mixed>> */
    public array $calls = [];

    /** @var ?Closure(string, string): mixed */
    public ?Closure $answer = null;

    /** @var array<string, mixed> what delete() returns, by table */
    public array $deleted = [];

    public function prepare(string $query, mixed ...$args): string
    {
        $i = 0;

        return (string) preg_replace_callback('/%[ds]/', static function (array $m) use (&$i, $args): string {
            $arg = $args[$i++];

            return $m[0] === '%d' ? (string) (int) $arg : "'".$arg."'";
        }, $query);
    }

    public function esc_like(string $text): string
    {
        return 'E('.$text.')';
    }

    public function get_var(string $query): mixed
    {
        $this->calls[] = ['get_var', $query];

        return $this->answer ? ($this->answer)('get_var', $query) : null;
    }

    public function get_col(string $query): mixed
    {
        $this->calls[] = ['get_col', $query];

        return $this->answer ? ($this->answer)('get_col', $query) : [];
    }

    public function get_row(string $query, mixed $output = null): mixed
    {
        $this->calls[] = ['get_row', $query, $output];

        return $this->answer ? ($this->answer)('get_row', $query) : null;
    }

    public function get_results(string $query, mixed $output = null): mixed
    {
        $this->calls[] = ['get_results', $query];

        return $this->answer ? ($this->answer)('get_results', $query) : [];
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<mixed>  $where
     */
    public function update(string $table, array $data, array $where): int
    {
        $this->calls[] = ['update', $table, $data, $where];

        return 1;
    }

    /** @param array<mixed> $where */
    public function delete(string $table, array $where): mixed
    {
        $this->calls[] = ['delete', $table, $where];

        return array_key_exists($table, $this->deleted) ? $this->deleted[$table] : 1;
    }

    /** @return list<array<int, mixed>> */
    public function of(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === $method));
    }
}

afterEach(function (): void {
    unset($GLOBALS['wpdb'], $GLOBALS['wp_filter']);
});

/**
 * A field definition.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function gf(string $name, string $type = 'text', array $extra = []): array
{
    return array_merge(['key' => 'field_'.$name, 'name' => $name, 'type' => $type], $extra);
}

/**
 * Definitions by name.
 *
 * @param  array<string, mixed>  ...$fields
 * @return array<string, array<string, mixed>>
 */
function gdefs(array ...$fields): array
{
    $out = [];
    foreach ($fields as $f) {
        $out[$f['name']] = $f;
    }

    return $out;
}

/**
 * Stubs everything the gate reads. Options: defs, values (post id => field key => raw value), taxonomies (registered),
 * posts (id => WP_Post), existing (ids get_post_type finds), tabs (field key => tab), deprecated (names), thumb,
 * status (post id => status), object_taxonomies, terms (post id => taxonomy => ids or WP_Error), db (answer closure),
 * custom_tables, mapped (columns), write (result of the writer).
 *
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function &gsetup(array $o = []): array
{
    $rec = ['write' => [], 'deleted' => [], 'cleaned' => [], 'get_field' => [], 'fields_for' => [], 'terms_args' => []];
    $db = new GateTwinDb;
    $db->answer = $o['db'] ?? null;
    $GLOBALS['wpdb'] = $db;
    $rec['db'] = $db;
    Functions\when('get_field')->alias(static function (string $key, int $id, bool $format) use (&$rec, $o): mixed {
        $rec['get_field'][] = [$key, $id, $format];

        return $o['values'][$id][$key] ?? false;
    });
    Functions\when('taxonomy_exists')->alias(static fn (string $t): bool => in_array($t, $o['taxonomies'] ?? ['building'], true));
    Functions\when('get_post')->alias(static fn (int $id): ?object => $o['posts'][$id] ?? null);
    // Strict about its argument: WordPress takes a number or a post, and the gate must hand it an integer.
    Functions\when('get_post_type')->alias(static fn (mixed $id): string|false => is_int($id) && in_array($id, $o['existing'] ?? [], true) ? 'provider' : false);
    Functions\when('get_post_status')->alias(static fn (int $id): string|false => $o['status'][$id] ?? 'draft');
    Functions\when('get_post_thumbnail_id')->alias(static fn (int $id): mixed => $o['thumb'] ?? 0);
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);
    Functions\when('clean_post_cache')->alias(static function (int $id) use (&$rec): void {
        $rec['cleaned'][] = $id;
    });
    Functions\when('wp_delete_post')->alias(static function (int $id, bool $force) use (&$rec): void {
        $rec['deleted'][] = [$id, $force];
    });
    Functions\when('maybe_unserialize')->alias(static fn (mixed $v): mixed => is_string($v) && preg_match('/^(N;|[abdis]:)/', trim($v)) ? unserialize(trim($v)) : $v);
    Functions\when('wp_json_encode')->alias(static fn (mixed $v): string|false => json_encode($v));
    Functions\when('trailingslashit')->alias(static fn (string $s): string => rtrim($s, '/\\').'/');
    Functions\when('get_object_taxonomies')->alias(static fn (string $type): array => $o['object_taxonomies'] ?? []);
    Functions\when('wp_get_object_terms')->alias(static function (int $id, string $tax, array $args) use (&$rec, $o): mixed {
        $rec['terms_args'][] = $args;

        return $o['terms'][$id][$tax] ?? [];
    });
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static function (array $loc) use (&$rec, $o): array {
        $rec['fields_for'][] = $loc;

        return $o['defs'] ?? [];
    });
    Patchwork\redefine([Acf_Schema::class, 'enclosing_tab'], static fn (array $field): ?array => $o['tabs'][$field['key']] ?? null);
    Patchwork\redefine([Acf_Schema::class, 'deprecated_names'], static fn (array $loc): array => $o['deprecated'] ?? []);
    Patchwork\redefine([Provider_Gate::class, 'custom_tables_write'], static fn (): bool => $o['custom_tables'] ?? true);
    Patchwork\redefine([Provider_Gate::class, 'mapped_columns'], static fn (string $table): array => $o['mapped'] ?? []);
    Patchwork\redefine([Acf_Writer::class, 'write'], function (array $args) use (&$rec, $o): mixed {
        $rec['write'][] = $args;

        return $o['write'] ?? ['post_id' => '41'];
    });

    return $rec;
}

/* -- build_input ---------------------------------------------------------------------------------- */

it('rebuilds the reference as writer input, by field name, with no skips when nothing is wrong', function (): void {
    $rec = &gsetup(['defs' => gdefs(gf('nickname'), gf('bio', 'textarea')), 'values' => [5 => ['field_nickname' => 'Nick', 'field_bio' => 'Text']]]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out)->toBe(['input' => ['nickname' => 'Nick', 'bio' => 'Text'], 'skipped' => []])
        ->and($rec['get_field'])->toContain(['field_nickname', 5, false]);
});

it('leaves out the names the writer rejects, and the empty values', function (): void {
    $derived = Clinical_Types::types()['provider']['derived'][0];
    gsetup([
        'defs' => gdefs(gf($derived), gf('old'), gf('blank'), gf('none'), gf('off'), gf('list'), gf('kept')),
        'deprecated' => ['old'],
        'values' => [5 => ['field_'.$derived => 'x', 'field_kept' => 'k', 'field_old' => 'o', 'field_blank' => '', 'field_off' => false, 'field_list' => []]],
    ]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['kept' => 'k']);
});

it('keeps a zero and the string zero, which are values', function (): void {
    gsetup(['defs' => gdefs(gf('n', 'number'), gf('s')), 'values' => [5 => ['field_n' => 0, 'field_s' => '0']]]);

    expect((new Provider_Gate)->build_input(5)['input'])->toBe(['n' => 0, 's' => '0']);
});

it('leaves out a field the form would hide, by its own condition or its tab', function (): void {
    $cond = [[['field' => 'field_flag', 'operator' => '==', 'value' => '1']]];
    $tab = gf('tab', 'tab', ['conditional_logic' => $cond]);
    gsetup([
        'defs' => gdefs(gf('flag', 'true_false'), gf('own', 'text', ['conditional_logic' => $cond]), gf('under'), gf('plain')),
        'values' => [5 => ['field_flag' => '0', 'field_own' => 'a', 'field_under' => 'b', 'field_plain' => 'c']],
        'tabs' => ['field_under' => $tab],
    ]);

    $hidden = (new Provider_Gate)->build_input(5)['input'];
    gsetup([
        'defs' => gdefs(gf('flag', 'true_false'), gf('own', 'text', ['conditional_logic' => $cond]), gf('under'), gf('plain')),
        'values' => [5 => ['field_flag' => '1', 'field_own' => 'a', 'field_under' => 'b', 'field_plain' => 'c']],
        'tabs' => ['field_under' => $tab],
    ]);
    $shown = (new Provider_Gate)->build_input(5)['input'];

    expect($hidden)->toBe(['flag' => false, 'plain' => 'c'])->and($shown)->toBe(['flag' => true, 'own' => 'a', 'under' => 'b', 'plain' => 'c']);
});

it('skips a taxonomy field whose taxonomy is not registered, and says so', function (): void {
    gsetup([
        'defs' => gdefs(gf('region', 'taxonomy', ['taxonomy' => 'region']), gf('building', 'taxonomy', ['taxonomy' => 'building'])),
        'values' => [5 => ['field_region' => [3], 'field_building' => [4]]],
        'taxonomies' => ['building'],
    ]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['building' => [4]])->and($out['skipped'])->toBe(['region (taxonomy region is not registered)']);
});

it('drops links to posts that no longer exist, and names them', function (): void {
    gsetup([
        'defs' => gdefs(gf('locs', 'relationship'), gf('boss', 'post_object'), gf('fine', 'relationship'), gf('gone', 'post_object')),
        'values' => [5 => ['field_locs' => [10, 11, '12', 13], 'field_boss' => 14, 'field_fine' => [10, 12], 'field_gone' => 15]],
        'existing' => [10, 12, 14],
    ]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['locs' => [10, '12'], 'boss' => 14, 'fine' => [10, 12]])
        ->and($out['skipped'])->toBe(['locs link(s) to deleted post(s) 11, 13', 'gone link(s) to deleted post(s) 15']);
});

it('leaves a field of another type alone even when its value looks like a missing post', function (): void {
    gsetup(['defs' => gdefs(gf('n', 'number')), 'values' => [5 => ['field_n' => 99]], 'existing' => []]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['n' => 99])->and($out['skipped'])->toBe([]);
});

it('does not send a group whose sub-fields are all empty', function (): void {
    gsetup([
        'defs' => gdefs(gf('g', 'group', ['sub_fields' => [gf('a'), gf('b')]]), gf('h', 'group', ['sub_fields' => [gf('c')]])),
        'values' => [5 => ['field_g' => ['field_a' => null, 'field_b' => false], 'field_h' => ['field_c' => 'x']]],
    ]);

    expect((new Provider_Gate)->build_input(5)['input'])->toBe(['h' => ['c' => 'x']]);
});

it('converts a group or clone by sub-field name, skipping what is empty, hidden or unusable', function (): void {
    $cond = [[['field' => 'field_sw', 'operator' => '==', 'value' => '1']]];
    $subs = [
        gf('sw', 'true_false'),
        gf('text'),
        gf('blank_text'),
        gf('hid', 'text', ['conditional_logic' => $cond]),
        gf('tax', 'taxonomy', ['taxonomy' => 'region']),
        gf('ref', 'post_object'),
        gf('img', 'image'),
        gf('nul'),
        gf('off'),
        gf('inner', 'group', ['sub_fields' => [gf('x')]]),
    ];
    $raw = ['field_sw' => '0', 'field_text' => 'T', 'field_blank_text' => '', 'field_hid' => 'H', 'field_tax' => [1], 'field_ref' => '', 'field_img' => [], 'field_nul' => null, 'field_off' => false, 'field_inner' => ['field_x' => null]];
    gsetup(['defs' => gdefs(gf('g', 'group', ['sub_fields' => $subs]), gf('c', 'clone', ['sub_fields' => [gf('k')]])), 'values' => [5 => ['field_g' => $raw, 'field_c' => ['field_k' => 'K']]]]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['g' => ['sw' => false, 'text' => 'T', 'blank_text' => ''], 'c' => ['k' => 'K']]);
});

it('shows a hidden sub-field once its sibling condition is met', function (): void {
    $sub = gf('hid', 'text', ['conditional_logic' => [[['field' => 'field_sw', 'operator' => '==', 'value' => '1']]]]);
    gsetup(['defs' => gdefs(gf('g', 'group', ['sub_fields' => [gf('sw', 'true_false'), $sub]])), 'values' => [5 => ['field_g' => ['field_sw' => '1', 'field_hid' => 'H']]]]);

    expect((new Provider_Gate)->build_input(5)['input'])->toBe(['g' => ['sw' => true, 'hid' => 'H']]);
});

it('reads a sub-field condition on a field outside its group', function (): void {
    $sub = gf('hid', 'text', ['conditional_logic' => [[['field' => 'field_outer', 'operator' => '==', 'value' => '1']]]]);
    $defs = gdefs(gf('outer', 'true_false'), gf('g', 'group', ['sub_fields' => [$sub]]));
    gsetup(['defs' => $defs, 'values' => [5 => ['field_outer' => '1', 'field_g' => ['field_hid' => 'H']]]]);
    $on = (new Provider_Gate)->build_input(5)['input'];
    gsetup(['defs' => $defs, 'values' => [5 => ['field_outer' => '0', 'field_g' => ['field_hid' => 'H']]]]);
    $off = (new Provider_Gate)->build_input(5)['input'];

    expect($on['g'])->toBe(['hid' => 'H'])->and($off)->toBe(['outer' => false]);
});

it('converts a repeater row by row, skipping empty and hidden cells, and keeping a row that ends up empty', function (): void {
    $cond = [[['field' => 'field_sw', 'operator' => '==', 'value' => '1']]];
    $subs = [gf('sw', 'true_false'), gf('t'), gf('hid', 'text', ['conditional_logic' => $cond]), gf('inner', 'group', ['sub_fields' => [gf('x')]])];
    $rows = [
        ['field_sw' => '1', 'field_t' => 'A', 'field_hid' => 'H', 'field_inner' => ['field_x' => 'X']],
        ['field_sw' => '0', 'field_t' => 'B', 'field_hid' => 'H', 'field_inner' => ['field_x' => null]],
        [],
    ];
    gsetup(['defs' => gdefs(gf('r', 'repeater', ['sub_fields' => $subs])), 'values' => [5 => ['field_r' => $rows]]]);

    $out = (new Provider_Gate)->build_input(5)['input'];

    expect($out)->toBe(['r' => [
        ['sw' => true, 't' => 'A', 'hid' => 'H', 'inner' => ['x' => 'X']],
        ['sw' => false, 't' => 'B'],
        [],
    ]]);
});

it('converts a true or false field to a boolean', function (): void {
    gsetup(['defs' => gdefs(gf('on', 'true_false'), gf('off', 'true_false')), 'values' => [5 => ['field_on' => '1', 'field_off' => '0']]]);

    expect((new Provider_Gate)->build_input(5)['input'])->toBe(['on' => true, 'off' => false]);
});

/* -- write_twin --------------------------------------------------------------------------------- */

it('writes a draft twin of the reference through the writer, titled with the twin suffix', function (): void {
    $rec = &gsetup(['posts' => [5 => gp(['ID' => 5, 'post_title' => 'Dr Ada'])], 'write' => ['post_id' => '41']]);

    $twin = (new Provider_Gate)->write_twin(5, ['nickname' => 'Nick']);

    expect($twin)->toBe(41)
        ->and($rec['write'])->toBe([[
            'post_type' => 'provider',
            'post_id' => 0,
            'post' => ['post_title' => 'Dr Ada (MCP twin)', 'post_status' => 'draft'],
            'fields' => ['nickname' => 'Nick'],
            'reject' => Clinical_Types::rejected_fields('provider'),
            'always_post' => Clinical_Types::types()['provider']['form_posts'],
        ]]);
});

it('copies the featured image only when there is one', function (): void {
    $post = gp(['ID' => 5, 'post_title' => 'Dr Ada']);
    $with = &gsetup(['posts' => [5 => $post], 'thumb' => '12']);
    (new Provider_Gate)->write_twin(5, []);
    $with_row = $with['write'][0]['post'];
    $without = &gsetup(['posts' => [5 => $post], 'thumb' => 0]);
    (new Provider_Gate)->write_twin(5, []);

    expect($with_row)->toBe(['post_title' => 'Dr Ada (MCP twin)', 'post_status' => 'draft', 'meta_input' => ['_thumbnail_id' => 12]])
        ->and(array_key_exists('meta_input', $without['write'][0]['post']))->toBeFalse();
});

it('returns the writer error as it is', function (): void {
    $error = new WP_Error('uamswp_validation', 'Bad.');
    gsetup(['posts' => [5 => gp(['ID' => 5])], 'write' => $error]);

    expect((new Provider_Gate)->write_twin(5, []))->toBe($error);
});

it('refuses to write a twin of a provider that is not there, and names it', function (): void {
    $rec = &gsetup();

    $out = (new Provider_Gate)->write_twin(7, []);

    expect($out)->toBeInstanceOf(WP_Error::class)->and($out->get_error_message())->toBe('No provider 7.')->and($rec['write'])->toBe([]);
});

/* -- is_twin ------------------------------------------------------------------------------------- */

it('recognizes a twin: a provider with the twin title that was never published', function (): void {
    $post = static fn (array $over): object => gp($over + ['ID' => 9, 'post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'Dr Ada (MCP twin)']);
    gsetup(['posts' => [
        1 => $post([]),
        2 => $post(['post_status' => 'trash']),
        3 => $post(['post_status' => 'publish']),
        4 => $post(['post_status' => 'pending']),
        5 => $post(['post_type' => 'location']),
        6 => $post(['post_title' => 'Dr Ada']),
        7 => $post(['post_title' => '(MCP twin) Dr Ada']),
        8 => $post(['post_title' => ' (MCP twin)']),
    ]]);

    expect(Provider_Gate::is_twin(1))->toBeTrue()->and(Provider_Gate::is_twin(2))->toBeTrue()
        ->and(Provider_Gate::is_twin(3))->toBeFalse()->and(Provider_Gate::is_twin(4))->toBeFalse()
        ->and(Provider_Gate::is_twin(5))->toBeFalse()->and(Provider_Gate::is_twin(6))->toBeFalse()
        ->and(Provider_Gate::is_twin(7))->toBeFalse()->and(Provider_Gate::is_twin(8))->toBeTrue()
        ->and(Provider_Gate::is_twin(99))->toBeFalse();
});

/* -- remove_twin -------------------------------------------------------------------------------- */

/** A twin post for remove_twin() tests. */
function gtwin(int $id = 41): object
{
    return gp(['ID' => $id, 'post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'Dr Ada (MCP twin)']);
}

it('refuses to remove a post that is not a twin, and touches nothing', function (): void {
    $rec = &gsetup(['posts' => [41 => gp(['post_type' => 'provider', 'post_status' => 'publish', 'post_title' => 'Dr Ada'])]]);

    $out = Provider_Gate::remove_twin(41);

    expect($out)->toBeInstanceOf(WP_Error::class)->and($out->get_error_code())->toBe('uamswp_gate')
        ->and($out->get_error_message())->toBe('Post #41 is not a gate twin; nothing removed.')
        ->and($rec['db']->calls)->toBe([])->and($rec['deleted'])->toBe([]);
});

it('takes the twin out of the post meta lists that name it, and deletes it', function (): void {
    $rows = [
        (object) ['meta_id' => '9', 'post_id' => '3', 'meta_value' => serialize(['41', '50'])],
        (object) ['meta_id' => '10', 'post_id' => '4', 'meta_value' => serialize(['60'])],
        (object) ['meta_id' => '11', 'post_id' => '6', 'meta_value' => '["41"]'],
    ];
    $rec = &gsetup(['posts' => [41 => gtwin()], 'db' => static fn (string $m, string $q): mixed => $m === 'get_results' ? $rows : null]);

    $out = Provider_Gate::remove_twin(41);

    expect($out)->toBe(['lists' => 2, 'rows' => 0])
        ->and($rec['db']->of('get_results')[0][1])->toBe("SELECT meta_id, post_id, meta_value FROM wp_postmeta WHERE post_id <> 41 AND ( meta_value LIKE '%E(\"41\")%' OR meta_value LIKE '%E(i:41;)%' )")
        ->and($rec['db']->of('update'))->toBe([
            ['update', 'wp_postmeta', ['meta_value' => serialize(['50'])], ['meta_id' => 9]],
            ['update', 'wp_postmeta', ['meta_value' => ''], ['meta_id' => 11]],
        ])
        ->and($rec['cleaned'])->toBe([3, 6])
        ->and($rec['deleted'])->toBe([[41, true]]);
});

it('removes the twin from the custom tables and counts the rows it deleted', function (): void {
    $answer = static function (string $m, string $q): mixed {
        if ($m === 'get_var') {
            return str_contains($q, "'wp_uamswp_physicians'") ? 'wp_uamswp_physicians' : (str_contains($q, "'wp_uamswp_locations'") ? 'wp_uamswp_locations' : null);
        }

        if ($m === 'get_col') {
            return str_contains($q, 'physicians') ? ['id', 'post_id', 'npi', 'locs'] : ['id', 'post_id', 'region'];
        }

        if ($m === 'get_results' && str_contains($q, 'wp_uamswp_physicians') && str_contains($q, '`locs`')) {
            return [(object) ['post_id' => '3', 'v' => serialize(['41', '8'])], (object) ['post_id' => '4', 'v' => serialize(['9'])]];
        }

        if ($m === 'get_results' && str_contains($q, 'wp_uamswp_locations')) {
            return [(object) ['post_id' => '5', 'v' => '[41]']];
        }

        return [];
    };
    $rec = &gsetup(['posts' => [41 => gtwin()], 'db' => $answer]);
    $rec['db']->deleted = ['wp_uamswp_physicians' => '1', 'wp_uamswp_locations' => false];

    $out = Provider_Gate::remove_twin(41);

    expect($out)->toBe(['lists' => 2, 'rows' => 1])
        ->and(array_column($rec['db']->of('get_col'), 1))->toBe(['SHOW COLUMNS FROM wp_uamswp_physicians', 'SHOW COLUMNS FROM wp_uamswp_locations'])
        ->and(array_column($rec['db']->of('get_var'), 1))->toBe(["SHOW TABLES LIKE 'wp_uamswp_physicians'", "SHOW TABLES LIKE 'wp_uamswp_locations'"])
        ->and(array_column($rec['db']->of('get_results'), 1))->toContain('SELECT post_id, `npi` AS v FROM wp_uamswp_physicians WHERE post_id <> 41 AND `npi` LIKE \'%41%\'')
        ->and($rec['db']->of('update'))->toBe([
            ['update', 'wp_uamswp_physicians', ['locs' => serialize(['8'])], ['post_id' => 3]],
            ['update', 'wp_uamswp_locations', ['region' => ''], ['post_id' => 5]],
        ])
        ->and($rec['db']->of('delete'))->toBe([['delete', 'wp_uamswp_physicians', ['post_id' => 41]], ['delete', 'wp_uamswp_locations', ['post_id' => 41]]]);
});

it('skips a custom table that does not exist, and a column list the twin is not in', function (): void {
    $rec = &gsetup(['posts' => [41 => gtwin()]]);

    $out = Provider_Gate::remove_twin(41);

    expect($out)->toBe(['lists' => 0, 'rows' => 0])->and($rec['db']->of('get_col'))->toBe([])->and($rec['db']->of('delete'))->toBe([])
        ->and($rec['deleted'])->toBe([[41, true]]);
});

it('counts the rows a table delete reports, as a number', function (): void {
    $answer = static fn (string $m, string $q): mixed => $m === 'get_var' ? 'yes' : ($m === 'get_col' ? ['id', 'post_id'] : []);
    $rec = &gsetup(['posts' => [41 => gtwin()], 'db' => $answer]);
    $rec['db']->deleted = ['wp_uamswp_physicians' => '2', 'wp_uamswp_locations' => 3];

    expect(Provider_Gate::remove_twin(41))->toBe(['lists' => 0, 'rows' => 5]);
});

/* -- compare ----------------------------------------------------------------------------------- */

/** A reference and twin pair for compare(). */
function gpair(array $over = []): array
{
    return [
        'posts' => [
            5 => gp(['ID' => 5, 'post_excerpt' => 'E', 'post_parent' => 3, 'menu_order' => 1]),
            9 => gp(['ID' => 9, 'post_excerpt' => 'E', 'post_parent' => 3, 'menu_order' => 1]),
        ],
    ] + $over;
}

it('reports nothing when the twin matches, and lists the deprecated fields it does not compare', function (): void {
    gsetup(gpair(['defs' => gdefs(gf('a'), gf('old')), 'deprecated' => ['old'], 'values' => [5 => ['field_a' => 'x', 'field_old' => 'o'], 9 => ['field_a' => 'x']]]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([])
        ->and($out['notes'])->toBe(['Not compared (deprecated, not writable): old.']);
});

it('lists every deprecated field in one note, and leaves out the derived ones', function (): void {
    $derived = Clinical_Types::types()['provider']['derived'];
    gsetup(gpair(['defs' => [], 'deprecated' => ['old_a', 'old_b']]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['notes'])->toBe(['Not compared (deprecated, not writable): old_a, old_b.'])->and($derived)->not->toBe([]);
});

it('writes no note when only derived names are rejected', function (): void {
    gsetup(gpair(['defs' => []]));

    expect((new Provider_Gate)->compare(5, 9)['notes'])->toBe([]);
});

it('reports a differing ACF value with both sides shortened, and treats empty values as equal', function (): void {
    $long = str_repeat('a', 70);
    gsetup(gpair([
        'defs' => gdefs(gf('a'), gf('b'), gf('c'), gf('d'), gf('e'), gf('f', 'true_false'), gf('g')),
        'values' => [
            5 => ['field_a' => 'x', 'field_b' => $long, 'field_c' => false, 'field_d' => [], 'field_e' => ' pad ', 'field_f' => true, 'field_g' => ['p', 'q']],
            9 => ['field_a' => 'y', 'field_b' => 'short', 'field_c' => '', 'field_d' => null, 'field_e' => 'pad', 'field_f' => '1', 'field_g' => ['p', 'r']],
        ],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([
        ['what' => 'acf:a', 'reference' => 'x', 'twin' => 'y'],
        ['what' => 'acf:b', 'reference' => str_repeat('a', 57).'...', 'twin' => 'short'],
        ['what' => 'acf:g', 'reference' => '["p","q"]', 'twin' => '["p","r"]'],
    ]);
});

it('shortens at sixty characters exactly', function (): void {
    $sixty = substr(str_repeat('0123456789', 7), 0, 60);
    $sixty_one = substr(str_repeat('abcdefghij', 7), 0, 61);
    gsetup(gpair(['defs' => gdefs(gf('a'), gf('b')), 'values' => [5 => ['field_a' => $sixty, 'field_b' => $sixty_one], 9 => ['field_a' => '', 'field_b' => '']]]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'][0]['reference'])->toBe($sixty)->and($out['diffs'][1]['reference'])->toBe(substr($sixty_one, 0, 57).'...');
});

it('names a value that cannot be encoded', function (): void {
    gsetup(gpair(['defs' => gdefs(gf('a')), 'values' => [5 => ['field_a' => ["\xff"]], 9 => ['field_a' => 'x']]]));
    Functions\when('wp_json_encode')->justReturn(false);

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'][0]['reference'])->toBe('UNENCODABLE');
});

it('compares links to posts without the ones that are gone', function (): void {
    gsetup(gpair([
        'defs' => gdefs(gf('locs', 'relationship'), gf('boss', 'post_object'), gf('other', 'relationship')),
        'values' => [
            5 => ['field_locs' => [10, 11], 'field_boss' => 12, 'field_other' => [10, 11]],
            9 => ['field_locs' => [10], 'field_boss' => '', 'field_other' => [10]],
        ],
        'existing' => [10],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([]);
});

it('compares the post row columns, naming each that differs', function (): void {
    gsetup(['posts' => [
        5 => gp(['ID' => 5, 'post_excerpt' => 'E', 'post_parent' => 3, 'menu_order' => 1]),
        9 => gp(['ID' => 9, 'post_excerpt' => 'F', 'post_parent' => '4', 'menu_order' => 2]),
    ]]);

    $out = (new Provider_Gate)->compare(5, 9);
    gsetup(['posts' => [
        5 => gp(['ID' => 5, 'post_parent' => 3, 'menu_order' => 1]),
        9 => gp(['ID' => 9, 'post_parent' => '3', 'menu_order' => '1']),
    ]]);
    $same = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([
        ['what' => 'post:post_excerpt', 'reference' => 'E', 'twin' => 'F'],
        ['what' => 'post:post_parent', 'reference' => '3', 'twin' => '4'],
        ['what' => 'post:menu_order', 'reference' => '1', 'twin' => '2'],
    ])->and($same['diffs'])->toBe([]);
});

it('fails the gate when either post is gone', function (): void {
    gsetup(['posts' => [5 => gp(['ID' => 5])]]);
    $twin_gone = (new Provider_Gate)->compare(5, 9)['diffs'];
    gsetup(['posts' => [9 => gp(['ID' => 9])]]);
    $ref_gone = (new Provider_Gate)->compare(5, 9)['diffs'];
    gsetup([]);
    $both = (new Provider_Gate)->compare(5, 9)['diffs'];

    expect($twin_gone)->toBe([['what' => 'post', 'reference' => 'read', 'twin' => 'MISSING']])
        ->and($ref_gone)->toBe([['what' => 'post', 'reference' => 'MISSING', 'twin' => 'read']])
        ->and($both)->toBe([['what' => 'post', 'reference' => 'MISSING', 'twin' => 'MISSING']]);
});

it('compares the terms of every taxonomy as sorted ids', function (): void {
    gsetup(gpair([
        'object_taxonomies' => ['region', 'portal', 'same'],
        'terms' => [
            5 => ['region' => [3, 1], 'portal' => [2], 'same' => [5, 4]],
            9 => ['region' => [1, 4], 'portal' => [2], 'same' => [4, 5]],
        ],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([['what' => 'terms:region', 'reference' => '1,3', 'twin' => '1,4']]);
});

it('fails the gate for terms that cannot be read, naming which side', function (): void {
    $error = new WP_Error('x', 'Bad.');
    gsetup(gpair([
        'object_taxonomies' => ['a', 'b', 'c'],
        'terms' => [5 => ['a' => $error, 'b' => [1], 'c' => $error], 9 => ['a' => [1], 'b' => $error, 'c' => $error]],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([
        ['what' => 'terms:a', 'reference' => 'UNREADABLE', 'twin' => 'read'],
        ['what' => 'terms:b', 'reference' => 'read', 'twin' => 'UNREADABLE'],
        ['what' => 'terms:c', 'reference' => 'UNREADABLE', 'twin' => 'UNREADABLE'],
    ]);
});

/** Answers the custom table and FacetWP queries. */
function gtables(bool $physicians, ?array $row_a, ?array $row_b, ?int $ca = null, ?int $cb = null): Closure
{
    return static function (string $m, string $q) use ($physicians, $row_a, $row_b, $ca, $cb): mixed {
        if ($m === 'get_var' && str_contains($q, 'SHOW TABLES')) {
            return str_contains($q, 'physicians') ? ($physicians ? 'wp_uamswp_physicians' : null) : (str_contains($q, 'facetwp_index') && $ca !== null ? 'wp_facetwp_index' : null);
        }

        if ($m === 'get_row') {
            return str_contains($q, 'post_id = 5') ? $row_a : $row_b;
        }

        if ($m === 'get_var' && str_contains($q, 'COUNT')) {
            return str_contains($q, 'post_id = 5') ? $ca : $cb;
        }

        return null;
    };
}

it('compares nothing in the custom table when there is no table', function (): void {
    $rec = &gsetup(gpair(['db' => gtables(false, null, null)]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([])->and($out['notes'])->toBe([])->and($rec['db']->of('get_row'))->toBe([]);
});

it('notes that the custom table is not compared once the plugin that writes it is off', function (): void {
    $rec = &gsetup(gpair(['db' => gtables(true, ['post_id' => 5, 'npi' => '1'], null), 'custom_tables' => false]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([])
        ->and($out['notes'])->toBe(['Not compared: the uamswp_physicians table. ACF Custom Database Tables is not active, so saves no longer write it.'])
        ->and($rec['db']->of('get_row'))->toBe([]);
});

it('fails the gate when the twin has no custom table row', function (): void {
    gsetup(gpair(['db' => gtables(true, ['post_id' => 5, 'npi' => '1'], null)]));

    expect((new Provider_Gate)->compare(5, 9)['diffs'])->toBe([['what' => 'table:uamswp_physicians', 'reference' => 'row present', 'twin' => 'MISSING']]);
});

it('does not compare columns when the reference has no row, and the twin has one', function (): void {
    gsetup(gpair(['db' => gtables(true, null, ['post_id' => 9, 'npi' => '1'])]));

    expect((new Provider_Gate)->compare(5, 9)['diffs'])->toBe([]);
});

it('reads both rows of the custom table by post id, as associative arrays', function (): void {
    $rec = &gsetup(gpair(['db' => gtables(true, ['post_id' => 5], ['post_id' => 9])]));

    (new Provider_Gate)->compare(5, 9);

    expect(array_column($rec['db']->of('get_row'), 1))->toBe(['SELECT * FROM wp_uamswp_physicians WHERE post_id = 5', 'SELECT * FROM wp_uamswp_physicians WHERE post_id = 9'])
        ->and(array_column($rec['db']->of('get_row'), 2))->toBe([ARRAY_A, ARRAY_A]);
});

it('compares each custom table column, leaving out the ids, the deprecated names and the stale columns', function (): void {
    $row_a = ['id' => '1', 'post_id' => '5', 'npi' => '111', 'old' => 'o', 'stale' => 's', 'same' => 'v', 'locs' => '[10,11]', 'plain' => '[7]'];
    $row_b = ['id' => '2', 'post_id' => '9', 'npi' => '222', 'old' => 'p', 'stale' => 't', 'same' => 'v', 'locs' => '[10]', 'plain' => '[8]'];
    gsetup(gpair([
        'db' => gtables(true, $row_a, $row_b),
        'defs' => gdefs(gf('locs', 'relationship'), gf('plain')),
        'deprecated' => ['old'],
        'mapped' => ['id', 'post_id', 'npi', 'old', 'same', 'locs', 'plain'],
        'existing' => [10],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([
        ['what' => 'column:npi', 'reference' => '111', 'twin' => '222'],
        ['what' => 'column:plain', 'reference' => '[7]', 'twin' => '[8]'],
    ])->and($out['notes'])->toBe(['Not compared (deprecated, not writable): old.', 'Not compared (table columns ACF Custom Database Tables no longer writes): stale.']);
});

it('compares every column when the definition cannot be read', function (): void {
    gsetup(gpair(['db' => gtables(true, ['post_id' => '5', 'a' => '1'], ['post_id' => '9', 'a' => '2']), 'mapped' => []]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([['what' => 'column:a', 'reference' => '1', 'twin' => '2']])->and($out['notes'])->toBe([]);
});

it('reads a missing twin column as empty', function (): void {
    gsetup(gpair(['db' => gtables(true, ['post_id' => '5', 'a' => ''], ['post_id' => '9'])]));

    expect((new Provider_Gate)->compare(5, 9)['diffs'])->toBe([]);
});

it('decodes the lists of a post link column, serialized or JSON, before comparing', function (): void {
    gsetup(gpair([
        'db' => gtables(true, ['post_id' => '5', 'locs' => serialize([10, 11]), 'objs' => '[10]'], ['post_id' => '9', 'locs' => '[10]', 'objs' => serialize([10])]),
        'defs' => gdefs(gf('locs', 'relationship'), gf('objs', 'post_object')),
        'existing' => [10],
    ]));

    expect((new Provider_Gate)->compare(5, 9)['diffs'])->toBe([]);
});

it('keeps a column value that is not a list as the string it is', function (): void {
    gsetup(gpair([
        'db' => gtables(true, ['post_id' => '5', 'locs' => '[not json'], ['post_id' => '9', 'locs' => '[not json']),
        'defs' => gdefs(gf('locs', 'relationship')),
    ]));

    expect((new Provider_Gate)->compare(5, 9)['diffs'])->toBe([]);
});

it('notes the FacetWP index of a twin that is a draft, and fails the gate for a published twin with none', function (): void {
    $draft = &gsetup(gpair(['db' => gtables(false, null, null, 4, 0), 'status' => [9 => 'draft']]));
    $draft_out = (new Provider_Gate)->compare(5, 9);
    gsetup(gpair(['db' => gtables(false, null, null, 4, 0), 'status' => [9 => 'publish']]));
    $none = (new Provider_Gate)->compare(5, 9);
    gsetup(gpair(['db' => gtables(false, null, null, 0, 0), 'status' => [9 => 'publish']]));
    $both_none = (new Provider_Gate)->compare(5, 9);
    gsetup(gpair(['db' => gtables(false, null, null, 4, 2), 'status' => [9 => 'publish']]));
    $some = (new Provider_Gate)->compare(5, 9);

    expect($draft_out['notes'])->toBe(['FacetWP index not compared: the twin is a draft and FacetWP indexes published posts only (reference has 4 rows).'])
        ->and($draft_out['diffs'])->toBe([])
        ->and($none['diffs'])->toBe([['what' => 'facetwp_index', 'reference' => '4 rows', 'twin' => '0 rows']])->and($none['notes'])->toBe([])
        ->and($both_none['diffs'])->toBe([])->and($some['diffs'])->toBe([])
        ->and(array_column($draft['db']->of('get_var'), 1))->toContain('SELECT COUNT(*) FROM wp_facetwp_index WHERE post_id = 5');
});

it('reads no FacetWP rows when there is no index table', function (): void {
    $rec = &gsetup(gpair(['db' => gtables(false, null, null)]));

    (new Provider_Gate)->compare(5, 9);

    expect(array_filter(array_column($rec['db']->of('get_var'), 1), static fn (string $q): bool => str_contains($q, 'COUNT')))->toBe([]);
});

/* -- custom_tables_write ---------------------------------------------------------------------- */

it('sees the custom-table writer when a callback of its plugin is hooked to the save', function (): void {
    $hooked = static fn (array $callbacks): array => ['acf/pre_update_value' => new WP_Hook($callbacks)];
    $plugin = new Intercept;

    $GLOBALS['wp_filter'] = $hooked([10 => [['function' => [$plugin, 'save']]]]);
    $yes = Provider_Gate::custom_tables_write();
    $GLOBALS['wp_filter'] = $hooked([5 => [['function' => 'strtoupper']], 20 => [['function' => [new stdClass, 'x']], ['function' => [$plugin, 'save']]]]);
    $later = Provider_Gate::custom_tables_write();
    $GLOBALS['wp_filter'] = $hooked([10 => [['function' => 'strtoupper'], ['function' => ['ACFCustomDatabaseTables\Intercept', 'save']], ['function' => [new stdClass, 'x']]]]);
    $none = Provider_Gate::custom_tables_write();
    $GLOBALS['wp_filter'] = $hooked([]);
    $empty = Provider_Gate::custom_tables_write();
    $GLOBALS['wp_filter'] = ['acf/pre_update_value' => 'not a hook'];
    $other = Provider_Gate::custom_tables_write();

    expect($yes)->toBeTrue()->and($later)->toBeTrue()->and($none)->toBeFalse()->and($empty)->toBeFalse()->and($other)->toBeFalse();
});

it('does not take a class that merely contains the plugin namespace for the plugin', function (): void {
    $GLOBALS['wp_filter'] = ['acf/pre_update_value' => new WP_Hook([10 => [['function' => [new class
    {
        public function save(): void {}
    }, 'save']]]])];

    expect(Provider_Gate::custom_tables_write())->toBeFalse();
});

/* -- gaps a Linux mutation run found ---------------------------------------------------------------- */

it('reads the provider fields and every value as stored, not as formatted', function (): void {
    $rec = &gsetup(gpair(['defs' => gdefs(gf('a'), gf('b', 'relationship')), 'values' => [5 => ['field_a' => 'x', 'field_b' => [10]], 9 => ['field_a' => 'y']], 'existing' => [10]]));

    (new Provider_Gate)->build_input(5);
    $built = $rec['get_field'];
    $built_for = $rec['fields_for'];
    (new Provider_Gate)->compare(5, 9);

    expect($built_for)->toBe([['post_type' => 'provider']])
        ->and(array_unique(array_column($built, 2)))->toBe([false])
        ->and(count($rec['get_field']))->toBe(count($built) + 4)
        ->and(array_unique(array_column($rec['get_field'], 2)))->toBe([false])
        ->and($rec['fields_for'])->toBe([['post_type' => 'provider'], ['post_type' => 'provider']]);
});

it('asks for the term ids of each taxonomy, and sorts both sides before comparing', function (): void {
    $rec = &gsetup(gpair([
        'object_taxonomies' => ['region'],
        'terms' => [5 => ['region' => [1, 2]], 9 => ['region' => [2, 1]]],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([])->and($rec['terms_args'])->toBe([['fields' => 'ids'], ['fields' => 'ids']]);
});

it('names the ids of deleted links as numbers, whatever way they were stored', function (): void {
    gsetup(['defs' => gdefs(gf('locs', 'relationship')), 'values' => [5 => ['field_locs' => ['07', '08']]], 'existing' => [8]]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['skipped'])->toBe(['locs link(s) to deleted post(s) 7']);
});

it('keeps a single link that is not a post id, or is zero, as it is', function (): void {
    gsetup([
        'defs' => gdefs(gf('boss', 'post_object'), gf('zero', 'post_object'), gf('text', 'post_object'), gf('float', 'post_object'), gf('str', 'post_object')),
        'values' => [5 => ['field_boss' => 'abc', 'field_zero' => '0', 'field_text' => 0, 'field_float' => '0.0', 'field_str' => '14']],
        'existing' => [14],
    ]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['boss' => 'abc', 'zero' => '0', 'text' => 0, 'float' => '0.0', 'str' => '14'])->and($out['skipped'])->toBe([]);
});

it('goes on to the next field after one with an empty value, and after one with no sub-field value', function (): void {
    gsetup([
        'defs' => gdefs(gf('blank'), gf('g', 'group', ['sub_fields' => [gf('a')]]), gf('kept')),
        'values' => [5 => ['field_blank' => '', 'field_g' => ['field_a' => null], 'field_kept' => 'k']],
    ]);

    expect((new Provider_Gate)->build_input(5)['input'])->toBe(['kept' => 'k']);
});

it('leaves out an empty reference sub-field of every type, and a group or repeater that holds nothing else', function (): void {
    $types = ['taxonomy', 'post_object', 'relationship', 'image', 'file', 'gallery', 'user'];
    $subs = array_map(static fn (string $t): array => gf('s_'.$t, $t, ['taxonomy' => 'building']), $types);
    $values = array_combine(array_map(static fn (string $t): string => 'field_s_'.$t, $types), array_fill(0, count($types), ''));
    gsetup([
        'defs' => gdefs(gf('g', 'group', ['sub_fields' => $subs]), gf('r', 'repeater', ['sub_fields' => $subs])),
        'values' => [5 => ['field_g' => $values, 'field_r' => [$values]]],
    ]);

    $out = (new Provider_Gate)->build_input(5);

    expect($out['input'])->toBe(['r' => [[]]]);
});

it('sends nothing for a group whose value is not a list of sub-fields, and one empty row for a repeater that is not', function (): void {
    gsetup([
        'defs' => gdefs(gf('g', 'group', ['sub_fields' => [gf('a')]]), gf('r', 'repeater', ['sub_fields' => [gf('a')]])),
        'values' => [5 => ['field_g' => 'junk', 'field_r' => 'junk']],
    ]);

    expect((new Provider_Gate)->build_input(5)['input'])->toBe(['r' => [[]]]);
});

it('compares a field after a deprecated one, and the lists of nested values by what they hold', function (): void {
    gsetup(gpair([
        'defs' => gdefs(gf('old'), gf('a'), gf('n')),
        'deprecated' => ['old'],
        'values' => [5 => ['field_old' => 'o', 'field_a' => 'x', 'field_n' => [false, 'p']], 9 => ['field_a' => 'y', 'field_n' => ['', 'p']]],
    ]));

    $out = (new Provider_Gate)->compare(5, 9);

    expect($out['diffs'])->toBe([['what' => 'acf:a', 'reference' => 'x', 'twin' => 'y']]);
});

it('decodes a list of objects in a post link column to arrays before comparing', function (): void {
    gsetup(gpair([
        'db' => gtables(true, ['post_id' => '5', 'locs' => '[{"a":1}]'], ['post_id' => '9', 'locs' => '[{"a":1}]']),
        'defs' => gdefs(gf('locs', 'relationship')),
    ]));

    expect((new Provider_Gate)->compare(5, 9)['diffs'])->toBe([]);
});

it('reads the FacetWP counts as numbers, and accepts a single indexed row for the twin', function (): void {
    $counts = static fn (string $ref, string $twin): Closure => static function (string $m, string $q) use ($ref, $twin): mixed {
        if ($m === 'get_var' && str_contains($q, 'SHOW TABLES')) {
            return str_contains($q, 'facetwp_index') ? 'wp_facetwp_index' : null;
        }

        return $m === 'get_var' && str_contains($q, 'COUNT') ? (str_contains($q, 'post_id = 5') ? $ref : $twin) : null;
    };
    gsetup(gpair(['db' => $counts('3', '0'), 'status' => [9 => 'publish']]));
    $none = (new Provider_Gate)->compare(5, 9);
    gsetup(gpair(['db' => $counts('3', '1'), 'status' => [9 => 'publish']]));
    $one = (new Provider_Gate)->compare(5, 9);

    expect($none['diffs'])->toBe([['what' => 'facetwp_index', 'reference' => '3 rows', 'twin' => '0 rows']])->and($one['diffs'])->toBe([]);
});

it('goes on to the second custom table when the first does not exist', function (): void {
    $answer = static function (string $m, string $q): mixed {
        if ($m === 'get_var') {
            return str_contains($q, "'wp_uamswp_locations'") ? 'wp_uamswp_locations' : null;
        }

        return $m === 'get_col' ? ['id', 'post_id'] : [];
    };
    $rec = &gsetup(['posts' => [41 => gtwin()], 'db' => $answer]);

    Provider_Gate::remove_twin(41);

    expect($rec['db']->of('delete'))->toBe([['delete', 'wp_uamswp_locations', ['post_id' => 41]]]);
});

it('leaves out a shown group sub-field whose value is not usable, and notes a FacetWP index of one row', function (): void {
    gsetup([
        'defs' => gdefs(gf('g', 'group', ['sub_fields' => [gf('off'), gf('tax', 'taxonomy', ['taxonomy' => 'nowhere']), gf('on')]])),
        'values' => [5 => ['field_g' => ['field_off' => false, 'field_tax' => [3], 'field_on' => 'yes']]],
    ]);

    $out = (new Provider_Gate)->build_input(5);
    $counts = static fn (string $m, string $q): mixed => $m === 'get_var' && str_contains($q, 'SHOW TABLES') ? (str_contains($q, 'facetwp_index') ? 'wp_facetwp_index' : null) : ($m === 'get_var' ? (str_contains($q, 'post_id = 5') ? '1' : '0') : null);
    gsetup(gpair(['db' => $counts, 'status' => [9 => 'publish']]));
    $one = (new Provider_Gate)->compare(5, 9);

    expect($out['input'])->toBe(['g' => ['on' => 'yes']])
        ->and($one['diffs'])->toBe([['what' => 'facetwp_index', 'reference' => '1 rows', 'twin' => '0 rows']]);
});
