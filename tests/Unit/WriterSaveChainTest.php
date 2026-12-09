<?php

/**
 * Acf_Writer::write() end to end with ACF present: type checks, name to key conversion for every
 * field type, the update merge, required and ACF validation, the post row, the save chain and the
 * result. Every ACF and WordPress function is a Brain Monkey stub, and Acf_Schema and
 * Reference_Resolver are redefined, so each test pins what the writer itself decides.
 *
 * The file name sorts after every test that needs ACF's functions absent: Brain Monkey defines a
 * function for the rest of the process (AcfSchemaTest needs acf_get_field_groups() absent,
 * AcfWriterNoAcfTest acf_save_post(), DescribeSiteWithoutAcfTest get_field()). The one test here that
 * needs acf_reset_validation_errors() absent runs before the first that defines it.
 *
 * @see includes/services/class-acf-writer.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpPostStandIn.php';

if (! class_exists('ACFCustomDatabaseTablesIntercept')) {
    /** Stands in for ACF Custom Database Tables' field intercept: only its name and reset() matter. */
    final class ACFCustomDatabaseTablesIntercept
    {
        public int $resets = 0;

        public function reset(): void
        {
            $this->resets++;
        }
    }
}

if (! class_exists('ACFCustomDatabaseTablesNoReset')) {
    /** The right class name without a reset() method. */
    final class ACFCustomDatabaseTablesNoReset {}
}

afterEach(function (): void {
    unset($GLOBALS['wp_filter']);
    $_POST = [];
    unset($GLOBALS['post']);
});

/**
 * A field definition as Acf_Schema::fields_for() returns it.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function wf(string $name, string $type = 'text', array $extra = []): array
{
    return array_merge(['key' => 'field_'.$name, 'name' => $name, 'type' => $type], $extra);
}

/**
 * Definitions by name.
 *
 * @param  array<string, mixed>  ...$fields
 * @return array<string, array<string, mixed>>
 */
function wdefs(array ...$fields): array
{
    $out = [];
    foreach ($fields as $f) {
        $out[$f['name']] = $f;
    }

    return $out;
}

/**
 * Runs Acf_Writer::write() with every collaborator stubbed, and returns the result with a record of
 * what was called. Options (all optional):
 *   defs, existing (field key => stored value), tabs (field key => tab definition), problems (image
 *   problem text by attachment id), acf_errors, post (the post get_post returns, null for none),
 *   saved (what wp_insert_post and wp_update_post return), type (post type of an existing post),
 *   resolver (term|post|attachment|user => callable), after_save.
 *
 * @param  array<string, mixed>  $args
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function wrun(array $args, array $o = []): array
{
    $rec = [
        'fields_for' => [], 'get_field' => [], 'validate' => [], 'validate_post' => null, 'insert' => [], 'update' => [],
        'save_chain' => [], 'cleaned' => [], 'resets' => 0, 'image' => [], 'resolved' => [], 'post_during' => null, 'global_post_during' => null,
        'added' => [], 'removed' => [],
    ];
    $args += ['post_type' => 'provider'];
    Functions\when('post_type_exists')->alias(static fn (string $t): bool => $t !== 'bogus');
    Functions\when('get_post_type')->alias(static fn (int $id): string => $o['type'] ?? 'provider');
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static function (array $loc) use (&$rec, $o): array {
        $rec['fields_for'][] = $loc;

        return $o['defs'] ?? [];
    });
    Patchwork\redefine([Acf_Schema::class, 'enclosing_tab'], static fn (array $field): ?array => $o['tabs'][$field['key']] ?? null);
    Patchwork\redefine([Acf_Schema::class, 'image_size_problem'], static function (array $field, mixed $value) use (&$rec, $o): ?string {
        $rec['image'][] = [$field['name'], $value];

        return $o['problems'][Value_key($value)] ?? null;
    });
    Functions\when('get_field')->alias(static function (string $key, int $id, bool $format) use (&$rec, $o): mixed {
        $rec['get_field'][] = [$key, $id, $format];

        return $o['existing'][$key] ?? null;
    });
    Functions\when('acf_reset_validation_errors')->alias(static function () use (&$rec): void {
        $rec['resets']++;
    });
    Functions\when('acf_validate_values')->alias(static function (array $values, string $prefix) use (&$rec): bool {
        $rec['validate'][] = [$values, $prefix];
        $rec['validate_post'] = $_POST;

        return true;
    });
    Functions\when('acf_get_validation_errors')->alias(static fn () => $o['acf_errors'] ?? false);
    Functions\when('acf_get_field')->alias(static fn (string $key) => $o['acf_fields'][$key] ?? false);
    Functions\when('wp_strip_all_tags')->alias(static fn (string $s): string => 'N('.$s.')');
    Functions\when('esc_url_raw')->alias(static fn (string $s): string => 'U('.$s.')');
    Functions\when('wp_kses_post')->alias(static fn (string $s): string => 'H('.$s.')');
    Functions\when('wp_slash')->alias(static fn (array $a): array => $a + ['_slashed' => true]);
    Functions\when('wp_insert_post')->alias(static function (array $post, bool $wp_error) use (&$rec, $o): mixed {
        $rec['insert'][] = [$post, $wp_error];

        return $o['saved'] ?? 41;
    });
    Functions\when('wp_update_post')->alias(static function (array $post, bool $wp_error) use (&$rec, $o): mixed {
        $rec['update'][] = [$post, $wp_error];

        return $o['saved'] ?? $post['ID'];
    });
    Functions\when('get_post')->alias(static fn (int $id): ?object => array_key_exists('post', $o) ? $o['post'] : new WP_Post(['ID' => $id, 'post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'T', 'post_name' => 't', 'post_excerpt' => 'E', 'post_parent' => '3']));
    Functions\when('acf_save_post')->alias(static function (int $id, array $values) use (&$rec): void {
        $rec['save_chain'][] = [$id, $values];
        $rec['post_during'] = $_POST;
        $rec['global_post_during'] = $GLOBALS['post'] ?? null;
    });
    Functions\when('clean_post_cache')->alias(static function (int $id) use (&$rec): void {
        $rec['cleaned'][] = $id;
    });
    Functions\when('get_edit_post_link')->alias(static fn (int $id, string $ctx): string => 'edit-'.$id.'-'.$ctx);
    Functions\when('get_preview_post_link')->alias(static fn (int $id): string => 'preview-'.$id);
    Functions\when('get_permalink')->alias(static fn (int $id): string => 'permalink-'.$id);
    Functions\when('add_filter')->alias(static function (string $hook, callable $fn, int $priority, int $n) use (&$rec): bool {
        $rec['added'][] = [$hook, $fn, $priority, $n];

        return true;
    });
    Functions\when('remove_filter')->alias(static function (string $hook, callable $fn, int $priority) use (&$rec): bool {
        $rec['removed'][] = [$hook, $fn, $priority];

        return true;
    });
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);
    $resolver = new Reference_Resolver;
    foreach (['term', 'post', 'attachment', 'user'] as $kind) {
        Patchwork\redefine([Reference_Resolver::class, $kind], function (...$a) use (&$rec, $o, $kind): int|WP_Error {
            $rec['resolved'][] = [$kind, ...$a];
            $fn = $o['resolver'][$kind] ?? null;

            return $fn ? $fn(...$a) : 500;
        });
    }

    $_POST = ['sentinel' => 'x'];
    unset($GLOBALS['post']);
    $GLOBALS['post'] = 'outer-post';
    $writer = new Acf_Writer($resolver);
    $rec['result'] = $writer->write($args);
    $rec['post_after'] = $_POST;
    $rec['global_after'] = $GLOBALS['post'];
    $rec['writer'] = $writer;
    $_POST = [];

    return $rec;
}

/** The key an image value is looked up by in the problems map. */
function Value_key(mixed $v): string
{
    return is_scalar($v) ? (string) $v : 'array';
}

it('does not reset validation errors when ACF has no such function', function (): void {
    expect(function_exists('acf_reset_validation_errors'))->toBeFalse();
    Functions\when('post_type_exists')->justReturn(true);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $loc): array => []);
    Functions\when('acf_validate_values')->justReturn(true);
    Functions\when('acf_get_validation_errors')->justReturn(false);
    Functions\when('wp_slash')->alias(static fn (array $a): array => $a);
    Functions\when('wp_insert_post')->justReturn(41);
    Functions\when('acf_save_post')->justReturn(null);
    Functions\when('get_post')->justReturn(new WP_Post(['ID' => 41]));
    Functions\when('clean_post_cache')->justReturn(null);
    Functions\when('get_edit_post_link')->justReturn('e');
    Functions\when('get_preview_post_link')->justReturn('p');
    Functions\when('get_permalink')->justReturn('l');
    Functions\when('is_wp_error')->justReturn(false);
    Functions\when('add_filter')->justReturn(true);

    $out = (new Acf_Writer(new Reference_Resolver))->write(['post_type' => 'provider']);

    expect($out['post_id'])->toBe(41);
});

it('builds its own resolver when none is passed', function (): void {
    $writer = new Acf_Writer;

    $resolver = (new ReflectionProperty(Acf_Writer::class, 'resolver'))->getValue($writer);

    expect($resolver)->toBeInstanceOf(Reference_Resolver::class);
});

it('has no warnings after a write, or before one', function (): void {
    $r = wrun(['post_type' => 'provider', 'post' => ['post_title' => 'T']]);

    expect($r['writer']->warnings())->toBe([])->and($r['result']['warnings'])->toBe([]);
});

it('refuses an unknown post type', function (): void {
    $r = wrun(['post_type' => 'bogus']);

    expect($r['result']->get_error_code())->toBe('uamswp_bad_type')
        ->and($r['result']->get_error_message())->toBe('Unknown post type: bogus')
        ->and($r['fields_for'])->toBe([]);
});

it('refuses an update of a post of another type, and asks for the type of the post it was given', function (): void {
    $r = wrun(['post_type' => 'provider', 'post_id' => '7'], ['type' => 'page']);

    expect($r['result']->get_error_code())->toBe('uamswp_type_mismatch')
        ->and($r['result']->get_error_message())->toBe('Post 7 is not a provider.');
});

it('reads the field definitions for the post type', function (): void {
    $r = wrun(['post_type' => 'location', 'post' => []]);

    expect($r['fields_for'])->toBe([['post_type' => 'location']]);
});

it('rejects derived and unknown names together, each with its own message', function (): void {
    $r = wrun(['fields' => ['full_name' => 'x', 'zzz' => 'y', 'ok' => 'z'], 'reject' => ['full_name']], ['defs' => wdefs(wf('ok'), wf('full_name'))]);

    expect($r['result']->get_error_code())->toBe('uamswp_validation')
        ->and($r['result']->get_error_message())->toBe('Validation failed.')
        ->and($r['result']->get_error_data())->toBe(['errors' => [
            ['field' => 'full_name', 'message' => 'This field is derived on save and cannot be set directly.'],
            ['field' => 'zzz', 'message' => 'Unknown field for post type provider. Call get-schema.'],
        ]])
        ->and($r['insert'])->toBe([]);
});

it('treats a name that is both rejected and unknown as derived, not unknown', function (): void {
    $r = wrun(['fields' => ['gone' => 'x'], 'reject' => ['gone']]);

    expect($r['result']->get_error_data()['errors'])->toBe([['field' => 'gone', 'message' => 'This field is derived on save and cannot be set directly.']]);
});

it('compares reject names strictly', function (): void {
    $r = wrun(['fields' => [0 => 'x'], 'reject' => ['0']], ['defs' => []]);

    expect($r['result']->get_error_data()['errors'][0]['message'])->toBe('Unknown field for post type provider. Call get-schema.');
});

it('converts each name to its field key and sends the converted values to ACF', function (): void {
    $r = wrun(['fields' => ['nickname' => 'Nick', 'on' => 'yes']], ['defs' => wdefs(wf('nickname'), wf('on', 'true_false'))]);

    expect($r['save_chain'])->toBe([[41, ['field_nickname' => 'Nick', 'field_on' => '1']]])
        ->and($r['validate'])->toBe([[['field_nickname' => 'Nick', 'field_on' => '1'], 'acf']]);
});

it('returns the conversion errors without writing, naming each field path', function (): void {
    $r = wrun(['fields' => ['g' => 'not an object', 'r' => 'nor this']], ['defs' => wdefs(wf('g', 'group'), wf('r', 'repeater'))]);

    expect($r['result']->get_error_data()['errors'])->toBe([
        ['field' => 'g', 'message' => 'Expected an object.'],
        ['field' => 'r', 'message' => 'Expected an array of rows.'],
    ])->and($r['insert'])->toBe([]);
});

it('keeps a field whose conversion is an empty string', function (): void {
    $r = wrun(['fields' => ['pic' => '']], ['defs' => wdefs(wf('pic', 'image'))]);

    expect($r['save_chain'][0][1])->toBe(['field_pic' => '']);
});

it('creates with no existing values read', function (): void {
    $r = wrun(['fields' => ['a' => 'x']], ['defs' => wdefs(wf('a'), wf('b'))]);

    // Only the read-back of the field that was not written, on the new post: nothing before the save.
    expect($r['get_field'])->toBe([['field_b', 41, false]]);
});

it('merges what the record already holds on an update, and leaves out what the form would hide', function (): void {
    $hidden = wf('hidden', 'text', ['conditional_logic' => [[['field' => 'field_switch', 'operator' => '==', 'value' => '1']]]]);
    $r = wrun(
        ['post_id' => 9, 'fields' => ['a' => 'new']],
        [
            'defs' => wdefs(wf('a'), wf('b'), wf('switch', 'true_false'), $hidden, wf('empty'), wf('falsy')),
            'existing' => ['field_a' => 'old', 'field_b' => 'kept', 'field_switch' => '0', 'field_hidden' => 'shown?', 'field_falsy' => false],
        ]
    );

    // The first five reads are the merge, the next five the read-back of every field not sent.
    expect(array_column(array_slice($r['get_field'], 0, 5), 0))->toBe(['field_b', 'field_switch', 'field_hidden', 'field_empty', 'field_falsy'])
        ->and(count($r['get_field']))->toBe(10)
        ->and($r['get_field'][0])->toBe(['field_b', 9, false])
        ->and($r['save_chain'][0][1])->toBe(['field_a' => 'new', 'field_b' => 'kept', 'field_switch' => '0']);
});

it('keeps an existing zero or empty string, which are values', function (): void {
    $r = wrun(['post_id' => 9, 'post' => []], ['defs' => wdefs(wf('n', 'number'), wf('s')), 'existing' => ['field_n' => 0, 'field_s' => '']]);

    expect($r['save_chain'][0][1])->toBe(['field_n' => 0, 'field_s' => '']);
});

it('shapes an existing value as the form would post it, using every stored value for conditions', function (): void {
    $r = wrun(
        ['post_id' => 9, 'post' => []],
        ['defs' => wdefs(wf('person', 'post_object'), wf('tags', 'taxonomy')), 'existing' => ['field_person' => 12, 'field_tags' => []]]
    );

    expect($r['save_chain'][0][1])->toBe(['field_person' => '12', 'field_tags' => '']);
});

it('hides an existing field when its enclosing tab is hidden', function (): void {
    $tab = wf('tab', 'tab', ['conditional_logic' => [[['field' => 'field_flag', 'operator' => '==', 'value' => '1']]]]);
    $r = wrun(
        ['post_id' => 9, 'post' => []],
        ['defs' => wdefs(wf('inside'), wf('flag', 'true_false')), 'existing' => ['field_inside' => 'v', 'field_flag' => '0'], 'tabs' => ['field_inside' => $tab]]
    );

    expect($r['save_chain'][0][1])->toBe(['field_flag' => '0']);
});

it('posts a blank for each always-post field the form shows, and none for others', function (): void {
    $hidden = wf('hid', 'text', ['conditional_logic' => [[['field' => 'field_switch', 'operator' => '==', 'value' => '1']]]]);
    $r = wrun(
        ['fields' => ['given' => 'x', 'switch' => '0'], 'always_post' => ['given', 'blank', 'missing', 'hid', 'switch']],
        ['defs' => wdefs(wf('given'), wf('blank'), wf('switch', 'true_false'), $hidden)]
    );

    expect($r['save_chain'][0][1])->toBe(['field_given' => 'x', 'field_switch' => '0', 'field_blank' => '']);
});

it('posts no blanks when the always-post list is empty', function (): void {
    $r = wrun(['fields' => ['a' => 'x'], 'always_post' => []], ['defs' => wdefs(wf('a'), wf('b'))]);

    expect($r['save_chain'][0][1])->toBe(['field_a' => 'x']);
});

it('looks an always-post name up by its key form', function (): void {
    $r = wrun(['always_post' => ['7']], ['defs' => [7 => wf('seven')]]);

    expect($r['save_chain'][0][1])->toBe(['field_seven' => '']);
});

it('requires each required field that is shown and empty, and skips derived and hidden ones', function (): void {
    $hid = wf('hid', 'text', ['required' => 1, 'conditional_logic' => [[['field' => 'field_switch', 'operator' => '==', 'value' => '1']]]]);
    $r = wrun(
        ['fields' => ['switch' => '0'], 'reject' => ['derived']],
        ['defs' => wdefs(wf('need', 'text', ['required' => 1]), wf('derived', 'text', ['required' => 1]), wf('switch', 'true_false'), $hid, wf('opt'), wf('filled', 'text', ['required' => 1]))]
    );

    expect($r['result']->get_error_data()['errors'])->toBe([
        ['field' => 'need', 'message' => 'Required.'],
        ['field' => 'filled', 'message' => 'Required.'],
    ]);
});

it('accepts a required field that has a value', function (): void {
    $r = wrun(['fields' => ['need' => 'x']], ['defs' => wdefs(wf('need', 'text', ['required' => 1]))]);

    expect($r['result'])->toBeArray();
});

it('resets validation errors before and after ACF validates', function (): void {
    $r = wrun(['fields' => ['a' => 'x']], ['defs' => wdefs(wf('a'))]);

    expect($r['resets'])->toBe(2);
});

it('validates with the submission in the request, then restores the request', function (): void {
    $r = wrun(['fields' => ['a' => 'x']], ['defs' => wdefs(wf('a'))]);

    expect($r['validate_post'])->toBe(['acf' => ['field_a' => 'x']])
        ->and($r['post_after'])->toBe(['sentinel' => 'x']);
});

it('restores the request when ACF validation throws', function (): void {
    $_POST = ['sentinel' => 'x'];
    Functions\when('post_type_exists')->justReturn(true);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $loc): array => wdefs(wf('a')));
    Functions\when('add_filter')->justReturn(true);
    Functions\when('acf_reset_validation_errors')->justReturn(null);
    Functions\when('acf_validate_values')->alias(static function (): never {
        throw new RuntimeException('validator failed');
    });
    $thrown = null;

    try {
        (new Acf_Writer(new Reference_Resolver))->write(['post_type' => 'provider', 'fields' => ['a' => 'x']]);
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }
    $after = $_POST;
    $_POST = [];

    expect($thrown)->toBe('validator failed')->and($after)->toBe(['sentinel' => 'x']);
});

it('reports each ACF validation error under the field name from its input, with tags stripped', function (): void {
    $r = wrun(
        ['fields' => ['a' => 'x']],
        [
            'defs' => wdefs(wf('a')),
            'acf_fields' => ['field_rep' => ['name' => 'rep'], 'field_sub' => ['name' => 'sub']],
            'acf_errors' => [
                ['input' => 'acf[field_a]', 'message' => '<b>Bad</b>'],
                ['input' => 'acf[field_rep][row-2][field_sub]', 'message' => 'Row bad'],
                ['input' => 'plain', 'message' => 'Loose'],
                ['input' => '', 'message' => null],
                'not an array',
            ],
        ]
    );

    expect($r['result']->get_error_data()['errors'])->toBe([
        ['field' => 'field_a', 'message' => 'N(<b>Bad</b>)'],
        ['field' => 'rep.[2].sub', 'message' => 'N(Row bad)'],
        ['field' => 'plain', 'message' => 'N(Loose)'],
        ['field' => '', 'message' => 'N(Invalid value)'],
        ['field' => '', 'message' => 'N(Invalid value)'],
    ]);
});

it('ignores a validation result that is not an array', function (): void {
    $r = wrun(['fields' => ['a' => 'x']], ['defs' => wdefs(wf('a')), 'acf_errors' => 'oops']);

    expect($r['result'])->toBeArray();
});

it('checks the size of an image or gallery sent in this call, and reports each problem under the field name', function (): void {
    $r = wrun(
        ['fields' => ['pic' => 'a.png', 'gal' => ['b.png', 'c.png'], 'txt' => 'x']],
        [
            'defs' => wdefs(wf('pic', 'image'), wf('gal', 'gallery'), wf('txt')),
            'resolver' => ['attachment' => static fn (mixed $ref): int => $ref === 'a.png' ? 61 : ($ref === 'b.png' ? 62 : 63)],
            'problems' => ['61' => 'Too small.', '63' => 'Too wide.'],
        ]
    );

    expect($r['image'])->toBe([['pic', '61'], ['gal', '62'], ['gal', '63']])
        ->and($r['result']->get_error_data()['errors'])->toBe([
            ['field' => 'pic', 'message' => 'Too small.'],
            ['field' => 'gal', 'message' => 'Too wide.'],
        ]);
});

it('does not check an image the record already holds', function (): void {
    $r = wrun(['post_id' => 9, 'fields' => ['txt' => 'x']], ['defs' => wdefs(wf('pic', 'image'), wf('txt')), 'existing' => ['field_pic' => 12]]);

    expect($r['image'])->toBe([]);
});

it('checks a single image sent as a list as one image', function (): void {
    $r = wrun(['fields' => ['pic' => 'a.png']], ['defs' => wdefs(wf('pic', 'image')), 'resolver' => ['attachment' => static fn (): int => 61]]);

    expect($r['image'])->toBe([['pic', '61']]);
});

it('reports what a dry run would write by name, and writes nothing', function (): void {
    $r = wrun(['post_id' => 0, 'post' => ['post_title' => 'T'], 'fields' => ['a' => 'x'], 'dry_run' => true], ['defs' => wdefs(wf('a'), wf('b'))]);

    expect($r['result'])->toBe([
        'dry_run' => true,
        'post_id' => 0,
        'post' => ['post_title' => 'T'],
        'would_write' => ['a' => 'x'],
        'warnings' => [],
    ])
        ->and($r['insert'])->toBe([])->and($r['update'])->toBe([])->and($r['save_chain'])->toBe([]);
});

it('reports the record id in a dry run of an update', function (): void {
    $r = wrun(['post_id' => '9', 'dry_run' => true], ['defs' => wdefs(wf('a')), 'existing' => ['field_a' => 'v']]);

    expect($r['result']['post_id'])->toBe(9)->and($r['result']['would_write'])->toBe(['a' => 'v']);
});

it('inserts a draft with the post type set, and asks for an error object', function (): void {
    $r = wrun(['post_type' => 'location', 'post' => ['post_title' => 'T']]);

    expect($r['insert'])->toBe([[['post_title' => 'T', 'post_type' => 'location', 'post_status' => 'draft', '_slashed' => true], true]])
        ->and($r['update'])->toBe([]);
});

it('keeps a status that was given, and treats an empty one as not given', function (): void {
    $given = wrun(['post' => ['post_status' => 'pending']]);
    $empty = wrun(['post' => ['post_status' => '']]);

    expect($given['insert'][0][0]['post_status'])->toBe('pending')->and($empty['insert'][0][0]['post_status'])->toBe('draft');
});

it('updates with the id set and no status forced', function (): void {
    $r = wrun(['post_id' => 9, 'post' => ['post_title' => 'T']]);

    expect($r['update'])->toBe([[['post_title' => 'T', 'post_type' => 'provider', 'ID' => 9, '_slashed' => true], true]])
        ->and($r['insert'])->toBe([]);
});

it('returns the error from the post save without running the save chain', function (): void {
    $error = new WP_Error('db', 'Failed.');

    $r = wrun(['post' => []], ['saved' => $error]);

    expect($r['result'])->toBe($error)->and($r['save_chain'])->toBe([]);
});

it('runs the save chain with the request emptied and the saved post as the global, then restores both', function (): void {
    $r = wrun(['fields' => ['a' => 'x']], ['defs' => wdefs(wf('a'))]);

    expect($r['save_chain'])->toBe([[41, ['field_a' => 'x']]])
        ->and($r['post_during'])->toBe([])
        ->and($r['global_post_during'])->toBeInstanceOf(WP_Post::class)
        ->and($r['global_post_during']->ID)->toBe(41)
        ->and($r['post_after'])->toBe(['sentinel' => 'x'])
        ->and($r['global_after'])->toBe('outer-post')
        ->and($r['cleaned'])->toBe([41]);
});

it('casts a numeric saved id to an integer for the chain', function (): void {
    $r = wrun(['post' => []], ['saved' => '41']);

    expect($r['save_chain'][0][0])->toBe(41)->and($r['cleaned'])->toBe([41]);
});

it('removes an ACF field from the request after the chain, whether the chain or the caller left it', function (): void {
    $_POST = ['sentinel' => 'x', 'acf' => ['left' => 'over']];
    Functions\when('post_type_exists')->justReturn(true);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $loc): array => []);
    Functions\when('add_filter')->justReturn(true);
    Functions\when('acf_reset_validation_errors')->justReturn(null);
    Functions\when('acf_validate_values')->justReturn(true);
    Functions\when('acf_get_validation_errors')->justReturn(false);
    Functions\when('wp_slash')->alias(static fn (array $a): array => $a);
    Functions\when('wp_insert_post')->justReturn(41);
    Functions\when('is_wp_error')->justReturn(false);
    Functions\when('get_post')->justReturn(new WP_Post(['ID' => 41]));
    Functions\when('acf_save_post')->alias(static function (): void {
        $_POST = ['acf' => 'during'];
    });
    Functions\when('clean_post_cache')->justReturn(null);
    Functions\when('get_edit_post_link')->justReturn('e');
    Functions\when('get_preview_post_link')->justReturn('p');
    Functions\when('get_permalink')->justReturn('l');

    (new Acf_Writer(new Reference_Resolver))->write(['post_type' => 'provider']);
    $after = $_POST;
    $_POST = [];

    expect($after)->toBe(['sentinel' => 'x']);
});

it('restores the request and the global post when the chain throws', function (): void {
    $_POST = ['sentinel' => 'x'];
    $GLOBALS['post'] = 'outer-post';
    Functions\when('post_type_exists')->justReturn(true);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $loc): array => []);
    Functions\when('add_filter')->justReturn(true);
    Functions\when('remove_filter')->justReturn(true);
    Functions\when('acf_reset_validation_errors')->justReturn(null);
    Functions\when('acf_validate_values')->justReturn(true);
    Functions\when('acf_get_validation_errors')->justReturn(false);
    Functions\when('wp_slash')->alias(static fn (array $a): array => $a);
    Functions\when('wp_insert_post')->justReturn(41);
    Functions\when('is_wp_error')->justReturn(false);
    Functions\when('get_post')->justReturn(new WP_Post(['ID' => 41]));
    Functions\when('acf_save_post')->alias(static function (): never {
        throw new RuntimeException('chain failed');
    });
    $thrown = null;

    try {
        (new Acf_Writer(new Reference_Resolver))->write(['post_type' => 'provider']);
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }
    $post_after = $GLOBALS['post'];
    $after = $_POST;
    $_POST = [];

    expect($thrown)->toBe('chain failed')->and($after)->toBe(['sentinel' => 'x'])->and($post_after)->toBe('outer-post');
});

it('calls the after-save callback with the new id, only when it is callable', function (): void {
    $seen = [];
    $callable = static function (int $id) use (&$seen): void {
        $seen[] = $id;
    };

    wrun(['post' => [], 'after_save' => $callable]);
    wrun(['post' => [], 'after_save' => 'no_such_function_anywhere']);
    wrun(['post' => [], 'after_save' => null]);
    wrun(['post' => [], 'after_save' => '']);

    expect($seen)->toBe([41]);
});

it('returns the saved record, with scalar values the chain derived and not those that were written', function (): void {
    $r = wrun(
        ['fields' => ['written' => 'w']],
        [
            'defs' => wdefs(wf('written'), wf('derived', 'text'), wf('area', 'textarea'), wf('pick', 'select'), wf('cat', 'taxonomy'), wf('num', 'number'), wf('img', 'image'), wf('blank', 'text'), wf('arr', 'text')),
            'existing' => ['field_derived' => 'd', 'field_area' => 'a', 'field_pick' => 'p', 'field_cat' => 7, 'field_num' => 3, 'field_img' => 'i', 'field_blank' => '', 'field_arr' => ['x']],
        ]
    );

    expect($r['result'])->toBe([
        'post_id' => 41,
        'post_type' => 'provider',
        'status' => 'draft',
        'title' => 'T',
        'slug' => 't',
        'excerpt' => 'E',
        'parent' => 3,
        'edit_url' => 'edit-41-raw',
        'preview_url' => 'preview-41',
        'permalink' => 'permalink-41',
        'derived' => ['derived' => 'd', 'area' => 'a', 'pick' => 'p', 'cat' => 7, 'num' => 3],
        'warnings' => [],
    ])
        ->and(array_column($r['get_field'], 0))->not->toContain('field_written');
});

it('returns an error when the saved post cannot be read back', function (): void {
    $r = wrun(['post' => []], ['post' => null]);

    expect($r['result']->get_error_code())->toBe('uamswp_no_post')
        ->and($r['result']->get_error_message())->toBe('Post 41 could not be read back after saving.')
        ->and($r['result']->get_error_data())->toBe(['post_id' => 41]);
});

/* -- name to key conversion, by type --------------------------------------------------------- */

/**
 * Writes one field of the given definition and returns what ACF was sent, or the errors.
 *
 * @param  array<string, mixed>  $def
 * @param  array<string, callable>  $resolver
 * @return array<string, mixed>
 */
function wconv(array $def, mixed $value, array $resolver = []): array
{
    $r = wrun(['fields' => ['f' => $value]], ['defs' => wdefs($def), 'resolver' => $resolver]);
    $r['sent'] = $r['save_chain'][0][1]['field_f'] ?? null;
    $r['errors'] = $r['result'] instanceof WP_Error ? $r['result']->get_error_data()['errors'] : [];

    return $r;
}

it('converts a group by its sub-fields, naming a path in each error', function (): void {
    $subs = [wf('a'), wf('t', 'tab'), wf('flag', 'true_false')];
    $ok = wconv(wf('f', 'group', ['sub_fields' => $subs]), ['a' => 'x', 'flag' => 'true']);
    $bad = wconv(wf('f', 'group', ['sub_fields' => $subs]), ['zz' => 'x', 't' => 'y']);

    expect($ok['sent'])->toBe(['field_a' => 'x', 'field_flag' => '1'])
        ->and($bad['errors'])->toBe([
            ['field' => 'f.zz', 'message' => 'Unknown sub-field.'],
            ['field' => 'f.t', 'message' => 'Unknown sub-field.'],
        ]);
});

it('converts a clone like a group, and a group with no sub-fields to an empty list', function (): void {
    $clone = wconv(wf('f', 'clone', ['sub_fields' => [wf('a')]]), ['a' => 'x']);
    $empty = wconv(wf('f', 'group'), []);

    expect($clone['sent'])->toBe(['field_a' => 'x'])->and($empty['sent'])->toBe([]);
});

it('converts a repeater row by row, in order, with a path per row', function (): void {
    $def = wf('f', 'repeater', ['sub_fields' => [wf('a')]]);
    $ok = wconv($def, [5 => ['a' => 'x'], 9 => ['a' => 'y']]);
    $bad = wconv($def, [['a' => 'x'], 'not a row', ['a' => 'z']]);
    $unknown = wconv($def, [['zz' => 'x']]);

    expect($ok['sent'])->toBe(['row-0' => ['field_a' => 'x'], 'row-1' => ['field_a' => 'y']])
        ->and($bad['errors'])->toBe([['field' => 'f[1]', 'message' => 'Each row must be an object.']])
        ->and($unknown['errors'])->toBe([['field' => 'f[0].zz', 'message' => 'Unknown sub-field.']]);
});

it('converts an empty repeater to no rows', function (): void {
    $r = wconv(wf('f', 'repeater'), []);

    expect($r['sent'])->toBe([]);
});

it('refuses flexible content', function (): void {
    $r = wconv(wf('f', 'flexible_content'), []);

    expect($r['errors'])->toBe([['field' => 'f', 'message' => 'Flexible content is not supported by the writer in this version.']]);
});

it('resolves taxonomy terms, one for a single field and a list for a multiple one', function (): void {
    $term = static fn (string $tax, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No term.', [['id' => 1]]) : (is_int($ref) ? $ref : 77);
    $single = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building']), 'Main', ['term' => $term]);
    $select = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'select']), 'Main', ['term' => $term]);
    $multi = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'multi_select']), ['A', 5, '', null, false], ['term' => $term]);
    $check = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'checkbox']), 'A', ['term' => $term]);
    $none = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building']), '', ['term' => $term]);
    $none_multi = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'multi_select']), [], ['term' => $term]);
    $bad = wconv(wf('f', 'taxonomy', ['taxonomy' => 'building']), 'gone', ['term' => $term]);

    expect($single['sent'])->toBe('77')
        ->and($select['sent'])->toBe('77')
        ->and($multi['sent'])->toBe(['77', '5'])
        ->and($check['sent'])->toBe(['77'])
        ->and($none['sent'])->toBe('')
        ->and($none_multi['sent'])->toBe([])
        ->and($bad['errors'])->toBe([['field' => 'f', 'message' => 'No term.', 'candidates' => [['id' => 1]]]])
        ->and($single['resolved'])->toBe([['term', 'building', 'Main']]);
});

it('skips a zero or the string zero among taxonomy values, which are references', function (): void {
    $r = wconv(wf('f', 'taxonomy', ['taxonomy' => 't', 'field_type' => 'multi_select']), [0, '0'], ['term' => static fn (): int => 9]);

    expect($r['sent'])->toBe(['9', '9']);
});

it('resolves posts for an object or relationship field, among the field post types', function (): void {
    $post = static fn (array $types, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No post.', [['id' => 2]]) : 88;
    $single = wconv(wf('f', 'post_object', ['post_type' => ['provider']]), 'Dr', ['post' => $post]);
    $multiple = wconv(wf('f', 'post_object', ['post_type' => ['provider', 'location'], 'multiple' => 1]), ['A', '', 'B'], ['post' => $post]);
    $rel = wconv(wf('f', 'relationship', ['post_type' => ['provider']]), 'A', ['post' => $post]);
    $any = wconv(wf('f', 'post_object'), 'A', ['post' => $post]);
    $none = wconv(wf('f', 'post_object', ['post_type' => ['provider']]), null, ['post' => $post]);
    $none_rel = wconv(wf('f', 'relationship'), [], ['post' => $post]);
    $bad = wconv(wf('f', 'relationship', ['post_type' => ['provider']]), ['gone'], ['post' => $post]);

    expect($single['sent'])->toBe('88')
        ->and($multiple['sent'])->toBe(['88', '88'])
        ->and($rel['sent'])->toBe(['88'])
        ->and($any['sent'])->toBe('88')
        ->and($none['sent'])->toBe('')
        ->and($none_rel['sent'])->toBe([])
        ->and($bad['errors'])->toBe([['field' => 'f', 'message' => 'No post.', 'candidates' => [['id' => 2]]]])
        ->and($single['resolved'])->toBe([['post', ['provider'], 'Dr']])
        ->and($multiple['resolved'][0])->toBe(['post', ['provider', 'location'], 'A'])
        ->and($any['resolved'])->toBe([['post', [], 'A']]);
});

it('resolves an image or file to an attachment id, and sends an empty one as empty', function (): void {
    $attach = static fn (mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No image.') : 61;
    $image = wconv(wf('f', 'image'), 'a.png', ['attachment' => $attach]);
    $file = wconv(wf('f', 'file'), 'a.pdf', ['attachment' => $attach]);
    $empty = wconv(wf('f', 'image'), '', ['attachment' => $attach]);
    $null = wconv(wf('f', 'file'), null, ['attachment' => $attach]);
    $zero = wconv(wf('f', 'image'), 0, ['attachment' => $attach]);
    $bad = wconv(wf('f', 'image'), 'gone', ['attachment' => $attach]);

    expect($image['sent'])->toBe('61')->and($file['sent'])->toBe('61')
        ->and($empty['sent'])->toBe('')->and($null['sent'])->toBe('')
        ->and($zero['sent'])->toBe('61')
        ->and($bad['errors'])->toBe([['field' => 'f', 'message' => 'No image.']])
        ->and($empty['resolved'])->toBe([]);
});

it('resolves each image of a gallery, and a single value as a one-image list', function (): void {
    $attach = static fn (mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No image.') : ($ref === 'a' ? 61 : 62);
    $many = wconv(wf('f', 'gallery'), ['a', 'b'], ['attachment' => $attach]);
    $one = wconv(wf('f', 'gallery'), 'a', ['attachment' => $attach]);
    $none = wconv(wf('f', 'gallery'), [], ['attachment' => $attach]);
    $bad = wconv(wf('f', 'gallery'), ['a', 'gone', 'b'], ['attachment' => $attach]);

    expect($many['sent'])->toBe(['61', '62'])->and($one['sent'])->toBe(['61'])->and($none['sent'])->toBe([])
        ->and($bad['errors'])->toBe([['field' => 'f', 'message' => 'No image.']])
        ->and(count($bad['resolved']))->toBe(2);
});

it('resolves a user to an id', function (): void {
    $user = static fn (mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No user.') : 12;
    $ok = wconv(wf('f', 'user'), 'jo', ['user' => $user]);
    $bad = wconv(wf('f', 'user'), 'gone', ['user' => $user]);

    expect($ok['sent'])->toBe('12')->and($bad['errors'])->toBe([['field' => 'f', 'message' => 'No user.']]);
});

it('converts a true or false field to one or zero', function (): void {
    $on = [true, 'true', 1, '1', 'yes', 'on'];
    $off = [false, 'false', 0, '0', 'no', 'off', '', 'nonsense'];

    foreach ($on as $v) {
        expect(wconv(wf('f', 'true_false'), $v)['sent'])->toBe('1');
    }

    foreach ($off as $v) {
        expect(wconv(wf('f', 'true_false'), $v)['sent'])->toBe('0');
    }
});

it('converts a link from a url string or an array, with the url cleaned', function (): void {
    $str = wconv(wf('f', 'link'), 'https://x.test');
    $arr = wconv(wf('f', 'link'), ['title' => 'T', 'url' => 'https://y.test', 'target' => '_blank', 'extra' => 'dropped']);
    $partial = wconv(wf('f', 'link'), ['title' => 'T']);

    expect($str['sent'])->toBe(['title' => '', 'url' => 'U(https://x.test)', 'target' => ''])
        ->and($arr['sent'])->toBe(['title' => 'T', 'url' => 'U(https://y.test)', 'target' => '_blank'])
        ->and($partial['sent'])->toBe(['title' => 'T', 'url' => 'U()', 'target' => '']);
});

it('keeps only the checked values of a checkbox, or an empty string when none', function (): void {
    $some = wconv(wf('f', 'checkbox'), ['a', '', 'b', 3]);
    $one = wconv(wf('f', 'checkbox'), 'a');
    $none = wconv(wf('f', 'checkbox'), ['', '']);
    $empty = wconv(wf('f', 'checkbox'), []);

    expect($some['sent'])->toBe(['a', 'b', '3'])->and($one['sent'])->toBe(['a'])
        ->and($none['sent'])->toBe('')->and($empty['sent'])->toBe('');
});

it('converts a select to a string, or to a list of strings when it allows several', function (): void {
    $single = wconv(wf('f', 'select'), 5);
    $text = wconv(wf('f', 'select'), 'a');
    $flag = wconv(wf('f', 'select'), true);
    $array = wconv(wf('f', 'select'), ['a']);
    $null = wconv(wf('f', 'select'), null);
    $multi = wconv(wf('f', 'select', ['multiple' => 1]), ['a', 2]);
    $multi_one = wconv(wf('f', 'select', ['multiple' => 1]), 'a');

    expect($single['sent'])->toBe('5')->and($text['sent'])->toBe('a')->and($flag['sent'])->toBe('1')
        ->and($array['sent'])->toBe('')->and($null['sent'])->toBe('')
        ->and($multi['sent'])->toBe(['a', '2'])->and($multi_one['sent'])->toBe(['a']);
});

it('keeps a map as it is, and turns an address string into one', function (): void {
    $arr = wconv(wf('f', 'google_map'), ['address' => 'A', 'lat' => 1]);
    $str = wconv(wf('f', 'google_map'), '1 Main St');

    expect($arr['sent'])->toBe(['address' => 'A', 'lat' => 1])->and($str['sent'])->toBe(['address' => '1 Main St']);
});

it('filters rich text as post content', function (): void {
    $r = wconv(wf('f', 'wysiwyg'), '<b>x</b>');

    expect($r['sent'])->toBe('H(<b>x</b>)');
});

it('passes an array through and turns any other value into text, for the remaining types', function (): void {
    $arr = wconv(wf('f', 'text'), ['a' => 1]);
    $num = wconv(wf('f', 'number'), 12);
    $text = wconv(wf('f', 'text'), 'abc');

    expect($arr['sent'])->toBe(['a' => 1])->and($num['sent'])->toBe('12')->and($text['sent'])->toBe('abc');
});

/* -- the custom-table read guard --------------------------------------------------------------- */

/** Puts a hook with the given callbacks where WordPress keeps filters. */
function wfilters(array $callbacks): void
{
    $GLOBALS['wp_filter'] = ['acf/pre_load_value' => (object) ['callbacks' => $callbacks]];
}

it('adds no read guard when no filter is on the ACF load hook', function (): void {
    $none = wrun(['post' => []]);
    wfilters([]);
    $empty = wrun(['post' => []]);

    expect($none['added'])->toBe([])->and($none['removed'])->toBe([])
        ->and($empty['added'])->toBe([])->and($empty['removed'])->toBe([]);
});

it('adds no read guard when no callback belongs to ACF Custom Database Tables', function (): void {
    wfilters([
        10 => [['function' => 'strtoupper'], ['function' => [new stdClass, 'reset']], ['function' => [new class
        {
            public function reset(): void {}
        }, 'reset']]],
        20 => [['function' => [new ACFCustomDatabaseTablesNoReset, 'other']]],
    ]);

    $r = wrun(['post' => []]);

    expect($r['added'])->toBe([]);
});

it('adds a guard at priority nine before the write, and removes it after, naming the same function', function (): void {
    $intercept = new ACFCustomDatabaseTablesIntercept;
    wfilters([10 => [['function' => 'strtoupper'], ['function' => [$intercept, 'reset']]]]);

    $r = wrun(['post' => []]);

    expect(count($r['added']))->toBe(1)
        ->and(array_slice($r['added'][0], 0, 1))->toBe([['acf/pre_load_value']][0])
        ->and($r['added'][0][2])->toBe(9)->and($r['added'][0][3])->toBe(3)
        ->and($r['removed'])->toBe([['acf/pre_load_value', $r['added'][0][1], 9]]);
});

it('removes the read guard even when the write throws', function (): void {
    wfilters([10 => [['function' => [new ACFCustomDatabaseTablesIntercept, 'reset']]]]);
    $added = [];
    $removed = [];
    Functions\when('add_filter')->alias(static function (string $h, callable $fn) use (&$added): bool {
        $added[] = $fn;

        return true;
    });
    Functions\when('remove_filter')->alias(static function (string $h, callable $fn, int $p) use (&$removed): bool {
        $removed[] = [$h, $fn, $p];

        return true;
    });
    Functions\when('post_type_exists')->alias(static function (): never {
        throw new RuntimeException('boom');
    });
    $thrown = null;

    try {
        (new Acf_Writer(new Reference_Resolver))->write(['post_type' => 'provider']);
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toBe('boom')->and($removed)->toBe([['acf/pre_load_value', $added[0], 9]]);
});

it('resets the intercept before a top-level field read, and only then', function (): void {
    $intercept = new ACFCustomDatabaseTablesIntercept;
    wfilters([10 => [['function' => [$intercept, 'reset']]]]);
    $r = wrun(['post' => []]);
    $guard = $r['added'][0][1];

    $top = $guard('v', 5, ['parent' => 'group_abc']);
    $sub = $guard('v', 5, ['parent' => 'field_abc']);
    $none = $guard('v', 5, []);
    $loose = $guard('v', 5, 'not an array');
    $default = $guard('v');

    expect($top)->toBe('v')->and($sub)->toBe('v')->and($none)->toBe('v')->and($loose)->toBe('v')->and($default)->toBe('v')
        ->and($intercept->resets)->toBe(1);
});

it('reads the hook callbacks from every priority', function (): void {
    $intercept = new ACFCustomDatabaseTablesIntercept;
    wfilters([5 => [['function' => 'strtoupper']], 20 => [['function' => [$intercept, 'reset']]]]);

    $r = wrun(['post' => []]);

    expect(count($r['added']))->toBe(1);
});

it('skips callbacks that are not an intercept method pair, whatever they are', function (): void {
    wfilters([10 => [['function' => static fn (): null => null], ['function' => [ACFCustomDatabaseTablesIntercept::class, 'reset']]]]);

    $r = wrun(['post' => []]);

    expect($r['added'])->toBe([])->and($r['result'])->not->toBeInstanceOf(WP_Error::class);
});

it('takes a single value for the post, fields, reject and always-post lists as a list of one', function (): void {
    $reject = wrun(['fields' => ['bad' => 'x'], 'reject' => 'bad'], ['defs' => wdefs(wf('bad'))]);
    $fields = wrun(['fields' => 'stray', 'post' => []], ['defs' => wdefs(wf('a'))]);
    $always = wrun(['post' => [], 'always_post' => 'a'], ['defs' => wdefs(wf('a'))]);

    expect($reject['result'])->toBeInstanceOf(WP_Error::class)
        ->and($reject['result']->get_error_data()['errors'][0]['field'])->toBe('bad')
        ->and($fields['result'])->toBeInstanceOf(WP_Error::class)
        ->and($fields['result']->get_error_data()['errors'][0]['field'])->toBe(0)
        ->and($always['save_chain'][0][1])->toBe(['field_a' => '']);
});

it('checks the image fields that follow a field that is not an image', function (): void {
    $r = wrun(
        ['post' => [], 'fields' => ['txt' => 'x', 'gal' => ['one'], 'pic' => 'two']],
        [
            'defs' => wdefs(wf('txt'), wf('gal', 'gallery'), wf('pic', 'image')),
            'resolver' => ['attachment' => fn (mixed $ref): int => $ref === 'one' ? 11 : 12],
            'problems' => ['11' => 'too small', '12' => 'too wide'],
        ]
    );

    expect($r['image'])->toBe([['gal', '11'], ['pic', '12']])
        ->and(array_column($r['result']->get_error_data()['errors'], 'message'))->toBe(['too small', 'too wide']);
});

it('reads a single post type of a relationship field as a list of one', function (): void {
    $r = wconv(wf('f', 'relationship', ['post_type' => 'location']), [3], ['post' => fn (array $types, mixed $ref): int => 77]);

    expect($r['resolved'])->toBe([['post', ['location'], 3]])->and($r['sent'])->toBe(['77']);
});

it('skips every empty item of a relationship, and a false one among them', function (): void {
    $r = wconv(wf('f', 'relationship', ['post_type' => ['location']]), ['', null, false, 7], ['post' => fn (array $types, mixed $ref): int => 70 + (int) $ref]);

    expect($r['resolved'])->toBe([['post', ['location'], 7]])->and($r['sent'])->toBe(['77']);
});

it('skips an empty taxonomy item and goes on to the next', function (): void {
    $r = wconv(wf('f', 'taxonomy', ['taxonomy' => 'category', 'field_type' => 'checkbox']), ['', 4], ['term' => fn (string $tax, mixed $ref): int => 40 + (int) $ref]);

    expect($r['resolved'])->toBe([['term', 'category', 4]])->and($r['sent'])->toBe(['44']);
});

it('converts a repeater row whose sub-fields are listed once, in key order', function (): void {
    $def = wf('f', 'repeater', ['sub_fields' => [wf('a')]]);

    $r = wconv($def, [5 => ['a' => 'x'], 9 => ['a' => 'y']]);

    expect(array_keys($r['sent']))->toBe(['row-0', 'row-1']);
});

it('stops testing a condition group at the first rule that fails', function (): void {
    $asked = [];
    Functions\when('acf_get_field')->alias(static function (string $key) use (&$asked): array|false {
        $asked[] = $key;

        return false;
    });
    $field = ['conditional_logic' => [[['field' => 'field_a', 'operator' => '==', 'value' => 'x'], ['field' => 'field_b', 'operator' => '==', 'value' => 'y']]]];
    $by_key = ['field_a' => ['key' => 'field_a'], 'field_b' => ['key' => 'field_b']];

    $met = Acf_Writer::conditions_met($field, ['field_a' => 'no'], $by_key);

    expect($met)->toBeFalse()->and($asked)->toBe([]);
    $first_unknown = Acf_Writer::conditions_met(['conditional_logic' => [[['field' => 'gone', 'operator' => '==', 'value' => 'x'], ['field' => 'field_a', 'operator' => '==', 'value' => 'x']]]], ['field_a' => 'no'], $by_key);

    expect($first_unknown)->toBeFalse()->and($asked)->toBe(['gone']);
});

it('treats logic that is not a list of groups as met, and a group that is not a list as one rule', function (): void {
    Functions\when('acf_get_field')->justReturn(false);

    expect(Acf_Writer::conditions_met(['conditional_logic' => 'junk'], [], []))->toBeTrue()
        ->and(Acf_Writer::conditions_met(['conditional_logic' => ['junk']], [], []))->toBeTrue();
});

it('asks ACF about an empty field key for a rule that names no field, and drops the rule when ACF does not know it', function (): void {
    Functions\when('acf_get_field')->alias(static fn (string $key): array|false => $key === '' ? false : ['key' => $key]);

    $met = Acf_Writer::conditions_met(['conditional_logic' => [[['operator' => '!=']]]], [], []);

    expect($met)->toBeTrue();
});
