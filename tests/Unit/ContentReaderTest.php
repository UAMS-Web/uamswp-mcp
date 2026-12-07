<?php

/**
 * Services\Content_Reader: the record a read returns, each ACF field type's compact form, text
 * stripping and truncation, and the block outline.
 *
 * WordPress is replaced with Brain Monkey function stand-ins and a WP_Post stand-in
 * (tests/Support/WpPostStandIn.php); Acf_Schema::fields_for() is replaced with Patchwork, and the
 * private format_value() is called through reflection. wp_strip_all_tags() is the strict stand-in
 * from tests/Support/StrictEscapeStandIns.php, so a value that is not a string fails as it does in
 * WordPress.
 *
 * Mutation (#118): every mutant of the class is killed by this file or annotated at its line. Run
 * as `pest tests/Unit/ContentReaderTest.php --mutate --path=includes/services/class-content-reader.php
 * --no-cache`.
 *
 * @see includes/services/class-content-reader.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Content_Reader;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';
require_once dirname(__DIR__).'/Support/WpPostStandIn.php';
require_once dirname(__DIR__).'/Support/StrictEscapeStandIns.php';

beforeEach(function (): void {
    Functions\stubEscapeFunctions();
    strict_string_stand_ins();
    Functions\when('wp_get_attachment_url')->alias(static fn (int $id): string => "https://example.test/{$id}.jpg");
    Functions\when('get_post_meta')->alias(static function ($id, $key = '', $single = false) {
        if ($single !== true) {
            return ['asked for a list'];
        }

        return match ($key) {
            '_wp_attachment_image_alt' => "Alt {$id}",
            '_uamswp_mcp_origin' => $GLOBALS['reader_test_origin'] ?? '',
            default => '',
        };
    });
    unset($GLOBALS['reader_test_origin']);
});

/** Call the private format_value(). */
function reader_test_format(array $field, mixed $raw, bool $full = false): mixed
{
    return (new ReflectionMethod(Content_Reader::class, 'format_value'))->invoke(null, $field, $raw, $full);
}

/**
 * Stand in for everything read() asks WordPress, for post 41.
 *
 * @param  array<string, mixed>  $props
 */
function reader_test_post(array $props = []): WP_Post
{
    $post = new WP_Post($props + [
        'ID' => 41,
        'post_type' => 'page',
        'post_status' => 'draft',
        'post_title' => 'T',
        'post_name' => 't',
        'post_parent' => '3',
        'post_author' => '2',
        'post_modified_gmt' => '2026-12-01 00:00:00',
        'post_excerpt' => '<b>Short.</b>',
        'post_content' => 'Body',
    ]);
    Functions\when('get_post')->alias(static fn ($id) => $id === 41 ? $post : null);
    Functions\when('current_user_can')->alias(static fn ($cap, $id): bool => $cap === 'edit_post' && $id === 41);
    Functions\when('get_the_author_meta')->alias(static fn ($field, $user): string => is_int($user) ? "{$field} of {$user}" : 'not an integer');
    Functions\when('get_permalink')->justReturn('https://example.test/t/');
    Functions\when('get_edit_post_link')->alias(static fn ($p, $context): string => "https://example.test/edit/{$p->ID}?{$context}");
    Functions\when('get_page_template_slug')->justReturn('');
    Functions\when('get_post_thumbnail_id')->justReturn('5');
    Functions\when('get_object_taxonomies')->justReturn([]);
    Functions\when('post_type_supports')->alias(static fn ($type, $feature): bool => $type === 'page' && $feature === 'editor');
    Functions\when('parse_blocks')->justReturn([]);
    Functions\when('has_blocks')->justReturn(false);
    Functions\when('acf_get_field_groups')->justReturn([]);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $location): array => $location === ['post_type' => 'page'] ? ['n' => ['key' => 'field_n', 'type' => 'true_false']] : []);
    Functions\when('get_field')->alias(static fn ($key, $id, $format = true) => $key === 'field_n' && $id === 41 && $format === false ? '1' : 'formatted');

    return $post;
}

/** The record read() returns for reader_test_post(), with $over replacing parts of it. */
function reader_test_record(array $over = []): array
{
    return array_replace([
        'post_id' => 41,
        'post_type' => 'page',
        'status' => 'draft',
        'title' => 'T',
        'slug' => 't',
        'parent' => 3,
        'author' => 'display_name of 2',
        'modified' => '2026-12-01 00:00:00',
        'permalink' => 'https://example.test/t/',
        'edit_url' => 'https://example.test/edit/41?raw',
        'excerpt' => 'Short.',
        'template' => 'default',
        'featured_image' => ['id' => 5, 'url' => 'https://example.test/5.jpg', 'alt' => 'Alt 5'],
        'terms' => [],
        'origin' => null,
        'content' => ['has_blocks' => false, 'outline' => [], 'text' => 'Body'],
        'fields' => ['n' => true],
    ], $over);
}

describe('read', function (): void {
    // First: Brain Monkey's function stand-ins last for the process, so once any test defines
    // acf_get_field_groups() this case cannot be set up again.
    it('reads no fields where ACF is not loaded', function (): void {
        if (function_exists('acf_get_field_groups')) {
            $this->markTestSkipped('acf_get_field_groups() is already defined in this process.');
        }

        $post = new WP_Post(['ID' => 41, 'post_type' => 'post', 'post_status' => 'publish']);
        Functions\when('get_post')->justReturn($post);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_the_author_meta')->justReturn('');
        Functions\when('get_permalink')->justReturn('');
        Functions\when('get_edit_post_link')->justReturn('');
        Functions\when('get_page_template_slug')->justReturn('');
        Functions\when('get_post_thumbnail_id')->justReturn(0);
        Functions\when('get_object_taxonomies')->justReturn([]);
        Functions\when('post_type_supports')->justReturn(false);

        expect(Content_Reader::read(41))->not->toHaveKey('fields');
    });

    it('returns the record of a post the user can edit', function (): void {
        reader_test_post();

        expect(Content_Reader::read(41))->toBe(reader_test_record());
    });

    it('truncates long text unless asked for all of it', function (): void {
        reader_test_post(['post_excerpt' => str_repeat('a', 1501)]);

        expect(Content_Reader::read(41)['excerpt'])->toBe(['text' => str_repeat('a', 1500).'…', 'truncated' => true, 'length' => 1501])
            ->and(Content_Reader::read(41, true)['excerpt'])->toBe(str_repeat('a', 1501));
    });

    it('names the template and the origin when they are set', function (): void {
        reader_test_post();
        Functions\when('get_page_template_slug')->justReturn('wide.php');
        $GLOBALS['reader_test_origin'] = '{"user":7}';

        expect(Content_Reader::read(41))->toBe(reader_test_record(['template' => 'wide.php', 'origin' => '{"user":7}']));
    });

    it('leaves out the content of a type with no editor', function (): void {
        reader_test_post(['post_type' => 'provider']);
        Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $location): array => []);

        expect(Content_Reader::read(41))->toBe(array_diff_key(reader_test_record(['post_type' => 'provider', 'fields' => []]), ['content' => true]));
    });

    it('reads a published post the user cannot edit, and refuses an unpublished one', function (): void {
        reader_test_post(['post_status' => 'publish']);
        Functions\when('current_user_can')->justReturn(false);
        expect(Content_Reader::read(41))->toBe(reader_test_record(['status' => 'publish']));

        reader_test_post();
        Functions\when('current_user_can')->justReturn(false);
        $error = Content_Reader::read(41);
        expect($error)->toBeInstanceOf(WP_Error::class)
            ->and($error->get_error_code())->toBe('uamswp_forbidden')
            ->and($error->get_error_message())->toBe('You cannot view this item.')
            ->and($error->get_error_data())->toBe(['status' => 403]);
    });

    it('finds no post, and no attachment', function (?string $type): void {
        reader_test_post(['post_type' => $type ?? 'page']);
        $id = $type === null ? 40 : 41;

        $error = Content_Reader::read($id);

        expect($error)->toBeInstanceOf(WP_Error::class)
            ->and($error->get_error_code())->toBe('uamswp_no_post')
            ->and($error->get_error_message())->toBe("No post {$id}.");
    })->with(['missing' => null, 'an attachment' => 'attachment']);

    it('lists each taxonomy\'s terms, leaving out one with none', function (): void {
        reader_test_post();
        Functions\when('get_object_taxonomies')->alias(static fn ($type, $output) => $type === 'page' && $output === 'objects'
            ? [(object) ['name' => 'category'], (object) ['name' => 'post_tag'], (object) ['name' => 'empty'], (object) ['name' => 'tags']]
            : []);
        Functions\when('get_the_terms')->alias(static fn ($post, $tax) => match ($tax) {
            'category' => [(object) ['term_id' => 3, 'name' => 'News', 'slug' => 'news']],
            'tags' => [(object) ['term_id' => 4, 'name' => 'A', 'slug' => 'a'], (object) ['term_id' => 5, 'name' => 'B', 'slug' => 'b']],
            'empty' => [],
            default => false,
        });

        expect(Content_Reader::read(41)['terms'])->toBe([
            'category' => [['id' => 3, 'name' => 'News', 'slug' => 'news']],
            'tags' => [['id' => 4, 'name' => 'A', 'slug' => 'a'], ['id' => 5, 'name' => 'B', 'slug' => 'b']],
        ]);
    });

    it('reads each field of the type, unformatted, in order', function (): void {
        reader_test_post();
        Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $location): array => [
            'a' => ['key' => 'field_a', 'type' => 'text'],
            'b' => ['key' => 'field_b', 'type' => 'text'],
        ]);
        Functions\when('get_field')->alias(static fn ($key, $id, $format = true) => $format === false ? "raw {$key}" : 'formatted');

        expect(Content_Reader::read(41)['fields'])->toBe(['a' => 'raw field_a', 'b' => 'raw field_b']);
    });
});

describe('format_value', function (): void {
    it('reads a repeater row by row, leaving out cells it does not have', function (): void {
        $field = ['type' => 'repeater', 'sub_fields' => [
            ['key' => 'field_a', 'name' => 'a', 'type' => 'true_false'],
            ['key' => 'field_b', 'name' => 'b', 'type' => 'text'],
        ]];

        expect(reader_test_format($field, [['field_a' => 1, 'field_b' => 'x'], ['field_b' => 'y']]))->toBe([['a' => true, 'b' => 'x'], ['b' => 'y']])
            ->and(reader_test_format($field, 'not rows'))->toBe([])
            ->and(reader_test_format(['type' => 'repeater'], [['field_a' => 1]]))->toBe([[]]);
    });

    it('refuses sub-fields that are one value rather than a list', function (string $type, mixed $raw): void {
        expect(static fn () => reader_test_format(['type' => $type, 'sub_fields' => 'field_a'], $raw))
            ->toThrow(TypeError::class);
    })->with([
        'a repeater' => ['repeater', [['field_a' => 1]]],
        'a group' => ['group', ['field_a' => 1]],
    ]);

    it('reads a group or clone by its sub-fields', function (string $type): void {
        $field = ['type' => $type, 'sub_fields' => [
            ['key' => 'field_a', 'name' => 'a', 'type' => 'true_false'],
            ['key' => 'field_b', 'name' => 'b', 'type' => 'text'],
            ['key' => 0, 'name' => 'c', 'type' => 'text'],
        ]];

        expect(reader_test_format($field, ['field_a' => 0]))->toBe(['a' => false])
            ->and(reader_test_format($field, 'abc'))->toBe([])
            ->and(reader_test_format(['type' => $type], ['field_a' => 0]))->toBe([]);
    })->with(['group', 'clone']);

    it('reads taxonomy terms, one or a list by the field type', function (): void {
        $asked = [];
        Functions\when('get_term')->alias(static function ($id, $tax) use (&$asked) {
            $asked[] = [$id, $tax];

            return match ($id) {
                7 => null,
                8 => new WP_Error('invalid_term', 'No.'),
                default => (object) ['term_id' => $id, 'name' => "T{$id}", 'slug' => "t{$id}"],
            };
        });
        $three = ['id' => 3, 'name' => 'T3', 'slug' => 't3'];
        $four = ['id' => 4, 'name' => 'T4', 'slug' => 't4'];

        expect(reader_test_format(['type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'checkbox'], ['3', '0', '7', '8', '4']))->toBe([$three, $four])
            ->and($asked)->toBe([[3, 'category'], [7, 'category'], [8, 'category'], [4, 'category']])
            ->and(reader_test_format(['type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'multi_select'], ['3', '4']))->toBe([$three, $four])
            ->and(reader_test_format(['type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'select'], ['3', '4']))->toBe($three)
            ->and(reader_test_format(['type' => 'taxonomy', 'taxonomy' => 'category'], '4'))->toBe($four)
            ->and(reader_test_format(['type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'radio'], ['7']))->toBeNull();
    });

    it('reads related posts, one or a list by the field', function (): void {
        Functions\when('get_the_title')->alias(static fn ($id): string => is_int($id) ? "P{$id}" : 'not an integer');
        Functions\when('get_post_type')->justReturn('page');
        Functions\when('get_post_status')->justReturn('publish');
        $p3 = ['id' => 3, 'title' => 'P3', 'type' => 'page', 'status' => 'publish'];
        $p4 = ['id' => 4, 'title' => 'P4', 'type' => 'page', 'status' => 'publish'];

        expect(reader_test_format(['type' => 'relationship'], ['3', '0', '4']))->toBe([$p3, $p4])
            ->and(reader_test_format(['type' => 'post_object', 'multiple' => 1], ['3', '4']))->toBe([$p3, $p4])
            ->and(reader_test_format(['type' => 'post_object', 'multiple' => 0], ['3', '4']))->toBe($p3)
            ->and(reader_test_format(['type' => 'post_object'], '4'))->toBe($p4)
            ->and(reader_test_format(['type' => 'post_object'], []))->toBeNull()
            ->and(reader_test_format(['type' => 'relationship'], null))->toBe([]);
    });

    it('reads images, files and galleries', function (): void {
        $five = ['id' => 5, 'url' => 'https://example.test/5.jpg', 'alt' => 'Alt 5'];

        expect(reader_test_format(['type' => 'image'], '5'))->toBe($five)
            ->and(reader_test_format(['type' => 'file'], '5'))->toBe($five)
            ->and(reader_test_format(['type' => 'image'], ''))->toBeNull()
            ->and(reader_test_format(['type' => 'gallery'], ['5', '0', '']))->toBe([$five, null, null])
            ->and(reader_test_format(['type' => 'gallery'], '5'))->toBe([$five]);
    });

    it('reads a true/false, text and flexible content', function (): void {
        expect(reader_test_format(['type' => 'true_false'], '1'))->toBeTrue()
            ->and(reader_test_format(['type' => 'true_false'], ''))->toBeFalse()
            ->and(reader_test_format(['type' => 'wysiwyg'], '<p>a</p>'))->toBe('a')
            ->and(reader_test_format(['type' => 'textarea'], str_repeat('b', 1501), true))->toBe(str_repeat('b', 1501))
            ->and(reader_test_format(['type' => 'textarea'], str_repeat('b', 1501)))->toBe(['text' => str_repeat('b', 1500).'…', 'truncated' => true, 'length' => 1501])
            ->and(reader_test_format(['type' => 'flexible_content'], [[], []]))->toBe(['layouts' => 2, 'note' => 'Flexible content is read-only through MCP.'])
            ->and(reader_test_format(['type' => 'flexible_content'], 'x'))->toBeNull();
    });

    it('returns any other type as it is', function (mixed $raw): void {
        expect(reader_test_format(['type' => 'text'], $raw))->toBe($raw);
    })->with(['a string' => 'x', 'null' => null, 'a list' => [[1, 2]], 'an object' => fn () => (object) ['a' => 1]]);
});

describe('image and text', function (): void {
    it('reads no image for no ID', function (): void {
        Functions\expect('wp_get_attachment_url')->never();

        expect(Content_Reader::image(0))->toBeNull();
    });

    it('strips tags, collapses spacing, and trims what the stripping leaves', function (): void {
        expect(Content_Reader::text("<p>a</p>  b\n\tc"))->toBe('a b c')
            ->and(Content_Reader::text("\fa\f"))->toBe('a');
    });

    it('truncates past 1500 characters, counted as characters', function (): void {
        expect(Content_Reader::text(str_repeat('é', 1500)))->toBe(str_repeat('é', 1500))
            ->and(Content_Reader::text(str_repeat('é', 1499).'xy'))->toBe(['text' => str_repeat('é', 1499).'x…', 'truncated' => true, 'length' => 1501]);
    });
});

describe('content_summary', function (): void {
    beforeEach(function (): void {
        Functions\when('has_blocks')->alias(static fn ($content): bool => $content === 'with blocks');
    });

    it('outlines blocks with their depth, the text of plain blocks and the fields of ACF blocks', function (): void {
        Functions\when('parse_blocks')->justReturn([
            ['blockName' => null, 'innerHTML' => "\n", 'innerBlocks' => []],
            ['blockName' => 'core/group', 'attrs' => ['data' => ['x' => 'not ACF']], 'innerHTML' => '', 'innerBlocks' => [
                ['blockName' => 'core/paragraph', 'innerHTML' => '<p>Hi</p>', 'innerBlocks' => [
                    ['blockName' => 'core/acf/x', 'attrs' => ['data' => ['x' => 'y']], 'innerHTML' => '', 'innerBlocks' => []],
                ]],
            ]],
            ['blockName' => 'acf/hero', 'attrs' => ['data' => [
                '_title' => 'field_1',
                'title' => '<b>Hello</b>',
                'blank' => '',
                'title_' => 'kept',
                'link' => ['url' => 'https://example.test/a', 'title' => 'A'],
                'no_url' => ['url' => ''],
                'bad_url' => ['url' => ['x']],
                'number' => 5,
            ]], 'innerHTML' => '<p>ignored</p>', 'innerBlocks' => []],
            ['blockName' => 'acf/empty', 'attrs' => ['data' => []], 'innerHTML' => '<p>Shown</p>', 'innerBlocks' => []],
            ['blockName' => 'acf/no-attrs', 'innerHTML' => '', 'innerBlocks' => []],
        ]);

        expect(Content_Reader::content_summary('with blocks', false))->toBe([
            'has_blocks' => true,
            'outline' => [
                ['block' => 'core/group', 'depth' => 0],
                ['block' => 'core/paragraph', 'depth' => 1, 'text' => 'Hi'],
                ['block' => 'core/acf/x', 'depth' => 2],
                ['block' => 'acf/hero', 'depth' => 0, 'fields' => ['title' => 'Hello', 'title_' => 'kept', 'link' => 'https://example.test/a']],
                ['block' => 'acf/empty', 'depth' => 0, 'text' => 'Shown'],
                ['block' => 'acf/no-attrs', 'depth' => 0],
            ],
            'text' => 'with blocks',
        ]);
    });

    it('shows the first 24 fields of an ACF block unless asked for all', function (): void {
        $data = [];
        foreach (range(1, 26) as $i) {
            $data["f{$i}"] = "v{$i}";
        }
        Functions\when('parse_blocks')->justReturn([['blockName' => 'acf/x', 'attrs' => ['data' => $data], 'innerHTML' => '', 'innerBlocks' => []]]);

        expect(Content_Reader::content_summary('x', false)['outline'][0]['fields'])->toBe(array_slice($data, 0, 24, true))
            ->and(Content_Reader::content_summary('x', true)['outline'][0]['fields'])->toBe($data);
    });

    it('keeps the whole text when asked for all of it', function (): void {
        $long = str_repeat('c', 1501);
        Functions\when('parse_blocks')->justReturn([]);

        expect(Content_Reader::content_summary($long, true)['text'])->toBe($long)
            ->and(Content_Reader::content_summary($long, false)['text'])->toBe(['text' => str_repeat('c', 1500).'…', 'truncated' => true, 'length' => 1501]);
    });
});
