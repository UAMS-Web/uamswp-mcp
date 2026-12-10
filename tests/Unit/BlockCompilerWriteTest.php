<?php

/**
 * Block_Compiler::compile() end to end: the allowed-block lookup, each section type, the ACF block
 * field conversion and checks, the render check, and the Markdown subset. WordPress and ACF are
 * Brain Monkey stubs and stand-in classes; Acf_Schema and Reference_Resolver are redefined, so each
 * test pins what the compiler itself decides.
 *
 * The file name sorts after BlockCompilerWithoutEditorContextTest, which needs WP_Block_Editor_Context
 * absent: the stand-in is required inside each test, never at file level, and a class stays defined for
 * the rest of the process. The one test that needs acf_strlen() absent runs before the one that defines it.
 *
 * @see includes/services/class-block-compiler.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpPostStandIn.php';
require_once __DIR__.'/../Support/WpBlockRegistryStandIn.php';

/**
 * A field definition.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function bf(string $name, string $type = 'text', array $extra = []): array
{
    return array_merge(['key' => 'field_'.$name, 'name' => $name, 'type' => $type], $extra);
}

/**
 * Definitions by name.
 *
 * @param  array<string, mixed>  ...$fields
 * @return array<string, array<string, mixed>>
 */
function bdefs(array ...$fields): array
{
    $out = [];
    foreach ($fields as $f) {
        $out[$f['name']] = $f;
    }

    return $out;
}

/** The definitions the section type's own block needs. */
function bsection_defs(): array
{
    return bdefs(bf('section_heading'), bf('section_hide_heading', 'true_false'), bf('section_background_color'));
}

/**
 * Configures every stub and returns the record that the stubs write to. Options:
 *   blocks (registered ACF block names, default cta and uams-section), defs (short name => definitions),
 *   allowed (what get_allowed_block_types answers), render (callable per rendered block), posts (id => post),
 *   resolver (term|post|attachment => callable), problems (image problem by value), tabs (field key => tab),
 *   allowed_throws (the lookup throws).
 *
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function &bcsetup(array $o = []): array
{
    require_once __DIR__.'/../Support/WpBlockEditorContextStandIn.php';
    $rec = ['contexts' => [], 'added' => [], 'removed' => [], 'rendered' => [], 'serialized' => [], 'fields_for' => [], 'resolved' => [], 'image' => [], 'get_post' => []];
    WP_Block_Type_Registry::$names = array_merge(array_map(static fn (string $n): string => 'acf/'.$n, $o['blocks'] ?? ['cta', 'uams-section']), ['core/paragraph']);
    Functions\when('get_post')->alias(static function (int $id) use (&$rec, $o): ?object {
        $rec['get_post'][] = $id;

        return $o['posts'][$id] ?? null;
    });
    Functions\when('get_allowed_block_types')->alias(static function (object $ctx) use (&$rec, $o): mixed {
        $rec['contexts'][] = $ctx;
        if (! empty($o['allowed_throws'])) {
            throw new RuntimeException('lookup failed');
        }

        return array_key_exists('allowed', $o) ? $o['allowed'] : true;
    });
    Functions\when('add_filter')->alias(static function (string $hook, callable $fn, int $priority, int $n) use (&$rec): bool {
        $rec['added'][] = [$hook, $fn, $priority, $n];

        return true;
    });
    Functions\when('remove_filter')->alias(static function (string $hook, callable $fn, int $priority) use (&$rec): bool {
        $rec['removed'][] = [$hook, $fn, $priority];

        return true;
    });
    Functions\when('serialize_block')->alias(static function (array $b) use (&$rec): string {
        $rec['serialized'][] = $b;

        return 'S:'.$b['blockName'];
    });
    Functions\when('render_block')->alias(static function (array $b) use (&$rec, $o): string {
        $rec['rendered'][] = $b['blockName'];
        if (isset($o['render'])) {
            $o['render']($b);
        }

        return '';
    });
    Functions\when('wp_kses_post')->alias(static fn (string $s): string => 'H('.$s.')');
    Functions\when('esc_html')->alias(static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
    Functions\when('esc_url_raw')->alias(static fn (string $s): string => 'U('.$s.')');
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static function (array $loc) use (&$rec, $o): array {
        $rec['fields_for'][] = $loc;
        $short = substr((string) $loc['block'], 4);

        return $o['defs'][$short] ?? [];
    });
    Patchwork\redefine([Acf_Schema::class, 'enclosing_tab'], static fn (array $field): ?array => $o['tabs'][$field['key']] ?? null);
    Patchwork\redefine([Acf_Schema::class, 'image_size_problem'], static function (array $field, mixed $value) use (&$rec, $o): ?string {
        $rec['image'][] = [$field['name'], $value];

        return $o['problems'][is_scalar($value) ? (string) $value : 'array'] ?? null;
    });
    foreach (['term', 'post', 'attachment'] as $kind) {
        Patchwork\redefine([Reference_Resolver::class, $kind], function (...$a) use (&$rec, $o, $kind): int|WP_Error {
            $rec['resolved'][] = [$kind, ...$a];
            $fn = $o['resolver'][$kind] ?? null;

            return $fn ? $fn(...$a) : 500;
        });
    }

    return $rec;
}

/**
 * Compiles sections with the stubs configured.
 *
 * @param  array<mixed>  $sections
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function bc(array $sections, array $o = [], ?int $post_id = null, string $post_type = 'page', ?string $template = null): array
{
    $rec = &bcsetup($o);
    $rec['result'] = (new Block_Compiler(new Reference_Resolver))->compile($sections, $post_id, $post_type, $template);
    $rec['errors'] = $rec['result'] instanceof WP_Error ? $rec['result']->get_error_data()['errors'] : [];

    return $rec;
}

/**
 * Compiles one cta block with one field, and returns the record, with the flattened data.
 *
 * @param  array<string, mixed>  $def
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function bcfield(array $def, mixed $value, array $o = []): array
{
    $r = bc([['type' => 'cta', 'fields' => ['f' => $value]]], ['defs' => ['cta' => bdefs($def)]] + $o);
    $r['data'] = $r['serialized'][0]['attrs']['data'] ?? null;

    return $r;
}

/* -- acf_block_names --------------------------------------------------------------------------- */

it('lists the ACF block names without the prefix, sorted, leaving other blocks out', function (): void {
    WP_Block_Type_Registry::$names = ['core/paragraph', 'acf/zeta', 'acf/alpha', 'other/acf/x', 'acf/mid'];

    expect(Block_Compiler::acf_block_names())->toBe(['alpha', 'mid', 'zeta']);
});

it('lists no names when no ACF block is registered', function (): void {
    WP_Block_Type_Registry::$names = ['core/paragraph'];

    expect(Block_Compiler::acf_block_names())->toBe([]);
});

/* -- character limit, with acf_strlen() absent ----------------------------------------------------- */

it('counts characters with mb_strlen when ACF has no acf_strlen', function (): void {
    expect(function_exists('acf_strlen'))->toBeFalse();

    $over = bcfield(bf('f', 'text', ['maxlength' => 2]), 'ééé');
    $at = bcfield(bf('f', 'text', ['maxlength' => 3]), 'ééé');

    expect($over['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '3 characters; the limit is 2.']])
        ->and($at['errors'])->toBe([]);
});

/* -- compile ----------------------------------------------------------------------------------- */

it('compiles no sections to an empty string', function (): void {
    $r = bc([]);

    expect($r['result'])->toBe('');
});

it('joins the blocks with a blank line, in section order', function (): void {
    $r = bc([['type' => 'prose', 'markdown' => 'One'], ['type' => 'cta', 'fields' => []], ['type' => 'html', 'html' => 'x']], ['defs' => ['cta' => bdefs(bf('f'))]]);

    expect($r['result'])->toBe("S:core/paragraph\n\nS:acf/cta\n\nS:core/html");
});

it('numbers sections from zero whatever their keys, and keeps every error', function (): void {
    $r = bc(['a' => ['type' => ''], 'b' => 'not a section', 5 => ['type' => 'zzz']]);

    expect($r['result']->get_error_code())->toBe('uamswp_compile')
        ->and($r['result']->get_error_message())->toBe('Section spec has errors.')
        ->and(array_column($r['errors'], 'field'))->toBe(['sections[0]', 'sections[1]', 'sections[2]']);
});

it('asks for the allowed blocks of the post type and template it is given', function (): void {
    $r = bc([], [], null, 'location', 'tpl.php');

    expect(count($r['contexts']))->toBe(1)
        ->and($r['contexts'][0]->args['post']->post_type)->toBe('location');
});

it('does not render when a section had an error, and renders only ACF blocks otherwise', function (): void {
    $bad = bc([['type' => 'prose', 'markdown' => 'x'], ['type' => 'cta', 'fields' => ['zz' => 1]]], ['defs' => ['cta' => bdefs(bf('f'))]]);
    $good = bc([['type' => 'prose', 'markdown' => 'x'], ['type' => 'html', 'html' => 'y'], ['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f'))]]);

    expect($bad['rendered'])->toBe([])->and($good['rendered'])->toBe(['acf/cta']);
});

it('names the section of a block that would break the page, with the file and line of the throw', function (): void {
    $e = new RuntimeException('Undefined array key');
    $line = $e->getLine();

    $r = bc(
        [['type' => 'prose', 'markdown' => "# Title\n\nPara"], ['type' => 'cta', 'fields' => []]],
        ['defs' => ['cta' => bdefs(bf('f'))], 'render' => static function () use ($e): never {
            throw $e;
        }]
    );

    expect($r['errors'])->toBe([[
        'field' => 'sections[1]',
        'message' => 'This block would break the page when shown: Undefined array key (BlockCompilerWriteTest.php:'.$line.'). A field group or row the block template expects is probably missing; send it, with empty values if need be.',
    ]]);
});

it('closes every output buffer a template leaves open, whether it throws or not', function (): void {
    $before = ob_get_level();
    $thrown = bc(['x' => ['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f'))], 'render' => static function (): never {
        ob_start();
        ob_start();
        throw new RuntimeException('leaky');
    }]);
    $thrown_level = ob_get_level();
    $quiet = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f'))], 'render' => static function (): void {
        ob_start();
        echo 'output';
    }]);

    expect($thrown['errors'])->toHaveCount(1)->and($thrown_level)->toBe($before)->and(ob_get_level())->toBe($before)
        ->and($quiet['result'])->toBe('S:acf/cta');
});

/* -- allowed_blocks ---------------------------------------------------------------------------- */

/**
 * Calls allowed_blocks() with the stubs configured.
 *
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function bcallowed(?int $post_id, string $post_type = 'page', ?string $template = null, array $o = []): array
{
    $rec = &bcsetup($o);
    $rec['result'] = (new Block_Compiler(new Reference_Resolver))->allowed_blocks($post_id, $post_type, $template);

    return $rec;
}

it('emulates a new post for the filter to inspect, with a stand-in id only when a template must be answered', function (): void {
    $none = bcallowed(null, 'location');
    $zero = bcallowed(0, 'location', '');
    $with = bcallowed(null, 'location', 'tpl.php');

    $post = $none['contexts'][0]->args['post'];

    expect($post)->toBeInstanceOf(WP_Post::class)
        ->and($post->ID)->toBe(0)->and($post->post_type)->toBe('location')->and($post->post_status)->toBe('draft')->and($post->filter)->toBe('raw')
        ->and($none['get_post'])->toBe([])->and($zero['get_post'])->toBe([])
        ->and($zero['contexts'][0]->args['post']->ID)->toBe(0)
        ->and($with['contexts'][0]->args['post']->ID)->toBe(PHP_INT_MAX)
        ->and($none['added'])->toBe([])->and($zero['added'])->toBe([]);
});

it('uses the saved post when there is one, and the stand-in when the lookup finds none', function (): void {
    $saved = new WP_Post(['ID' => '7', 'post_type' => 'page']);
    $found = bcallowed(7, 'location', null, ['posts' => [7 => $saved]]);
    $missing = bcallowed(8, 'location', null, ['posts' => []]);

    expect($found['contexts'][0]->args['post'])->toBe($saved)->and($found['get_post'])->toBe([7])
        ->and($missing['contexts'][0]->args['post']->post_type)->toBe('location')->and($missing['get_post'])->toBe([8]);
});

it('answers the template read of the post while the whitelist is computed, then removes the answer', function (): void {
    $saved = new WP_Post(['ID' => '7']);
    $r = bcallowed(7, 'page', 'tpl.php', ['posts' => [7 => $saved]]);
    $new = bcallowed(null, 'page', 'tpl.php');

    $fn = $r['added'][0][1];
    $new_fn = $new['added'][0][1];

    expect(count($r['added']))->toBe(1)
        ->and($r['added'][0][0])->toBe('get_post_metadata')->and($r['added'][0][2])->toBe(10)->and($r['added'][0][3])->toBe(3)
        ->and($fn('orig', 7, '_wp_page_template'))->toBe(['tpl.php'])
        ->and($fn('orig', '7', '_wp_page_template'))->toBe(['tpl.php'])
        ->and($fn('orig', 8, '_wp_page_template'))->toBe('orig')
        ->and($fn('orig', 7, 'other_key'))->toBe('orig')
        ->and($new_fn('orig', PHP_INT_MAX, '_wp_page_template'))->toBe(['tpl.php'])
        ->and($new_fn('orig', 0, '_wp_page_template'))->toBe('orig')
        ->and($r['removed'])->toBe([['get_post_metadata', $fn, 10]]);
});

it('removes the template answer even when the lookup throws', function (): void {
    $rec = &bcsetup(['allowed_throws' => true]);
    $thrown = null;

    try {
        (new Block_Compiler(new Reference_Resolver))->allowed_blocks(null, 'page', 'tpl.php');
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toBe('lookup failed')->and(count($rec['removed']))->toBe(1)->and($rec['removed'][0][0])->toBe('get_post_metadata');
});

it('reports every block allowed, none allowed, or the list of allowed names', function (): void {
    $any = bcallowed(null, 'page', null, ['allowed' => true]);
    $none = bcallowed(null, 'page', null, ['allowed' => false]);
    $list = bcallowed(null, 'page', null, ['allowed' => [3 => 'core/paragraph', 9 => 'acf/cta']]);
    $odd = bcallowed(null, 'page', null, ['allowed' => null]);

    expect($any['result'])->toBeTrue()->and($none['result'])->toBe([])
        ->and($list['result'])->toBe(['core/paragraph', 'acf/cta'])->and($odd['result'])->toBeTrue();
});

/* -- sections ---------------------------------------------------------------------------------- */

it('accepts "kind" for "type", and still refuses a section with neither', function (): void {
    $kind = bc([['kind' => 'prose', 'markdown' => 'Hi']]);
    $both = bc([['type' => 'prose', 'kind' => 'html', 'markdown' => 'Hi']]);
    $neither = bc([['markdown' => 'Hi']]);

    expect($kind['serialized'][0]['blockName'])->toBe('core/paragraph')
        ->and($both['serialized'][0]['blockName'])->toBe('core/paragraph')
        ->and($neither['errors'])->toBe([['field' => 'sections[0]', 'message' => 'Each section needs a "type": prose, html, section, or a block name such as cta.']]);
});

it('refuses a section that is not an array', function (): void {
    $r = bc(['prose', 5, null]);

    expect(array_column($r['errors'], 'field'))->toBe(['sections[0]', 'sections[1]', 'sections[2]']);
});

it('compiles an html section as a core/html block with the markup filtered', function (): void {
    $r = bc([['type' => 'html', 'html' => '<b>x</b>']]);
    $empty = bc([['type' => 'html']]);

    expect($r['serialized'][0])->toBe(['blockName' => 'core/html', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => 'H(<b>x</b>)', 'innerContent' => ['H(<b>x</b>)']])
        ->and($empty['serialized'][0]['innerHTML'])->toBe('H()');
});

it('refuses an html section where core/html is not allowed, naming the section', function (): void {
    $r = bc([['type' => 'prose', 'markdown' => 'x'], ['type' => 'html', 'html' => 'y']], ['allowed' => ['core/paragraph']]);

    expect($r['errors'])->toBe([['field' => 'sections[1]', 'message' => 'Block core/html is not allowed on this template. Allowed: core/paragraph']]);
});

it('says when no block is allowed at all', function (): void {
    $r = bc([['type' => 'html', 'html' => 'y']], ['allowed' => false]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'Block core/html is not allowed: no blocks are allowed on this template.']]);
});

it('compiles a section as an acf/uams-section block holding its inner blocks', function (): void {
    $r = bc(
        [['type' => 'section', 'heading' => 'Head', 'hide_heading' => true, 'background_color' => 'bg-blue', 'sections' => [
            ['type' => 'prose', 'markdown' => 'One'],
            ['type' => 'html', 'html' => 'two'],
        ]]],
        ['defs' => ['uams-section' => bsection_defs()]]
    );

    $block = $r['serialized'][0];

    expect($block['blockName'])->toBe('acf/uams-section')
        ->and($block['attrs'])->toBe([
            'name' => 'acf/uams-section',
            'data' => [
                'section_heading' => 'Head',
                '_section_heading' => 'field_section_heading',
                'section_hide_heading' => '1',
                '_section_hide_heading' => 'field_section_hide_heading',
                'section_background_color' => 'bg-blue',
                '_section_background_color' => 'field_section_background_color',
            ],
            'align' => 'full',
            'mode' => 'preview',
        ])
        ->and(array_column($block['innerBlocks'], 'blockName'))->toBe(['core/paragraph', 'core/html'])
        ->and($block['innerContent'])->toBe([null, null])
        ->and($block['innerHTML'])->toBe('');
});

it('gives a section its defaults when it carries none', function (): void {
    $r = bc([['type' => 'section']], ['defs' => ['uams-section' => bsection_defs()]]);

    $data = $r['serialized'][0]['attrs']['data'];

    expect($data['section_heading'])->toBe('')->and($data['section_hide_heading'])->toBe('0')->and($data['section_background_color'])->toBe('bg-auto')
        ->and($r['serialized'][0]['innerBlocks'])->toBe([])->and($r['serialized'][0]['innerContent'])->toBe([]);
});

it('numbers the sections nested in a section by position, skipping the ones that fail', function (): void {
    $r = bc(
        [['type' => 'section', 'sections' => [5 => ['type' => 'prose', 'markdown' => 'a'], 9 => ['type' => ''], 12 => ['type' => 'html', 'html' => 'b']]]],
        ['defs' => ['uams-section' => bsection_defs()]]
    );

    expect($r['errors'])->toBe([['field' => 'sections[0].sections[1]', 'message' => 'Each section needs a "type": prose, html, section, or a block name such as cta.']]);
});

it('keeps the inner blocks of a section whose child failed out of the result', function (): void {
    $r = bc(
        [['type' => 'section', 'sections' => [['type' => ''], ['type' => 'prose', 'markdown' => 'a']]]],
        ['defs' => ['uams-section' => bsection_defs()]]
    );

    expect(count($r['errors']))->toBe(1);
});

it('refuses a section when the uams-section block is not registered', function (): void {
    $r = bc([['type' => 'section']], ['blocks' => ['cta']]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'Unknown block type "uams-section". Registered ACF blocks: cta']]);
});

it('lists the registered ACF blocks, sorted, when a block type is unknown', function (): void {
    $r = bc([['type' => 'nope']], ['blocks' => ['zeta', 'alpha']]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'Unknown block type "nope". Registered ACF blocks: alpha, zeta']]);
});

it('refuses a block that is not allowed on the template', function (): void {
    $r = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f'))], 'allowed' => ['core/html']]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'Block acf/cta is not allowed on this template. Allowed: core/html']])
        ->and($r['fields_for'])->toBe([]);
});

it('refuses a block with no ACF field group', function (): void {
    $r = bc([['type' => 'cta', 'fields' => []]], ['defs' => []]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'No ACF field group is attached to acf/cta.']])
        ->and($r['fields_for'])->toBe([['block' => 'acf/cta']]);
});

it('builds an acf block with the attributes in the order the editor saves them', function (): void {
    $r = bc([['type' => 'cta', 'fields' => ['f' => 'v']]], ['defs' => ['cta' => bdefs(bf('f'))]]);

    expect($r['serialized'][0])->toBe([
        'blockName' => 'acf/cta',
        'attrs' => ['name' => 'acf/cta', 'data' => ['f' => 'v', '_f' => 'field_f'], 'align' => 'full', 'mode' => 'auto'],
        'innerBlocks' => [],
        'innerHTML' => '',
        'innerContent' => [],
    ])->and(array_keys($r['serialized'][0]['attrs']))->toBe(['name', 'data', 'align', 'mode']);
});

it('treats a block with no fields key as having none', function (): void {
    $r = bc([['type' => 'cta']], ['defs' => ['cta' => bdefs(bf('f'))]]);

    expect($r['serialized'][0]['attrs']['data'])->toBe([]);
});

it('reports an unknown field with the field list, and still converts the others', function (): void {
    $r = bc([['type' => 'cta', 'fields' => ['zz' => 'x', 'f' => 'v', 'yy' => 'w']]], ['defs' => ['cta' => bdefs(bf('f'), bf('g'))]]);

    expect($r['errors'])->toBe([
        ['field' => 'sections[0].fields.zz', 'message' => 'Unknown field for acf/cta. Fields: f, g'],
        ['field' => 'sections[0].fields.yy', 'message' => 'Unknown field for acf/cta. Fields: f, g'],
    ]);
});

it('treats a field the block has as known whatever its value', function (): void {
    $r = bc([['type' => 'cta', 'fields' => ['f' => null]]], ['defs' => ['cta' => bdefs(bf('f'))]]);

    expect($r['errors'])->toBe([])->and($r['serialized'][0]['attrs']['data'])->toBe(['f' => '', '_f' => 'field_f']);
});

/* -- check_fields ------------------------------------------------------------------------------ */

it('requires a shown required field that is not sent and has no default', function (): void {
    $r = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('need', 'text', ['required' => 1]), bf('opt'))]]);

    expect($r['errors'])->toBe([['field' => 'sections[0].fields.need', 'message' => 'Required.']]);
});

it('accepts a required field that is sent empty, or has a default', function (): void {
    $sent = bc([['type' => 'cta', 'fields' => ['need' => '']]], ['defs' => ['cta' => bdefs(bf('need', 'text', ['required' => 1]))]]);
    $default = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('need', 'text', ['required' => 1, 'default_value' => 'x']))]]);
    $empty_default = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('need', 'text', ['required' => 1, 'default_value' => '']))]]);

    expect($sent['errors'])->toBe([])->and($default['errors'])->toBe([])
        ->and($empty_default['errors'])->toBe([['field' => 'sections[0].fields.need', 'message' => 'Required.']]);
});

it('skips a field the form would hide, by its own condition or its tab', function (): void {
    $cond = [[['field' => 'field_flag', 'operator' => '==', 'value' => '1']]];
    $defs = bdefs(bf('flag', 'true_false'), bf('need', 'text', ['required' => 1, 'conditional_logic' => $cond]), bf('under', 'text', ['required' => 1]));
    $tab = bf('tab', 'tab', ['conditional_logic' => $cond]);

    $hidden = bc([['type' => 'cta', 'fields' => ['flag' => false, 'under' => 'x']]], ['defs' => ['cta' => $defs]]);
    $shown = bc([['type' => 'cta', 'fields' => ['flag' => true, 'under' => 'x']]], ['defs' => ['cta' => $defs]]);
    $untabbed = bc([['type' => 'cta', 'fields' => ['flag' => false]]], ['defs' => ['cta' => $defs]]);
    $tabbed = bc([['type' => 'cta', 'fields' => ['flag' => false]]], ['defs' => ['cta' => $defs], 'tabs' => ['field_under' => $tab]]);

    expect($hidden['errors'])->toBe([])
        ->and(array_column($shown['errors'], 'field'))->toBe(['sections[0].fields.need'])
        ->and(array_column($untabbed['errors'], 'field'))->toBe(['sections[0].fields.under'])
        ->and($tabbed['errors'])->toBe([]);
});

it('limits text and textarea to their character count', function (): void {
    $text = bcfield(bf('f', 'text', ['maxlength' => 3]), 'abcd');
    $area = bcfield(bf('f', 'textarea', ['maxlength' => 3]), 'abcd');
    $at = bcfield(bf('f', 'text', ['maxlength' => 3]), 'abc');
    $none = bcfield(bf('f', 'text', ['maxlength' => 0]), 'abcdefgh');
    $other = bcfield(bf('f', 'wysiwyg', ['maxlength' => 3]), 'abcd');
    $array = bcfield(bf('f', 'text', ['maxlength' => 3]), ['abcd']);

    expect($text['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '4 characters; the limit is 3.']])
        ->and($area['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '4 characters; the limit is 3.']])
        ->and($at['errors'])->toBe([])->and($none['errors'])->toBe([])->and($other['errors'])->toBe([])->and($array['errors'])->toBe([]);
});

it('checks the size of each image sent, and reports the problem under the field', function (): void {
    $one = bcfield(bf('f', 'image'), 'a.png', ['resolver' => ['attachment' => static fn (): int => 61], 'problems' => ['a.png' => 'Too small.']]);
    $many = bcfield(bf('f', 'gallery'), ['a', 'b', 'c'], ['resolver' => ['attachment' => static fn (string $r): int => $r === 'a' ? 61 : ($r === 'b' ? 62 : 63)], 'problems' => ['a' => 'One.', 'c' => 'Three.']]);
    $file = bcfield(bf('f', 'file'), 'a.pdf');
    $ok = bcfield(bf('f', 'image'), 'a.png');

    expect($one['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => 'Too small.']])
        ->and($one['image'])->toBe([['f', 'a.png']])
        ->and($many['image'])->toBe([['f', 'a'], ['f', 'b'], ['f', 'c']])
        ->and(array_column($many['errors'], 'message'))->toBe(['One.', 'Three.'])
        ->and($file['image'])->toBe([])->and($ok['errors'])->toBe([]);
});

it('does not check the size of an image that was not sent', function (): void {
    $r = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f', 'image'))]]);

    expect($r['image'])->toBe([]);
});

it('counts a repeater against its row limits, where the problem is reported under the field', function (): void {
    $few = bcfield(bf('f', 'repeater', ['min' => 2]), [['a' => 1]]);
    $enough = bcfield(bf('f', 'repeater', ['min' => 2]), [[], []]);
    $none = bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f', 'repeater', ['min' => 1]))]]);
    $scalar = bcfield(bf('f', 'repeater', ['min' => 1]), 'x');

    expect($few['errors'])->toContain(['field' => 'sections[0].fields.f', 'message' => '1 row; this field needs at least 2.'])
        ->and($enough['errors'])->toBe([])
        ->and($none['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '0 rows; this field needs at least 1.']])
        ->and($scalar['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '0 rows; this field needs at least 1.']]);
});

it('words a row count problem by its min and max', function (): void {
    $call = static fn (array $def, int $count): ?string => (new ReflectionMethod(Block_Compiler::class, 'row_count_problem'))->invoke(null, $def, $count);

    expect($call([], 0))->toBeNull()
        ->and($call(['min' => 2], 2))->toBeNull()
        ->and($call(['min' => 2], 5))->toBeNull()
        ->and($call(['min' => 2], 1))->toBe('1 row; this field needs at least 2.')
        ->and($call(['min' => 2], 0))->toBe('0 rows; this field needs at least 2.')
        ->and($call(['max' => 2], 2))->toBeNull()
        ->and($call(['max' => 2], 3))->toBe('3 rows; this field needs at most 2.')
        ->and($call(['min' => 2, 'max' => 2], 3))->toBe('3 rows; this field needs 2.')
        ->and($call(['min' => 2, 'max' => 2], 1))->toBe('1 row; this field needs 2.')
        ->and($call(['min' => 1, 'max' => 3], 5))->toBe('5 rows; this field needs 1 to 3.')
        ->and($call(['min' => 1, 'max' => 3], 3))->toBeNull()
        ->and($call(['min' => 1, 'max' => 3], 1))->toBeNull()
        ->and($call(['min' => '2', 'max' => '3'], 4))->toBe('4 rows; this field needs 2 to 3.');
});

it('reports a key a group does not have, with the group fields', function (): void {
    $def = bf('f', 'group', ['sub_fields' => [bf('a'), bf('b')]]);

    $r = bcfield($def, ['a' => 'x', 'zz' => 'y', 'yy' => 'z']);

    expect($r['errors'])->toBe([
        ['field' => 'sections[0].fields.f.zz', 'message' => 'Unknown field here. Fields: a, b'],
        ['field' => 'sections[0].fields.f.yy', 'message' => 'Unknown field here. Fields: a, b'],
    ]);
});

it('checks the sub-fields of a group and of each repeater row, one level down', function (): void {
    $subs = [bf('a', 'text', ['required' => 1]), bf('b', 'text', ['maxlength' => 2])];

    $group = bcfield(bf('f', 'group', ['sub_fields' => $subs]), ['b' => 'abc']);
    $rows = bcfield(bf('f', 'repeater', ['sub_fields' => $subs]), [['a' => 'x'], 'not a row', ['b' => 'abc', 'zz' => 1]]);

    expect($group['errors'])->toBe([
        ['field' => 'sections[0].fields.f.a', 'message' => 'Required.'],
        ['field' => 'sections[0].fields.f.b', 'message' => '3 characters; the limit is 2.'],
    ])->and($rows['errors'])->toBe([
        ['field' => 'sections[0].fields.f[2].zz', 'message' => 'Unknown field here. Fields: a, b'],
        ['field' => 'sections[0].fields.f[2].a', 'message' => 'Required.'],
        ['field' => 'sections[0].fields.f[2].b', 'message' => '3 characters; the limit is 2.'],
    ]);
});

it('does not check inside a group or repeater that is not an array, or has no sub-fields', function (): void {
    $scalar = bcfield(bf('f', 'group', ['sub_fields' => [bf('a', 'text', ['required' => 1])]]), 'x');
    $bare = bcfield(bf('f', 'group'), ['zz' => 1]);

    expect($scalar['errors'])->toBe([])->and($bare['errors'])->toBe([]);
});

it('evaluates a sub-field condition against its siblings, and ignores a tab one level down', function (): void {
    $subs = [
        bf('a', 'true_false'),
        bf('b', 'text', ['required' => 1, 'conditional_logic' => [[['field' => 'field_a', 'operator' => '==', 'value' => '1']]]]),
        bf('c', 'text', ['required' => 1]),
    ];
    $tab = bf('tab', 'tab', ['conditional_logic' => [[['field' => 'field_a', 'operator' => '==', 'value' => '1']]]]);

    $off = bcfield(bf('f', 'group', ['sub_fields' => $subs]), ['a' => false, 'c' => 'x']);
    $on = bcfield(bf('f', 'group', ['sub_fields' => $subs]), ['a' => true, 'c' => 'x']);
    $tabbed = bcfield(bf('f', 'group', ['sub_fields' => $subs]), ['a' => false], ['tabs' => ['field_c' => $tab]]);

    expect($off['errors'])->toBe([])
        ->and(array_column($on['errors'], 'field'))->toBe(['sections[0].fields.f.b'])
        ->and(array_column($tabbed['errors'], 'field'))->toBe(['sections[0].fields.f.c']);
});

it('reads a sub-field condition on a field of the enclosing level', function (): void {
    $sub = bf('b', 'text', ['required' => 1, 'conditional_logic' => [[['field' => 'field_outer', 'operator' => '==', 'value' => '1']]]]);
    $r = bc(
        [['type' => 'cta', 'fields' => ['outer' => true, 'f' => []]]],
        ['defs' => ['cta' => bdefs(bf('outer', 'true_false'), bf('f', 'group', ['sub_fields' => [$sub]]))]]
    );
    $off = bc(
        [['type' => 'cta', 'fields' => ['outer' => false, 'f' => []]]],
        ['defs' => ['cta' => bdefs(bf('outer', 'true_false'), bf('f', 'group', ['sub_fields' => [$sub]]))]]
    );

    expect(array_column($r['errors'], 'field'))->toBe(['sections[0].fields.f.b'])->and($off['errors'])->toBe([]);
});

/* -- character limit, with acf_strlen() present ------------------------------------------------------ */

it('counts characters with ACF when it has acf_strlen', function (): void {
    Functions\when('acf_strlen')->alias(static fn (string $s): int => 99);

    $r = bcfield(bf('f', 'text', ['maxlength' => 5]), 'ab');

    expect($r['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '99 characters; the limit is 5.']]);
});

/* -- name to block data, by type --------------------------------------------------------------------- */

it('stores a repeater as its rows, then the row count, then the field key', function (): void {
    $def = bf('f', 'repeater', ['sub_fields' => [bf('a'), bf('b', 'true_false')]]);

    $r = bcfield($def, [5 => ['a' => 'x', 'b' => true], 9 => ['b' => false], 'not a row']);

    expect($r['data'])->toBe([
        'f_0_a' => 'x', '_f_0_a' => 'field_a',
        'f_0_b' => '1', '_f_0_b' => 'field_b',
        'f_1_b' => '0', '_f_1_b' => 'field_b',
        'f' => 3, '_f' => 'field_f',
    ]);
});

it('stores a repeater that is not a list as no rows', function (): void {
    $r = bcfield(bf('f', 'repeater', ['sub_fields' => [bf('a')]]), 'x');

    expect($r['data'])->toBe(['f' => 0, '_f' => 'field_f']);
});

it('stores a group as an empty value with its sub-fields prefixed', function (): void {
    $r = bcfield(bf('f', 'group', ['sub_fields' => [bf('a'), bf('b')]]), ['a' => 'x']);
    $scalar = bcfield(bf('f', 'group', ['sub_fields' => [bf('a')]]), 'x');

    expect($r['data'])->toBe(['f' => '', '_f' => 'field_f', 'f_a' => 'x', '_f_a' => 'field_a'])
        ->and($scalar['data'])->toBe(['f' => '', '_f' => 'field_f']);
});

it('resolves taxonomy terms to ids, one for a single field and a list for a multiple one', function (): void {
    $term = static fn (string $tax, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No term.', [['id' => 1]]) : 77;
    $single = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'building']), 'Main', ['resolver' => ['term' => $term]]);
    $multi = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'multi_select']), ['A', 'B'], ['resolver' => ['term' => $term]]);
    $check = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'checkbox']), 'A', ['resolver' => ['term' => $term]]);
    $select = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'select']), 'A', ['resolver' => ['term' => $term]]);
    $none = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'building', 'field_type' => 'multi_select']), [], ['resolver' => ['term' => $term]]);
    $bad = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'building']), 'gone', ['resolver' => ['term' => $term]]);

    expect($single['data'])->toBe(['f' => '77', '_f' => 'field_f'])
        ->and($single['resolved'])->toBe([['term', 'building', 'Main']])
        ->and($multi['data'])->toBe(['f' => ['77', '77'], '_f' => 'field_f'])
        ->and($check['data'])->toBe(['f' => ['77'], '_f' => 'field_f'])
        ->and($select['data'])->toBe(['f' => '77', '_f' => 'field_f'])
        ->and($none['data'])->toBe(['f' => [], '_f' => 'field_f'])
        ->and($bad['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => 'No term.', 'candidates' => [['id' => 1]]]])
        ->and($bad['serialized'])->toBe([]);
});

it('stops at the first term that does not resolve', function (): void {
    $term = static fn (string $tax, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No term.', []) : 77;

    $r = bcfield(bf('f', 'taxonomy', ['taxonomy' => 'b', 'field_type' => 'multi_select']), ['gone', 'also gone'], ['resolver' => ['term' => $term]]);

    expect(count($r['resolved']))->toBe(1)->and(count($r['errors']))->toBe(1);
});

it('resolves posts for an object or relationship field, among the field post types', function (): void {
    $post = static fn (array $types, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No post.', [['id' => 2]]) : 88;
    $single = bcfield(bf('f', 'post_object', ['post_type' => ['provider']]), 'Dr', ['resolver' => ['post' => $post]]);
    $multiple = bcfield(bf('f', 'post_object', ['post_type' => ['provider', 'location'], 'multiple' => 1]), ['A', 'B'], ['resolver' => ['post' => $post]]);
    $rel = bcfield(bf('f', 'relationship', ['post_type' => ['provider']]), 'A', ['resolver' => ['post' => $post]]);
    $any = bcfield(bf('f', 'post_object'), 'A', ['resolver' => ['post' => $post]]);
    $bad = bcfield(bf('f', 'relationship'), ['gone', 'x'], ['resolver' => ['post' => $post]]);

    expect($single['data'])->toBe(['f' => '88', '_f' => 'field_f'])
        ->and($single['resolved'])->toBe([['post', ['provider'], 'Dr']])
        ->and($multiple['data'])->toBe(['f' => ['88', '88'], '_f' => 'field_f'])
        ->and($multiple['resolved'][0])->toBe(['post', ['provider', 'location'], 'A'])
        ->and($rel['data'])->toBe(['f' => ['88'], '_f' => 'field_f'])
        ->and($any['resolved'])->toBe([['post', [], 'A']])
        ->and($bad['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => 'No post.', 'candidates' => [['id' => 2]]]])
        ->and(count($bad['resolved']))->toBe(1);
});

it('resolves an image or file to an attachment id', function (): void {
    $attach = static fn (mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No image.') : 61;
    $image = bcfield(bf('f', 'image'), 'a.png', ['resolver' => ['attachment' => $attach]]);
    $file = bcfield(bf('f', 'file'), 'a.pdf', ['resolver' => ['attachment' => $attach]]);
    $bad = bcfield(bf('f', 'image'), 'gone', ['resolver' => ['attachment' => $attach]]);

    expect($image['data'])->toBe(['f' => '61', '_f' => 'field_f'])->and($file['data'])->toBe(['f' => '61', '_f' => 'field_f'])
        ->and($image['resolved'])->toBe([['attachment', 'a.png']])
        ->and($bad['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => 'No image.']]);
});

it('resolves each image of a gallery, and stops at the first that fails', function (): void {
    $attach = static fn (mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No image.') : ($ref === 'a' ? 61 : 62);
    $many = bcfield(bf('f', 'gallery'), ['a', 'b'], ['resolver' => ['attachment' => $attach]]);
    $one = bcfield(bf('f', 'gallery'), 'a', ['resolver' => ['attachment' => $attach]]);
    $bad = bcfield(bf('f', 'gallery'), ['a', 'gone', 'b'], ['resolver' => ['attachment' => $attach]]);

    expect($many['data'])->toBe(['f' => ['61', '62'], '_f' => 'field_f'])->and($one['data'])->toBe(['f' => ['61'], '_f' => 'field_f'])
        ->and($bad['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => 'No image.']])
        ->and(count($bad['resolved']))->toBe(2);
});

it('converts a true or false field to one or zero', function (): void {
    foreach ([true, 'true', 1, '1', 'yes', 'on'] as $v) {
        expect(bcfield(bf('f', 'true_false'), $v)['data']['f'])->toBe('1');
    }

    foreach ([false, 'false', 0, '0', 'no', 'off', '', 'nonsense'] as $v) {
        expect(bcfield(bf('f', 'true_false'), $v)['data']['f'])->toBe('0');
    }
});

it('converts a link from a url string or an array, with the url cleaned', function (): void {
    $str = bcfield(bf('f', 'link'), 'https://x.test');
    $arr = bcfield(bf('f', 'link'), ['title' => 'T', 'url' => 'https://y.test', 'target' => '_blank', 'extra' => 'dropped']);
    $partial = bcfield(bf('f', 'link'), ['title' => 'T']);

    expect($str['data']['f'])->toBe(['title' => '', 'url' => 'U(https://x.test)', 'target' => ''])
        ->and($arr['data']['f'])->toBe(['title' => 'T', 'url' => 'U(https://y.test)', 'target' => '_blank'])
        ->and($partial['data']['f'])->toBe(['title' => 'T', 'url' => 'U()', 'target' => '']);
});

it('accepts a select, radio or button group value that is one of the choices', function (): void {
    foreach (['select', 'radio', 'button_group'] as $type) {
        $r = bcfield(bf('f', $type, ['choices' => ['a' => 'A', 2 => 'Two']]), 2);

        expect($r['errors'])->toBe([])->and($r['data']['f'])->toBe('2');
    }
});

it('refuses a value that is not a choice, listing the choices', function (): void {
    foreach (['select', 'radio', 'button_group'] as $type) {
        $r = bcfield(bf('f', $type, ['choices' => ['a' => 'A', 'b' => 'B']]), 'zz');

        expect($r['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '"zz" is not a valid choice. Choices: a, b']]);
    }
});

it('accepts any value when a field lists no choices', function (): void {
    $r = bcfield(bf('f', 'select'), 'anything');

    expect($r['errors'])->toBe([])->and($r['data']['f'])->toBe('anything');
});

it('checks each value of a select that allows several, and keeps a list of strings', function (): void {
    $def = bf('f', 'select', ['multiple' => 1, 'choices' => ['a' => 'A', 'b' => 'B', 3 => 'C']]);
    $ok = bcfield($def, ['a', 3]);
    $one = bcfield($def, 'b');
    $bad = bcfield($def, ['a', 'zz', 'b']);
    $radio = bcfield(bf('f', 'radio', ['multiple' => 1, 'choices' => ['a' => 'A']]), 'a');

    expect($ok['data']['f'])->toBe(['a', '3'])->and($one['data']['f'])->toBe(['b'])
        ->and($bad['errors'])->toBe([['field' => 'sections[0].fields.f', 'message' => '"zz" is not a valid choice. Choices: a, b, 3']])
        ->and($radio['data']['f'])->toBe('a');
});

it('filters rich text as post content', function (): void {
    $r = bcfield(bf('f', 'wysiwyg'), '<b>x</b>');

    expect($r['data']['f'])->toBe('H(<b>x</b>)');
});

it('keeps an array for the remaining types, and turns anything else into text', function (): void {
    $arr = bcfield(bf('f', 'text'), ['a' => 1]);
    $num = bcfield(bf('f', 'number'), 12);
    $text = bcfield(bf('f', 'text'), 'abc');

    expect($arr['data']['f'])->toBe(['a' => 1])->and($num['data']['f'])->toBe('12')->and($text['data']['f'])->toBe('abc');
});

/* -- prose -------------------------------------------------------------------------------------- */

/**
 * Compiles Markdown and returns the blocks.
 *
 * @param  array<string, mixed>  $o
 * @return list<array<string, mixed>>
 */
function bcprose(string $markdown, array $o = []): array
{
    return bc([['type' => 'prose', 'markdown' => $markdown]], $o)['serialized'];
}

it('compiles a paragraph from consecutive lines, joined by a space', function (): void {
    $b = bcprose("one\n  two  \nthree");

    expect($b)->toHaveCount(1)
        ->and($b[0])->toBe(['blockName' => 'core/paragraph', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '<p>one two three</p>', 'innerContent' => ['<p>one two three</p>']]);
});

it('separates paragraphs at a blank line, whatever the line ending', function (): void {
    $b = bcprose("one\r\n\r\ntwo\rthree\n\n\n\nfour");

    expect(array_column($b, 'innerHTML'))->toBe(['<p>one</p>', '<p>two three</p>', '<p>four</p>']);
});

it('compiles a heading of the level of its hashes, never above h2 for h1', function (): void {
    $b = bcprose("# One\n## Two\n###### Six\n####### Seven\n#NoSpace");

    expect($b[0]['attrs'])->toBe(['level' => 2])->and($b[0]['innerHTML'])->toBe('<h2 class="wp-block-heading">One</h2>')
        ->and($b[1]['attrs'])->toBe(['level' => 2])->and($b[1]['innerHTML'])->toBe('<h2 class="wp-block-heading">Two</h2>')
        ->and($b[2]['attrs'])->toBe(['level' => 6])->and($b[2]['innerHTML'])->toBe('<h6 class="wp-block-heading">Six</h6>')
        ->and($b[3]['blockName'])->toBe('core/paragraph')->and($b[3]['innerHTML'])->toBe('<p>####### Seven #NoSpace</p>');
});

it('compiles an h3 heading at level three', function (): void {
    $b = bcprose('### Three');

    expect($b[0]['attrs'])->toBe(['level' => 3]);
});

it('ends a paragraph, a list and a quote at a heading', function (): void {
    $b = bcprose("para\n# H\n- item\n## H2\n> quote\n### H3");

    expect(array_column($b, 'blockName'))->toBe(['core/paragraph', 'core/heading', 'core/list', 'core/heading', 'core/quote', 'core/heading']);
});

it('compiles an unordered list from dash, star and plus items', function (): void {
    $b = bcprose("- a\n* b\n+ c");

    expect($b)->toHaveCount(1)
        ->and($b[0]['blockName'])->toBe('core/list')->and($b[0]['attrs'])->toBe([])
        ->and($b[0]['innerHTML'])->toBe('<ul></ul>')->and($b[0]['innerContent'])->toBe(['<ul>', null, null, null, '</ul>'])
        ->and(array_column($b[0]['innerBlocks'], 'innerHTML'))->toBe(['<li>a</li>', '<li>b</li>', '<li>c</li>'])
        ->and($b[0]['innerBlocks'][0]['blockName'])->toBe('core/list-item');
});

it('compiles an ordered list from numbers with a dot or a bracket', function (): void {
    $b = bcprose("1. a\n2) b\n10. c");

    expect($b)->toHaveCount(1)
        ->and($b[0]['attrs'])->toBe(['ordered' => true])->and($b[0]['innerHTML'])->toBe('<ol></ol>')
        ->and($b[0]['innerContent'])->toBe(['<ol>', null, null, null, '</ol>'])
        ->and(count($b[0]['innerBlocks']))->toBe(3);
});

it('starts a new list when the kind changes, and ends a list at a paragraph or quote', function (): void {
    $b = bcprose("- a\n1. b\n- c\ntext\n- d\n> q");

    expect(array_column($b, 'blockName'))->toBe(['core/list', 'core/list', 'core/list', 'core/paragraph', 'core/list', 'core/quote'])
        ->and(array_map(static fn (array $x): bool => isset($x['attrs']['ordered']), array_slice($b, 0, 3)))->toBe([false, true, false]);
});

it('ends a paragraph and a quote at a list item', function (): void {
    $b = bcprose("text\n- a\n> q\n- b");

    expect(array_column($b, 'blockName'))->toBe(['core/paragraph', 'core/list', 'core/quote', 'core/list']);
});

it('does not read a number without a space, or a dash alone, as a list', function (): void {
    $b = bcprose("1.5 million\n-\n-x");

    expect(array_column($b, 'blockName'))->toBe(['core/paragraph'])->and($b[0]['innerHTML'])->toBe('<p>1.5 million - -x</p>');
});

it('compiles a quote from consecutive quoted lines, with the marker and one space dropped', function (): void {
    $b = bcprose("> one\n>two\n>   three");

    expect($b)->toHaveCount(1)
        ->and($b[0]['blockName'])->toBe('core/quote')->and($b[0]['innerHTML'])->toBe('<blockquote class="wp-block-quote"></blockquote>')
        ->and($b[0]['innerContent'])->toBe(['<blockquote class="wp-block-quote">', null, '</blockquote>'])
        ->and($b[0]['innerBlocks'])->toHaveCount(1)
        ->and($b[0]['innerBlocks'][0]['innerHTML'])->toBe('<p>one two   three</p>');
});

it('ends a quote at a blank line, a paragraph and a list', function (): void {
    $b = bcprose("> a\n\n> b\ntext\n> c");

    expect(array_column($b, 'blockName'))->toBe(['core/quote', 'core/quote', 'core/paragraph', 'core/quote']);
});

it('ends a paragraph at a quote', function (): void {
    $b = bcprose("text\n> q");

    expect(array_column($b, 'blockName'))->toBe(['core/paragraph', 'core/quote']);
});

it('compiles no blocks from empty Markdown', function (): void {
    expect(bcprose(''))->toBe([])->and(bcprose("  \n\n "))->toBe([]);
});

it('formats inline Markdown in paragraphs, headings, list items and quotes', function (): void {
    $b = bcprose("**b** para\n\n## *em* head\n\n- `c` item\n\n> [l](https://x.test) q");

    expect($b[0]['innerHTML'])->toBe('<p><strong>b</strong> para</p>')
        ->and($b[1]['innerHTML'])->toBe('<h2 class="wp-block-heading"><em>em</em> head</h2>')
        ->and($b[2]['innerBlocks'][0]['innerHTML'])->toBe('<li><code>c</code> item</li>')
        ->and($b[3]['innerBlocks'][0]['innerHTML'])->toBe('<p><a href="https://x.test">l</a> q</p>');
});

it('leaves out each prose block the template does not allow, and says so once per block', function (): void {
    $md = "text\n\n# Head\n\n- item\n\n> quote";

    $all = bc([['type' => 'prose', 'markdown' => $md]], ['allowed' => ['core/paragraph']]);
    $none = bc([['type' => 'prose', 'markdown' => $md]], ['allowed' => []]);

    expect(array_column($all['errors'], 'message'))->toBe([
        'Block core/heading is not allowed on this template. Allowed: core/paragraph',
        'Block core/list is not allowed on this template. Allowed: core/paragraph',
        'Block core/quote is not allowed on this template. Allowed: core/paragraph',
    ])
        ->and(count($none['errors']))->toBe(4)
        ->and(array_unique(array_column($all['errors'], 'field')))->toBe(['sections[0]']);
});

it('does not allow a paragraph where only other blocks are allowed', function (): void {
    $r = bc([['type' => 'prose', 'markdown' => 'text']], ['allowed' => ['core/heading']]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'Block core/paragraph is not allowed on this template. Allowed: core/heading']]);
});

it('treats a prose section with no markdown as empty', function (): void {
    $r = bc([['type' => 'prose']]);

    expect($r['result'])->toBe('');
});

/* -- block ------------------------------------------------------------------------------------- */

it('builds a parsed block with its content, or with none', function (): void {
    expect(Block_Compiler::block('core/x', ['a' => 1], '<p>y</p>'))->toBe(['blockName' => 'core/x', 'attrs' => ['a' => 1], 'innerBlocks' => [], 'innerHTML' => '<p>y</p>', 'innerContent' => ['<p>y</p>']])
        ->and(Block_Compiler::block('core/x', [], ''))->toBe(['blockName' => 'core/x', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]);
});

it('refuses inline Markdown the regular expressions cannot convert', function (): void {
    Functions\when('esc_html')->alias(static fn (string $s): string => $s);
    $backtrack = ini_set('pcre.backtrack_limit', '1');
    $jit = ini_set('pcre.jit', '0');
    $thrown = null;

    try {
        Block_Compiler::inline('**'.str_repeat('a', 200).'**');
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    } finally {
        ini_set('pcre.backtrack_limit', (string) $backtrack);
        ini_set('pcre.jit', (string) $jit);
    }

    expect($thrown)->toBe('Inline Markdown could not be converted: Backtrack limit exhausted');
});

/* -- gaps a Linux mutation run found ---------------------------------------------------------------- */

it('takes a single value for the nested sections or the fields of a block as a list of one', function (): void {
    $nested = bc([['type' => 'section', 'sections' => 'junk']], ['defs' => ['uams-section' => bsection_defs()]]);
    $fields = bc([['type' => 'cta', 'fields' => 'junk']], ['defs' => ['cta' => bdefs(bf('f'))]]);

    expect(array_column($nested['errors'], 'field'))->toBe(['sections[0].sections[0]'])
        ->and(array_column($fields['errors'], 'field'))->toBe(['sections[0].fields.0']);
});

it('reports a block with no field group once, without converting the fields sent to it', function (): void {
    $r = bc([['type' => 'cta', 'fields' => ['a' => 'x', 'b' => 'y']]], ['defs' => []]);

    expect($r['errors'])->toBe([['field' => 'sections[0]', 'message' => 'No ACF field group is attached to acf/cta.']]);
});

it('names a repeater row by its position, whatever key it was sent under', function (): void {
    $subs = [bf('a', 'text', ['required' => 1])];

    $r = bcfield(bf('f', 'repeater', ['sub_fields' => $subs]), [7 => [], 9 => []]);

    expect(array_column($r['errors'], 'field'))->toBe(['sections[0].fields.f[0].a', 'sections[0].fields.f[1].a']);
});

it('keeps what a template echoes out of the output', function (): void {
    $this->expectOutputString('');

    bc([['type' => 'cta', 'fields' => []]], ['defs' => ['cta' => bdefs(bf('f'))], 'render' => static function (): void {
        echo 'leaked';
    }]);
});

it('reads a single post type of a post field as a list of one', function (): void {
    $r = bcfield(bf('f', 'post_object', ['post_type' => 'provider']), 'Dr', ['resolver' => ['post' => static fn (array $types, mixed $ref): int => 5]]);

    expect($r['resolved'])->toBe([['post', ['provider'], 'Dr']]);
});

it('refuses a list for a radio, or for a select that allows one value', function (): void {
    // Reading a list as text raises a warning, which this test expects and swallows.
    set_error_handler(static fn (int $no, string $str): bool => $no === E_USER_WARNING);

    try {
        $radio = bcfield(bf('f', 'radio', ['multiple' => 1, 'choices' => ['a' => 'A']]), ['a']);
        $select = bcfield(bf('f', 'select', ['choices' => ['a' => 'A']]), ['a']);
    } finally {
        restore_error_handler();
    }

    expect(array_column($radio['errors'], 'field'))->toBe(['sections[0].fields.f'])
        ->and(array_column($select['errors'], 'field'))->toBe(['sections[0].fields.f']);
});

it('ends a paragraph at a list item and a list at a blank line, each in its own block', function (): void {
    $para = bcprose("text\n- a\nmore");
    $lists = bcprose("- a\n\n- b");
    $quote = bcprose("text\n> q\nmore");

    expect(array_column($para, 'blockName'))->toBe(['core/paragraph', 'core/list', 'core/paragraph'])
        ->and(array_column($lists, 'blockName'))->toBe(['core/list', 'core/list'])
        ->and(array_column($quote, 'blockName'))->toBe(['core/paragraph', 'core/quote', 'core/paragraph']);
});
