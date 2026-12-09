<?php

/**
 * People: the ability definitions, the search and reorder callables, and write(), with every
 * WordPress function a Brain Monkey stub and every service redefined. fields() and taxonomies()
 * themselves are covered in PeopleSchemaTest.
 *
 * The definitions are pinned against tests/Unit/fixtures/people-definitions.json, taken with one
 * custom field (nickname) and one slot (uamspeople-categories, "Categories").
 *
 * A function Brain Monkey defines lasts for the process, so the one test that needs
 * uamspeople_save_info() absent runs before the tests that define it. This file's name sorts after
 * PeopleSchemaTest on purpose: that test needs uamspeople_taxonomy_slots() absent, and this one defines it.
 *
 * @see includes/abilities/class-people.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Abilities\People;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';

/**
 * Stubs the custom fields and the slot table the pinned definitions were taken with.
 *
 * @param  array<string, array<string, string>>  $fields
 * @param  array<string, array<string, string>>  $slots
 */
function people_site(array $fields = ['nickname' => ['key' => '_psnick', 'label' => 'Nickname', 'type' => 'text']], array $slots = ['uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Categories']]): void
{
    Functions\when('post_type_exists')->justReturn(true);
    Functions\when('apply_filters')->justReturn($fields);
    Functions\when('uamspeople_taxonomy_slots')->justReturn($slots);
}

/**
 * @param  array<mixed>  $value
 * @return array<mixed>
 */
function people_mark(array $value): array
{
    $out = [];
    foreach ($value as $key => $item) {
        if ($item instanceof Closure) {
            $out[$key] = '__closure__';
        } elseif (is_array($item) && count($item) === 2 && is_string($item[0] ?? null) && is_string($item[1] ?? null) && class_exists($item[0]) && method_exists($item[0], $item[1])) {
            $out[$key] = '__callable__:'.$item[0].'::'.$item[1];
        } elseif (is_array($item)) {
            $out[$key] = people_mark($item);
        } else {
            $out[$key] = $item;
        }
    }

    return $out;
}

it('defines no abilities when the people type is not registered, and asks for it', function (): void {
    $asked = [];
    Functions\when('post_type_exists')->alias(static function (string $t) use (&$asked): bool {
        $asked[] = $t;

        return false;
    });

    expect(People::definitions())->toBe([])->and($asked)->toBe(['uamspeople']);
});

it('defines the people abilities as they were pinned', function (): void {
    people_site();
    $pinned = json_decode((string) file_get_contents(__DIR__.'/fixtures/people-definitions.json'), true);

    expect(people_mark(People::definitions()))->toBe($pinned);
});

it('checks the right capability for each ability', function (): void {
    people_site();
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap, mixed ...$args) use (&$asked): bool {
        $asked[] = [$cap, $args];

        return true;
    });
    $defs = People::definitions();

    $defs['create-person']['permission']();
    $defs['update-person']['permission'](['post_id' => '6']);
    $none = $defs['update-person']['permission'](['post_id' => 0]);
    $absent = $defs['update-person']['permission']([]);
    $defs['reorder-people']['permission']();

    expect($asked)->toBe([['edit_posts', []], ['edit_post', [6]], ['edit_others_posts', []]])
        ->and($none)->toBeFalse()->and($absent)->toBeFalse();
});

it('hands each create and update ability to write() with its post id', function (): void {
    people_site();
    $calls = [];
    Patchwork\redefine([People::class, 'write'], static function (int $id, array $in) use (&$calls): array {
        $calls[] = [$id, $in];

        return ['ok' => true];
    });
    $defs = People::definitions();

    $defs['create-person']['execute'](['name' => 'a']);
    $defs['update-person']['execute'](['post_id' => '8', 'name' => 'b']);

    expect($calls)->toBe([[0, ['name' => 'a']], [8, ['post_id' => '8', 'name' => 'b']]]);
});

it('searches people through Discovery on the people type', function (): void {
    people_site();
    $asked = [];
    Patchwork\redefine([Discovery::class, 'search_content'], static function (array $in) use (&$asked): array {
        $asked[] = $in;

        return ['results' => []];
    });

    $out = People::definitions()['search-people']['execute'](['query' => 'smith', 'post_type' => 'page']);

    expect($out)->toBe(['results' => []])->and($asked)->toBe([['query' => 'smith', 'post_type' => 'uamspeople']]);
});

it('lists each group taxonomy with its label and terms, and the fields', function (): void {
    people_site(slots: [
        'uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Categories'],
        'uamspeople-taxonomy' => ['tax' => 'uamspeople-taxonomy', 'label' => 'Titles'],
    ]);
    $asked = [];
    Patchwork\redefine([Discovery::class, 'list_terms'], static function (array $in) use (&$asked): array {
        $asked[] = $in;

        return $in['taxonomy'] === 'uamspeople-taxonomy' ? [] : ['terms' => [['id' => 1]]];
    });

    $out = People::definitions()['list-people-groups']['execute']();

    expect($out)->toBe([
        'taxonomies' => [
            'uamspeople-categories' => ['label' => 'Categories', 'terms' => [['id' => 1]]],
            'uamspeople-taxonomy' => ['label' => 'Titles', 'terms' => []],
        ],
        'fields' => ['nickname' => ['key' => '_psnick', 'label' => 'Nickname', 'type' => 'text']],
    ])
        ->and($asked)->toBe([
            ['taxonomy' => 'uamspeople-categories', 'limit' => 500],
            ['taxonomy' => 'uamspeople-taxonomy', 'limit' => 500],
        ]);
});

it('stops listing groups at the first taxonomy whose terms cannot be read', function (): void {
    people_site(slots: [
        'uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Categories'],
        'uamspeople-taxonomy' => ['tax' => 'uamspeople-taxonomy', 'label' => 'Titles'],
    ]);
    $error = new WP_Error('uamswp_no_taxonomy', 'Gone.');
    $calls = 0;
    Patchwork\redefine([Discovery::class, 'list_terms'], static function () use (&$calls, $error): WP_Error {
        $calls++;

        return $error;
    });

    $out = People::definitions()['list-people-groups']['execute']();

    expect($out)->toBe($error)->and($calls)->toBe(1);
});

it('reports the order a dry run would set, and sets nothing', function (): void {
    people_site();
    $updates = 0;
    Functions\when('wp_update_post')->alias(static function () use (&$updates): int {
        $updates++;

        return 1;
    });

    $out = People::definitions()['reorder-people']['execute'](['ordered_ids' => [3, 1], 'dry_run' => true]);

    expect($out)->toBe(['dry_run' => true, 'order' => [3, 1]])->and($updates)->toBe(0);
});

it('numbers the people in the order given from zero, and skips an id that is not a person', function (): void {
    people_site();
    $updates = [];
    Functions\when('get_post_type')->alias(static fn (int $id): string => $id === 5 ? 'page' : 'uamspeople');
    Functions\when('wp_update_post')->alias(static function (array $args) use (&$updates): int {
        $updates[] = $args;

        return 1;
    });

    $out = People::definitions()['reorder-people']['execute'](['ordered_ids' => ['3', 5, 1], 'dry_run' => false]);

    expect($out)->toBe(['order' => ['3', 5, 1]])
        ->and($updates)->toBe([['ID' => 3, 'menu_order' => 0], ['ID' => 1, 'menu_order' => 2]]);
});

it('numbers a list given with gaps in its keys from zero', function (): void {
    people_site();
    $updates = [];
    Functions\when('get_post_type')->justReturn('uamspeople');
    Functions\when('wp_update_post')->alias(static function (array $args) use (&$updates): int {
        $updates[] = $args;

        return 1;
    });

    People::definitions()['reorder-people']['execute'](['ordered_ids' => [7 => 3, 9 => 1]]);

    expect($updates)->toBe([['ID' => 3, 'menu_order' => 0], ['ID' => 1, 'menu_order' => 1]]);
});

/**
 * Runs write() with every WordPress function and service it calls stubbed.
 *
 * @param  array<mixed>  $in
 * @param  array<string, mixed>  $o  options: fields, slots, tags, template (stored meta, or null for none), inserted, record
 * @return array<string, mixed>
 */
function people_write(int $post_id, array $in, array $o = []): array
{
    $rec = ['insert' => null, 'update' => null, 'meta' => [], 'terms' => [], 'refs' => [], 'removed' => [], 'added' => [], 'post_during' => null, 'compile' => null];
    $fields = $o['fields'] ?? [
        'nickname' => ['key' => '_psnick', 'label' => 'Nickname', 'type' => 'text'],
        'bio' => ['key' => '_psbio', 'label' => 'Bio', 'type' => 'wysiwyg'],
    ];
    $slots = $o['slots'] ?? ['uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Categories']];
    $stored_template = array_key_exists('template', $o) ? $o['template'] : null;
    people_site($fields, $slots);
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => 'S('.$s.')');
    Functions\when('wp_kses_post')->alias(static fn (string $s): string => 'H('.$s.')');
    Functions\when('wp_slash')->alias(static fn (array $a): array => ['slashed' => $a]);
    Functions\when('remove_action')->alias(static function (string $hook, string $fn) use (&$rec): bool {
        $rec['removed'][] = [$hook, $fn];
        $rec['post_during'] = $_POST;

        return true;
    });
    Functions\when('add_action')->alias(static function (string $hook, string $fn) use (&$rec): bool {
        $rec['added'][] = [$hook, $fn];

        return true;
    });
    Functions\when('metadata_exists')->alias(static fn (string $type, int $id, string $key): bool => $stored_template !== null && $key === '_uamspeople_page_template');
    Functions\when('get_post_meta')->alias(static fn (int $id, string $key, bool $single) => $key === '_uamspeople_page_template' ? ($single ? $stored_template : [$stored_template]) : ($single ? 'meta:'.$key : ['meta:'.$key]));
    Functions\when('wp_update_post')->alias(static function (array $post, bool $wp_error) use (&$rec, $o): int|WP_Error {
        $rec['update'] = [$post, $wp_error];

        return $o['updated'] ?? $post['slashed']['ID'];
    });
    Functions\when('wp_insert_post')->alias(static function (array $post, bool $wp_error) use (&$rec, $o): int|string|WP_Error {
        $rec['insert'] = [$post, $wp_error];

        return $o['inserted'] ?? 41;
    });
    Functions\when('update_post_meta')->alias(static function (int $id, string $key, mixed $value) use (&$rec): bool {
        $rec['meta'][] = [$id, $key, $value];

        return true;
    });
    Functions\when('get_the_title')->alias(static fn (int $id): string => 'Title '.$id);
    Functions\when('wp_set_object_terms')->alias(static function (int $id, array $terms, string $tax) use (&$rec): array {
        $rec['terms'][] = [$id, $terms, $tax];

        return [];
    });
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $tax, mixed $ref) use (&$rec): int|WP_Error {
        $rec['refs'][] = ['term', $tax, $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_term', 'No term.', [['id' => 1]]) : 300 + count($rec['refs']);
    });
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function (mixed $ref) use (&$rec): int|WP_Error {
        $rec['refs'][] = ['attachment', $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_attachment', 'No image.') : ($o['attachment'] ?? 61);
    });
    Patchwork\redefine([Block_Compiler::class, 'compile'], function (array $sections, ?int $id, string $type) use (&$rec, $o): string|WP_Error {
        $rec['compile'] = [$sections, $id, $type];

        return $o['compiled'] ?? '<!-- bio -->';
    });
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): array|WP_Error => $o['record'] ?? ['post_id' => $id]);

    $_POST = ['sentinel' => 'x'];
    $rec['result'] = People::write($post_id, $in);
    $rec['post_after'] = $_POST;
    $_POST = [];

    return $rec;
}

it('reports an unknown field, naming the known ones, and an unknown group', function (): void {
    $r = people_write(0, ['fields' => ['zzz' => 'v'], 'groups' => ['nope' => ['a']]]);

    expect($r['result']->get_error_code())->toBe('uamswp_validation')
        ->and($r['result']->get_error_message())->toBe('Validation failed.')
        ->and($r['result']->get_error_data())->toBe(['errors' => [
            ['field' => 'fields.zzz', 'message' => 'Unknown field. Known: nickname, bio'],
            ['field' => 'groups.nope', 'message' => 'Taxonomy not enabled on this site.'],
        ]])
        ->and($r['insert'])->toBeNull();
});

it('reports a group term that does not resolve, with its candidates, and goes on to the next group', function (): void {
    $r = people_write(0, ['groups' => ['uamspeople-categories' => ['ok', 'gone', 'later']]], ['slots' => [
        'uamspeople-categories' => ['tax' => 'uamspeople-categories', 'label' => 'Categories'],
    ]]);

    expect($r['result']->get_error_data())->toBe(['errors' => [
        ['field' => 'groups.uamspeople-categories', 'message' => 'No term.', 'candidates' => [['id' => 1]]],
    ]])
        ->and($r['refs'])->toBe([['term', 'uamspeople-categories', 'ok'], ['term', 'uamspeople-categories', 'gone']]);
});

it('keeps validating the other groups after one fails', function (): void {
    $r = people_write(0, ['groups' => ['uamspeople-categories' => ['gone'], 'nope' => ['x']]]);

    expect(count($r['result']->get_error_data()['errors']))->toBe(2);
});

it('sanitizes a text field and filters a wysiwyg field as post content, under the field keys', function (): void {
    $r = people_write(0, ['name' => 'N', 'fields' => ['nickname' => 'Nick', 'bio' => '<b>x</b>'], 'dry_run' => true]);

    expect($r['result']['meta'])->toBe(['_psnick' => 'S(Nick)', '_psbio' => 'H(<b>x</b>)']);
});

it('resolves each group term and reports the ids in a dry run', function (): void {
    $r = people_write(0, ['groups' => ['uamspeople-categories' => ['a', 4]], 'dry_run' => true]);

    expect($r['result']['terms'])->toBe(['uamspeople-categories' => [301, 302]])
        ->and($r['refs'])->toBe([['term', 'uamspeople-categories', 'a'], ['term', 'uamspeople-categories', 4]]);
});

it('builds the post from the name, the bio, the menu order and the featured image', function (): void {
    $r = people_write(0, ['name' => 'Jo', 'bio_markdown' => 'Bio', 'menu_order' => '4', 'featured_image' => 'p.png', 'dry_run' => true]);

    expect($r['result'])->toBe([
        'dry_run' => true,
        'post' => [
            'post_type' => 'uamspeople',
            'post_title' => 'S(Jo)',
            'post_content' => '<!-- bio -->',
            'menu_order' => 4,
            'meta_input' => ['_thumbnail_id' => 61],
        ],
        'meta' => [],
        'terms' => [],
    ])
        ->and($r['compile'])->toBe([[['type' => 'prose', 'markdown' => 'Bio']], null, 'uamspeople']);
});

it('compiles the bio for the person being updated', function (): void {
    $r = people_write(9, ['bio_markdown' => 'Bio', 'dry_run' => true]);

    expect($r['compile'][1])->toBe(9);
});

it('puts only what was sent into the post', function (): void {
    $r = people_write(0, ['dry_run' => true]);

    expect($r['result']['post'])->toBe(['post_type' => 'uamspeople']);
});

it('keeps a menu order of zero', function (): void {
    $r = people_write(0, ['menu_order' => 0, 'dry_run' => true]);

    expect($r['result']['post']['menu_order'])->toBe(0);
});

it('returns the compile error and the attachment error', function (): void {
    $bio = people_write(0, ['bio_markdown' => 'x'], ['compiled' => new WP_Error('uamswp_block', 'Bad.')]);
    $img = people_write(0, ['featured_image' => 'gone']);

    expect($bio['result']->get_error_code())->toBe('uamswp_block')
        ->and($img['result']->get_error_code())->toBe('uamswp_no_attachment')
        ->and($bio['insert'])->toBeNull();
});

it('creates a draft with the request emptied while it saves, then restores it', function (): void {
    $r = people_write(0, ['name' => 'Jo']);

    expect($r['insert'])->toBe([['slashed' => ['post_type' => 'uamspeople', 'post_title' => 'S(Jo)', 'post_status' => 'draft']], true])
        ->and($r['update'])->toBeNull()
        ->and($r['post_during'])->toBe([])
        ->and($r['post_after'])->toBe(['sentinel' => 'x'])
        ->and($r['removed'])->toBe([['save_post_uamspeople', 'uamspeople_save_info']]);
});

it('does not reattach the form handler when the plugin does not define it', function (): void {
    expect(function_exists('uamspeople_save_info'))->toBeFalse();

    $r = people_write(0, ['name' => 'Jo']);

    expect($r['added'])->toBe([]);
});

it('updates the person with the id set, and does not set a status', function (): void {
    $r = people_write(9, ['name' => 'Jo']);

    expect($r['update'])->toBe([['slashed' => ['post_type' => 'uamspeople', 'post_title' => 'S(Jo)', 'ID' => 9]], true])
        ->and($r['insert'])->toBeNull();
});

it('reattaches the form handler after the save when the plugin defines it', function (): void {
    Functions\when('uamspeople_save_info')->justReturn(null);

    $r = people_write(0, ['name' => 'Jo']);

    expect($r['added'])->toBe([['save_post_uamspeople', 'uamspeople_save_info']]);
});

it('restores the request and the handler, and the template, even when the save throws', function (): void {
    Functions\when('uamspeople_save_info')->justReturn(null);
    $rec = ['meta' => [], 'added' => []];
    $_POST = ['sentinel' => 'x'];
    people_site();
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => $s);
    Functions\when('wp_slash')->alias(static fn (array $a): array => $a);
    Functions\when('remove_action')->justReturn(true);
    Functions\when('add_action')->alias(static function (string $h, string $f) use (&$rec): bool {
        $rec['added'][] = [$h, $f];

        return true;
    });
    Functions\when('metadata_exists')->justReturn(true);
    Functions\when('get_post_meta')->justReturn('wide');
    Functions\when('update_post_meta')->alias(static function (int $id, string $key, mixed $value) use (&$rec): bool {
        $rec['meta'][] = [$id, $key, $value];

        return true;
    });
    Functions\when('wp_update_post')->alias(static function (): never {
        throw new RuntimeException('save failed');
    });

    $thrown = null;
    try {
        People::write(9, ['name' => 'Jo']);
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }
    $after = $_POST;
    $_POST = [];

    expect($thrown)->toBe('save failed')
        ->and($after)->toBe(['sentinel' => 'x'])
        ->and($rec['added'])->toBe([['save_post_uamspeople', 'uamspeople_save_info']])
        ->and($rec['meta'])->toBe([[9, '_uamspeople_page_template', 'wide']]);
});

it('puts the page template back after an update that had one, and not otherwise', function (): void {
    $with = people_write(9, ['name' => 'Jo'], ['template' => 'wide']);
    $without = people_write(9, ['name' => 'Jo']);
    $created = people_write(0, ['name' => 'Jo'], ['template' => 'wide']);

    expect($with['meta'][0])->toBe([9, '_uamspeople_page_template', 'wide'])
        ->and($without['meta'])->toBe([])
        ->and($created['meta'])->not->toContain([0, '_uamspeople_page_template', 'wide']);
});

it('puts back an empty page template as well as a set one', function (): void {
    $r = people_write(9, ['name' => 'Jo'], ['template' => '']);

    expect($r['meta'][0])->toBe([9, '_uamspeople_page_template', '']);
});

it('returns the save error without writing meta, terms or the record', function (): void {
    $error = new WP_Error('db', 'Failed.');

    $r = people_write(0, ['name' => 'Jo', 'fields' => ['nickname' => 'N'], 'groups' => ['uamspeople-categories' => ['a']]], ['inserted' => $error]);

    expect($r['result'])->toBe($error)->and($r['meta'])->toBe([])->and($r['terms'])->toBe([]);
});

it('writes each field as post meta on the saved person', function (): void {
    $r = people_write(0, ['name' => 'Jo', 'fields' => ['nickname' => 'Nick', 'bio' => 'B']]);

    expect(array_slice($r['meta'], 0, 2))->toBe([[41, '_psnick', 'S(Nick)'], [41, '_psbio', 'H(B)']]);
});

it('sets the sort text from the title on a create, unless a sort field was given, and not on an update', function (): void {
    $plain = people_write(0, ['name' => 'Jo']);
    $given = people_write(0, ['name' => 'Jo', 'fields' => ['sort' => 'Doe, Jo']], ['fields' => ['sort' => ['key' => '_pssorttext', 'label' => 'Sort', 'type' => 'text']]]);
    $update = people_write(9, ['name' => 'Jo']);

    expect($plain['meta'])->toContain([41, '_pssorttext', 'Title 41'])
        ->and($given['meta'])->toBe([[41, '_pssorttext', 'S(Doe, Jo)']])
        ->and($update['meta'])->toBe([]);
});

it('sets the group terms on the saved person', function (): void {
    $r = people_write(0, ['name' => 'Jo', 'groups' => ['uamspeople-categories' => ['a', 'b']]]);

    expect($r['terms'])->toBe([[41, [301, 302], 'uamspeople-categories']]);
});

it('stores the client token, sanitized, only when one was sent', function (): void {
    $with = people_write(0, ['name' => 'Jo', 'client_token' => 'tok']);
    $empty = people_write(0, ['name' => 'Jo', 'client_token' => '']);
    $odd = people_write(0, ['name' => 'Jo', 'client_token' => ['x']]);

    expect($with['meta'])->toContain([41, '_uamswp_mcp_client_token', 'S(tok)'])
        ->and($empty['meta'])->not->toContain([41, '_uamswp_mcp_client_token', 'S()'])
        ->and(array_filter($empty['meta'], static fn (array $m): bool => $m[1] === '_uamswp_mcp_client_token'))->toBe([])
        ->and($odd['meta'])->toContain([41, '_uamswp_mcp_client_token', 'S()']);
});

it('returns the record with each field and the sort key read back from meta', function (): void {
    $r = people_write(0, ['name' => 'Jo'], ['record' => ['post_id' => 41, 'title' => 'Jo']]);

    expect($r['result'])->toBe([
        'post_id' => 41,
        'title' => 'Jo',
        'people' => ['nickname' => 'meta:_psnick', 'bio' => 'meta:_psbio'],
        'sort_key' => 'meta:_ps_lastname',
    ]);
});

it('returns the error when the saved person cannot be read back', function (): void {
    $error = new WP_Error('uamswp_no_post', 'Gone.');

    $r = people_write(0, ['name' => 'Jo'], ['record' => $error]);

    expect($r['result'])->toBe($error);
});

it('takes a single id, field value or group term as a list of one', function (): void {
    people_site();
    $updates = [];
    Functions\when('get_post_type')->justReturn('uamspeople');
    Functions\when('wp_update_post')->alias(static function (array $args) use (&$updates): int {
        $updates[] = $args;

        return 1;
    });

    People::definitions()['reorder-people']['execute'](['ordered_ids' => 3]);
    $fields = people_write(0, ['name' => 'Jo', 'fields' => 'x']);
    $groups = people_write(0, ['name' => 'Jo', 'groups' => 'x']);
    $term = people_write(0, ['name' => 'Jo', 'groups' => ['uamspeople-categories' => 'cat']]);

    expect($updates)->toBe([['ID' => 3, 'menu_order' => 0]])
        ->and($fields['result']->get_error_data()['errors'][0]['field'])->toBe('fields.0')
        ->and($groups['result']->get_error_data()['errors'][0]['field'])->toBe('groups.0')
        ->and($term['terms'])->toBe([[41, [301], 'uamspeople-categories']]);
});

it('reports every unknown field and every unknown group, not only the first of each', function (): void {
    $r = people_write(0, ['name' => 'Jo', 'dry_run' => true, 'fields' => ['bad' => 'x', 'worse' => 'y'], 'groups' => ['bad-group' => ['a'], 'worse-group' => ['b']]]);

    expect(array_column($r['result']->get_error_data()['errors'], 'field'))->toBe(['fields.bad', 'fields.worse', 'groups.bad-group', 'groups.worse-group']);
});

it('reads the featured image and the saved id as numbers', function (): void {
    $dry = people_write(0, ['name' => 'Jo', 'featured_image' => 'p.png', 'dry_run' => true], ['attachment' => '61']);
    $saved = people_write(0, ['name' => 'Jo', 'fields' => ['nickname' => 'n']], ['inserted' => '41']);

    expect($dry['result']['post']['meta_input']['_thumbnail_id'])->toBe(61)
        ->and($saved['meta'][0][0])->toBe(41);
});
