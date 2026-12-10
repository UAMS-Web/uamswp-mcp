<?php

/**
 * Kb: the MinervaKB abilities, with MKB_Options present (the absent case is AbsentMinervaKbTest),
 * every WordPress function a Brain Monkey stub and every service redefined.
 *
 * @see includes/abilities/class-kb.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Content;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Abilities\Kb;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Plain_Search;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpPostStandIn.php';
require_once __DIR__.'/../Support/WpQueryStandIn.php';
require_once __DIR__.'/../Support/WpTermStandIn.php';

beforeEach(function (): void {
    // Loaded here and not at the top of the file: AbsentMinervaKbTest needs the class absent first.
    require_once __DIR__.'/../Support/MkbOptionsStandIn.php';
    MKB_Options::$options = ['article_cpt' => 'help', 'article_cpt_category' => 'help_topic', 'article_cpt_tag' => 'help_tag'];
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => $s === '' ? '' : 'S('.$s.')');
    Functions\when('sanitize_textarea_field')->alias(static fn (string $s): string => $s === '' ? '' : 'A('.$s.')');
    Functions\when('sanitize_title')->alias(static fn (string $s): string => $s === '' ? '' : 'T('.$s.')');
    Functions\when('sanitize_key')->alias(static fn (string $s): string => 'K('.$s.')');
});

afterEach(function (): void {
    MKB_Options::$options = [];
});

it('reads the article type and the topic and tag taxonomies from MinervaKB', function (): void {
    expect(Kb::article_type())->toBe('help')
        ->and(Kb::topic_tax())->toBe('help_topic')
        ->and(Kb::tag_tax())->toBe('help_tag');
});

it('describes the topic taxonomy in the topics input, and asks for the configured article type', function (): void {
    $asked = [];
    Functions\when('post_type_exists')->alias(static function (string $type) use (&$asked): bool {
        $asked[] = $type;

        return true;
    });

    $defs = Kb::definitions();

    expect($defs['create-kb-article']['input']['topics']['description'])->toBe('Topic names, slugs, or IDs (help_topic)')
        ->and($asked)->toBe(['help']);
});

it('checks the right capability for each ability', function (): void {
    Functions\when('post_type_exists')->justReturn(true);
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap, mixed ...$args) use (&$asked): bool {
        $asked[] = [$cap, $args];

        return true;
    });
    $defs = Kb::definitions();

    $defs['create-kb-article']['permission']();
    $defs['update-kb-article']['permission'](['post_id' => '6']);
    $none = $defs['update-kb-article']['permission'](['post_id' => 0]);
    $absent = $defs['update-kb-article']['permission']([]);
    $defs['create-kb-topic']['permission']();
    $defs['create-faq']['permission']();

    expect($asked)->toBe([
        ['edit_posts', []],
        ['edit_post', [6]],
        ['manage_categories', []],
        ['edit_posts', []],
    ])->and($none)->toBeFalse()->and($absent)->toBeFalse();
});

it('lets a user create a FAQ only when the FAQ type exists', function (): void {
    Functions\when('post_type_exists')->alias(static fn (string $t): bool => $t === 'help');
    Functions\when('current_user_can')->justReturn(true);

    $without = Kb::definitions()['create-faq']['permission']();

    Functions\when('post_type_exists')->justReturn(true);
    $with = Kb::definitions()['create-faq']['permission']();
    Functions\when('current_user_can')->justReturn(false);
    $cannot = Kb::definitions()['create-faq']['permission']();

    expect($without)->toBeFalse()->and($with)->toBeTrue()->and($cannot)->toBeFalse();
});

it('hands the article abilities to write() with their post id', function (): void {
    Functions\when('post_type_exists')->justReturn(true);
    $calls = [];
    Patchwork\redefine([Kb::class, 'write'], static function (int $id, array $in) use (&$calls): array {
        $calls[] = [$id, $in];

        return ['ok' => true];
    });
    $defs = Kb::definitions();

    $defs['create-kb-article']['execute'](['title' => 'a']);
    $defs['update-kb-article']['execute'](['post_id' => '8', 'title' => 'b']);

    expect($calls)->toBe([[0, ['title' => 'a']], [8, ['post_id' => '8', 'title' => 'b']]]);
});

it('lists the topics of the topic taxonomy, up to five hundred', function (): void {
    Functions\when('post_type_exists')->justReturn(true);
    $asked = [];
    Patchwork\redefine([Discovery::class, 'list_terms'], static function (array $in) use (&$asked): array {
        $asked[] = $in;

        return ['terms' => []];
    });

    $out = Kb::definitions()['list-kb-topics']['execute']();

    expect($out)->toBe(['terms' => []])->and($asked)->toBe([['taxonomy' => 'help_topic', 'limit' => 500]]);
});

/**
 * Runs write() with the resolver, Content::write and the term and meta writers stubbed.
 *
 * @param  array<mixed>  $in
 * @param  array<mixed>|WP_Error  $written  what Content::write returns
 * @return array<string, mixed>
 */
function kb_write(int $post_id, array $in, array|WP_Error $written = ['post_id' => 5]): array
{
    $rec = ['content' => null, 'terms' => [], 'meta' => [], 'topic_refs' => [], 'article_refs' => []];
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $tax, mixed $ref) use (&$rec): int|WP_Error {
        $rec['topic_refs'][] = [$tax, $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_term', 'No term.') : 100 + count($rec['topic_refs']);
    });
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref) use (&$rec): int|WP_Error {
        $rec['article_refs'][] = [$types, $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_post', 'No post.') : 200 + count($rec['article_refs']);
    });
    Patchwork\redefine([Content::class, 'write'], static function (string $type, int $id, array $in, array $extra) use (&$rec, $written): array|WP_Error {
        $rec['content'] = [$type, $id, $in, $extra];

        return $written;
    });
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): array => ['read' => $id]);
    Functions\when('wp_set_object_terms')->alias(static function (int $id, array $terms, string $tax) use (&$rec): array {
        $rec['terms'][] = [$id, $terms, $tax];

        return [];
    });
    Functions\when('update_post_meta')->alias(static function (int $id, string $key, mixed $value) use (&$rec): bool {
        $rec['meta'][] = [$id, $key, $value];

        return true;
    });
    $rec['result'] = Kb::write($post_id, $in);

    return $rec;
}

it('writes an article through Content::write on the article type, minus the keys it handles itself', function (): void {
    $r = kb_write(0, ['title' => 'T', 'sections' => [], 'topics' => ['a'], 'tags' => ['x'], 'related_articles' => ['b'], 'restrict_role' => 'editor', 'dry_run' => false]);

    expect($r['content'])->toBe(['help', 0, ['title' => 'T', 'sections' => [], 'dry_run' => false], []])
        ->and($r['result'])->toBe(['read' => 5]);
});

it('passes the post id of an update', function (): void {
    $r = kb_write(9, ['title' => 'T']);

    expect($r['content'][1])->toBe(9);
});

it('resolves each topic in the topic taxonomy and sets them on the saved article', function (): void {
    $r = kb_write(0, ['topics' => ['a', 7]]);

    expect($r['topic_refs'])->toBe([['help_topic', 'a'], ['help_topic', 7]])
        ->and($r['terms'])->toBe([[5, [101, 102], 'help_topic']]);
});

it('returns the resolver error for a topic that does not resolve, before writing', function (): void {
    $r = kb_write(0, ['topics' => ['a', 'gone']]);

    expect($r['result']->get_error_code())->toBe('uamswp_no_term')->and($r['content'])->toBeNull();
});

it('resolves related articles among the article type and stores their ids', function (): void {
    $r = kb_write(0, ['related_articles' => ['a', 4]]);

    expect($r['article_refs'])->toBe([[['help'], 'a'], [['help'], 4]])
        ->and($r['meta'])->toBe([[5, '_mkb_related_articles', [201, 202]]]);
});

it('returns the resolver error for a related article that does not resolve, before writing', function (): void {
    $r = kb_write(0, ['related_articles' => ['gone']]);

    expect($r['result']->get_error_code())->toBe('uamswp_no_post')->and($r['content'])->toBeNull();
});

it('sets sanitized tags in the tag taxonomy, and sanitizes the restricted role', function (): void {
    $r = kb_write(0, ['tags' => ['one', 2], 'restrict_role' => 'Editor']);

    expect($r['terms'])->toBe([[5, ['S(one)', 'S(2)'], 'help_tag']])
        ->and($r['meta'])->toBe([[5, '_mkb_restrict_role', 'K(Editor)']]);
});

it('sets an empty topic list and an empty related list, which clears them', function (): void {
    $r = kb_write(0, ['topics' => [], 'related_articles' => []]);

    expect($r['terms'])->toBe([[5, [], 'help_topic']])
        ->and($r['meta'])->toBe([[5, '_mkb_related_articles', []]]);
});

it('touches no terms or meta when none of those keys were sent', function (): void {
    $r = kb_write(0, ['title' => 'T']);

    expect($r['terms'])->toBe([])->and($r['meta'])->toBe([]);
});

it('returns the writer error without setting terms or meta', function (): void {
    $error = new WP_Error('uamswp_invalid', 'Bad.');

    $r = kb_write(0, ['topics' => ['a'], 'tags' => ['x']], $error);

    expect($r['result'])->toBe($error)->and($r['terms'])->toBe([])->and($r['meta'])->toBe([]);
});

it('returns the dry-run result without setting terms or meta', function (): void {
    $r = kb_write(0, ['topics' => ['a'], 'tags' => ['x'], 'restrict_role' => 'r', 'dry_run' => true], ['dry_run' => true]);

    expect($r['result'])->toBe(['dry_run' => true])->and($r['terms'])->toBe([])->and($r['meta'])->toBe([]);
});

/**
 * Runs search() with the resolver, WP_Query and Discovery stubbed.
 *
 * @param  array<mixed>  $in
 * @param  array<mixed>  $posts
 * @return array<string, mixed>
 */
function kb_search(array $in, array $posts = [], int|WP_Error $topic = 31): array
{
    $rec = ['kb' => null, 'discovery' => null, 'topic_refs' => []];
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $tax, mixed $ref) use (&$rec, $topic): int|WP_Error {
        $rec['topic_refs'][] = [$tax, $ref];

        return $topic;
    });
    Patchwork\redefine([Plain_Search::class, 'args'], static function (array $args) use (&$rec): array {
        $rec['kb'] = $args;

        return $args;
    });
    Patchwork\redefine([WP_Query::class, '__construct'], function (array $args = []) use ($posts): void {
        $this->posts = $posts;
    });
    Patchwork\redefine([Discovery::class, 'search_content'], static function (array $args) use (&$rec): array {
        $rec['discovery'] = $args;

        return ['results' => ['from discovery']];
    });
    Functions\when('get_permalink')->alias(static fn (object $p): string => 'https://x.test/?p='.$p->ID);
    Functions\when('get_edit_post_link')->alias(static fn (object $p, string $ctx): string => 'edit-'.$p->ID.'-'.$ctx);
    $rec['result'] = Kb::search($in);

    return $rec;
}

it('searches articles through Discovery when no topic is given', function (): void {
    $r = kb_search(['query' => 'vpn', 'limit' => '5']);

    expect($r['discovery'])->toBe(['post_type' => 'help', 'query' => 'vpn', 'limit' => 5])
        ->and($r['result'])->toBe(['results' => ['from discovery']])
        ->and($r['topic_refs'])->toBe([]);
});

it('defaults the query to empty and the limit to twenty', function (): void {
    $r = kb_search([]);

    expect($r['discovery'])->toBe(['post_type' => 'help', 'query' => '', 'limit' => 20]);
});

it('treats an empty topic as no topic', function (): void {
    $r = kb_search(['topic' => '', 'query' => 'x']);
    $zero = kb_search(['topic' => 0]);

    expect($r['discovery'])->not->toBeNull()->and($zero['discovery'])->not->toBeNull();
});

it('searches within a topic, with the query and limit, across the editorial statuses', function (): void {
    $r = kb_search(['topic' => 'Network', 'query' => ' vpn ', 'limit' => '7']);

    expect($r['topic_refs'])->toBe([['help_topic', 'Network']])
        ->and($r['kb'])->toBe([
            'post_type' => 'help',
            'post_status' => ['publish', 'draft', 'pending'],
            'posts_per_page' => 7,
            'tax_query' => [['taxonomy' => 'help_topic', 'terms' => 31]],
            's' => ' vpn ',
        ])
        ->and($r['discovery'])->toBeNull();
});

it('adds no search text to a topic search for a blank query', function (): void {
    $r = kb_search(['topic' => 'Network', 'query' => '   ']);
    $none = kb_search(['topic' => 'Network']);

    expect($r['kb'])->not->toHaveKey('s')->and($none['kb']['posts_per_page'])->toBe(20);
});

it('returns the resolver error for a topic that does not resolve', function (): void {
    $error = new WP_Error('uamswp_no_term', 'No term.');

    $r = kb_search(['topic' => 'gone'], [], $error);

    expect($r['result'])->toBe($error)->and($r['kb'])->toBeNull();
});

it('lists the articles of a topic and skips anything that is not a post', function (): void {
    $a = new WP_Post(['ID' => 1, 'post_title' => 'A', 'post_status' => 'publish']);
    $b = new WP_Post(['ID' => 2, 'post_title' => 'B', 'post_status' => 'draft']);

    $r = kb_search(['topic' => 'Network'], [$a, 'stray', $b]);

    expect($r['result'])->toBe(['results' => [
        ['post_id' => 1, 'title' => 'A', 'status' => 'publish', 'url' => 'https://x.test/?p=1', 'edit_url' => 'edit-1-raw'],
        ['post_id' => 2, 'title' => 'B', 'status' => 'draft', 'url' => 'https://x.test/?p=2', 'edit_url' => 'edit-2-raw'],
    ]]);
});

/**
 * Runs create_topic() with WordPress' term functions stubbed.
 *
 * @param  array<mixed>  $in
 * @param  array<mixed>  $opts  the option as it stands before the call
 * @return array<string, mixed>
 */
/** @param  array{0: mixed}|null  $stored  What get_option() returns, instead of the options or the default. */
function kb_topic(array $in, array|WP_Error $inserted = ['term_id' => 9], array $opts = [], mixed $term = null, ?array $stored = null): array
{
    $rec = ['inserted' => null, 'options' => [], 'refs' => [], 'option_reads' => []];
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $tax, mixed $ref) use (&$rec): int|WP_Error {
        $rec['refs'][] = ['term', $tax, $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_term', 'No parent.') : 55;
    });
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function (mixed $ref) use (&$rec): int|WP_Error {
        $rec['refs'][] = ['attachment', $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_attachment', 'No image.') : 61;
    });
    Functions\when('wp_insert_term')->alias(static function (string $name, string $tax, array $args) use (&$rec, $inserted): array|WP_Error {
        $rec['inserted'] = [$name, $tax, $args];

        return $inserted;
    });
    Functions\when('get_option')->alias(static function (string $name, mixed $default) use (&$rec, $opts, $stored): mixed {
        $rec['option_reads'][] = [$name, $default];

        return $stored !== null ? $stored[0] : ($opts ?: $default);
    });
    Functions\when('update_option')->alias(static function (string $name, mixed $value) use (&$rec): bool {
        $rec['options'][] = [$name, $value];

        return true;
    });
    Functions\when('sanitize_hex_color')->alias(static fn (string $c): ?string => str_starts_with($c, '#') ? $c : null);
    Functions\when('wp_get_attachment_url')->alias(static fn (int $id): string => 'https://x.test/img-'.$id.'.png');
    Functions\when('get_term')->alias(static function (int $id, string $tax) use (&$rec, $term): mixed {
        $rec['term_read'] = [$id, $tax];

        return $term ?? new WP_Term(['name' => 'Network', 'slug' => 'network']);
    });
    Functions\when('get_term_link')->alias(static fn (object $t): string => 'https://x.test/topic/'.$t->slug);
    $rec['result'] = Kb::create_topic($in);

    return $rec;
}

it('creates a topic with a sanitized description and reports it back', function (): void {
    $r = kb_topic(['name' => 'Network', 'description' => 'D']);

    expect($r['inserted'])->toBe(['S(Network)', 'help_topic', ['description' => 'A(D)']])
        ->and($r['result'])->toBe(['term_id' => 9, 'name' => 'Network', 'slug' => 'network', 'url' => 'https://x.test/topic/network'])
        ->and($r['options'])->toBe([]);
});

it('defaults the description to empty and sends no slug unless one was given', function (): void {
    $r = kb_topic(['name' => 'N']);
    $slug = kb_topic(['name' => 'N', 'slug' => 'my slug']);
    $blank = kb_topic(['name' => 'N', 'slug' => '']);

    expect($r['inserted'][2])->toBe(['description' => ''])
        ->and($slug['inserted'][2])->toBe(['description' => '', 'slug' => 'T(my slug)'])
        ->and($blank['inserted'][2])->toBe(['description' => '']);
});

it('resolves the parent in the topic taxonomy', function (): void {
    $r = kb_topic(['name' => 'N', 'parent' => 'Top']);
    $empty = kb_topic(['name' => 'N', 'parent' => '']);

    expect($r['refs'])->toBe([['term', 'help_topic', 'Top']])
        ->and($r['inserted'][2])->toBe(['description' => '', 'parent' => 55])
        ->and($empty['refs'])->toBe([]);
});

it('returns the resolver error for a parent that does not resolve, creating nothing', function (): void {
    $r = kb_topic(['name' => 'N', 'parent' => 'gone']);

    expect($r['result']->get_error_code())->toBe('uamswp_no_term')->and($r['inserted'])->toBeNull();
});

it('reports what a dry run would create, without inserting', function (): void {
    $r = kb_topic(['name' => 'Raw name', 'description' => 'D', 'slug' => 's', 'parent' => 'Top', 'dry_run' => true]);

    expect($r['result'])->toBe([
        'dry_run' => true,
        'would_create' => ['name' => 'Raw name', 'taxonomy' => 'help_topic', 'description' => 'A(D)', 'slug' => 'T(s)', 'parent' => 55],
    ])->and($r['inserted'])->toBeNull();
});

it('returns the insert error', function (): void {
    $error = new WP_Error('term_exists', 'Exists.');

    $r = kb_topic(['name' => 'N'], $error);

    expect($r['result'])->toBe($error)->and($r['options'])->toBe([]);
});

it('stores the icon, a valid color and the image url in the topic option', function (): void {
    $r = kb_topic(['name' => 'N', 'icon' => 'fa-book', 'color' => '#fff', 'image' => 'photo.png']);

    expect($r['options'])->toBe([['taxonomy_help_topic_9', ['topic_icon' => 'S(fa-book)', 'topic_color' => '#fff', 'topic_image' => 'https://x.test/img-61.png']]])
        ->and($r['option_reads'])->toBe([['taxonomy_help_topic_9', []]]);
});

it('stores an empty color for one that is not a hex color', function (): void {
    $r = kb_topic(['name' => 'N', 'color' => 'red']);

    expect($r['options'])->toBe([['taxonomy_help_topic_9', ['topic_color' => '']]]);
});

it('keeps what the topic option already holds, and writes nothing when nothing is set', function (): void {
    $kept = kb_topic(['name' => 'N', 'icon' => 'fa-x'], ['term_id' => 9], ['topic_layout' => 'wide']);
    $none = kb_topic(['name' => 'N', 'icon' => '', 'color' => '', 'image' => '']);

    expect($kept['options'])->toBe([['taxonomy_help_topic_9', ['topic_layout' => 'wide', 'topic_icon' => 'S(fa-x)']]])
        ->and($none['options'])->toBe([]);
});

it('creates a topic without the image when it does not resolve', function (): void {
    $r = kb_topic(['name' => 'N', 'image' => 'gone']);

    expect($r['options'])->toBe([])->and($r['result']['term_id'])->toBe(9);
});

it('returns the error when the new topic reads back as one, and a message when it does not read back at all', function (): void {
    $error = new WP_Error('invalid_term', 'Gone.');
    $as_error = kb_topic(['name' => 'N'], ['term_id' => 9], [], $error);
    $as_null = kb_topic(['name' => 'N'], ['term_id' => 9], [], false);

    expect($as_error['result'])->toBe($error)
        ->and($as_null['result'])->toBeInstanceOf(WP_Error::class)
        ->and($as_null['result']->get_error_code())->toBe('uamswp_no_term')
        ->and($as_null['result']->get_error_message())->toBe('The new topic 9 could not be read back.');
});

/**
 * Runs create_faq() with the compiler and the post functions stubbed.
 *
 * @param  array<mixed>  $in
 * @return array<string, mixed>
 */
function kb_faq(array $in, bool $exists = true, string|WP_Error $compiled = '<!-- blocks -->', int|string|WP_Error $inserted = 14, bool $has_category_tax = true, int|WP_Error $category = 70): array
{
    $rec = ['compile' => null, 'insert' => null, 'terms' => [], 'category_refs' => []];
    Functions\when('post_type_exists')->alias(static fn (string $t): bool => $t === 'mkb_faq' && $exists);
    Functions\when('taxonomy_exists')->alias(static fn (string $t): bool => $t === 'mkb_faq_category' && $has_category_tax);
    Patchwork\redefine([Block_Compiler::class, 'compile'], function (array $sections, ?int $id, string $type) use (&$rec, $compiled): string|WP_Error {
        $rec['compile'] = [$sections, $id, $type];

        return $compiled;
    });
    Functions\when('wp_slash')->alias(static fn (array $a): array => ['slashed' => $a]);
    Functions\when('wp_insert_post')->alias(static function (array $post, bool $wp_error) use (&$rec, $inserted): int|string|WP_Error {
        $rec['insert'] = [$post, $wp_error];

        return $inserted;
    });
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $tax, mixed $ref) use (&$rec, $category): int|WP_Error {
        $rec['category_refs'][] = [$tax, $ref];

        return $category;
    });
    Functions\when('wp_set_object_terms')->alias(static function (int $id, array $terms, string $tax) use (&$rec): array {
        $rec['terms'][] = [$id, $terms, $tax];

        return [];
    });
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): array => ['read' => $id]);
    $rec['result'] = Kb::create_faq($in);

    return $rec;
}

it('refuses to create a FAQ when the FAQ type is disabled', function (): void {
    $r = kb_faq(['question' => 'q', 'answer' => 'a'], false);

    expect($r['result']->get_error_code())->toBe('uamswp_no_faq')
        ->and($r['result']->get_error_message())->toBe('MinervaKB FAQ is disabled on this site.')
        ->and($r['compile'])->toBeNull();
});

it('compiles the answer as one prose section and inserts a sanitized draft FAQ', function (): void {
    $r = kb_faq(['question' => 'Why?', 'answer' => 'Because.']);

    expect($r['compile'])->toBe([[['type' => 'prose', 'markdown' => 'Because.']], null, 'mkb_faq'])
        ->and($r['insert'])->toBe([['slashed' => ['post_type' => 'mkb_faq', 'post_status' => 'draft', 'post_title' => 'S(Why?)', 'post_content' => '<!-- blocks -->']], true])
        ->and($r['result'])->toBe(['read' => 14]);
});

it('returns the compile error without inserting', function (): void {
    $error = new WP_Error('uamswp_block', 'Bad.');

    $r = kb_faq(['question' => 'q', 'answer' => 'a'], true, $error);

    expect($r['result'])->toBe($error)->and($r['insert'])->toBeNull();
});

it('reports what a dry run FAQ would create, without inserting', function (): void {
    $r = kb_faq(['question' => 'Why?', 'answer' => 'a', 'dry_run' => true, 'category' => 'Net']);

    expect($r['result'])->toBe(['dry_run' => true, 'would_create' => ['title' => 'Why?', 'content' => '<!-- blocks -->']])
        ->and($r['insert'])->toBeNull();
});

it('returns the insert error without setting a category', function (): void {
    $error = new WP_Error('db', 'Failed.');

    $r = kb_faq(['question' => 'q', 'answer' => 'a', 'category' => 'Net'], true, '<!-- blocks -->', $error);

    expect($r['result'])->toBe($error)->and($r['terms'])->toBe([]);
});

it('sets the FAQ category when it resolves', function (): void {
    $r = kb_faq(['question' => 'q', 'answer' => 'a', 'category' => 'Net']);

    expect($r['category_refs'])->toBe([['mkb_faq_category', 'Net']])
        ->and($r['terms'])->toBe([[14, [70], 'mkb_faq_category']]);
});

it('creates the FAQ without a category when none is given, the taxonomy is missing, or it does not resolve', function (): void {
    $none = kb_faq(['question' => 'q', 'answer' => 'a']);
    $empty = kb_faq(['question' => 'q', 'answer' => 'a', 'category' => '']);
    $no_tax = kb_faq(['question' => 'q', 'answer' => 'a', 'category' => 'Net'], true, '<!-- blocks -->', 14, false);
    $gone = kb_faq(['question' => 'q', 'answer' => 'a', 'category' => 'Net'], true, '<!-- blocks -->', 14, true, new WP_Error('x', 'y'));

    expect($none['terms'])->toBe([])->and($none['category_refs'])->toBe([])
        ->and($empty['terms'])->toBe([])
        ->and($no_tax['terms'])->toBe([])->and($no_tax['category_refs'])->toBe([])
        ->and($gone['terms'])->toBe([])->and($gone['result'])->toBe(['read' => 14]);
});

/**
 * Runs feedback_summary() over the given articles.
 *
 * @param  list<mixed>  $posts
 * @param  array<int, array<string, int|string>>  $meta  post id => views, likes, dislikes
 * @return array{result: array<mixed>, query: array<mixed>}
 */
function kb_feedback(array $in, array $posts, array $meta = []): array
{
    $rec = ['query' => null];
    Patchwork\redefine([WP_Query::class, '__construct'], function (array $args = []) use (&$rec, $posts): void {
        $rec['query'] = $args;
        $this->posts = $posts;
    });
    Functions\when('get_post_meta')->alias(static fn (int $id, string $key, bool $single) => $single ? ($meta[$id][ltrim($key, '_mkb_')] ?? '') : [$meta[$id][ltrim($key, '_mkb_')] ?? '']);
    Functions\when('get_permalink')->alias(static fn (object $p): string => 'https://x.test/?p='.$p->ID);
    $rec['result'] = Kb::feedback_summary($in);

    return $rec;
}

it('queries the most recently modified published articles, up to the limit, at most five hundred', function (): void {
    $default = kb_feedback([], []);
    $capped = kb_feedback(['limit' => '900'], []);
    $some = kb_feedback(['limit' => 30], []);

    expect($default['query'])->toBe([
        'post_type' => 'help',
        'post_status' => 'publish',
        'posts_per_page' => 50,
        'orderby' => 'modified',
        'order' => 'DESC',
        'no_found_rows' => true,
    ])
        ->and($capped['query']['posts_per_page'])->toBe(500)
        ->and($some['query']['posts_per_page'])->toBe(30)
        ->and($default['result'])->toBe(['articles' => []]);
});

it('lists views, likes and dislikes per article, worst first, and skips anything that is not a post', function (): void {
    $a = new WP_Post(['ID' => 1, 'post_title' => 'A', 'post_modified_gmt' => '2026-01-01']);
    $b = new WP_Post(['ID' => 2, 'post_title' => 'B', 'post_modified_gmt' => '2026-01-02']);
    $c = new WP_Post(['ID' => 3, 'post_title' => 'C', 'post_modified_gmt' => '2026-01-03']);

    $r = kb_feedback([], [$a, 'stray', $b, $c], [
        1 => ['views' => '10', 'likes' => '5', 'dislikes' => '4'],
        2 => ['views' => '20', 'likes' => '1', 'dislikes' => '9'],
        3 => [],
    ]);

    expect($r['result']['articles'])->toBe([
        ['post_id' => 2, 'title' => 'B', 'views' => 20, 'likes' => 1, 'dislikes' => 9, 'modified' => '2026-01-02', 'url' => 'https://x.test/?p=2'],
        ['post_id' => 3, 'title' => 'C', 'views' => 0, 'likes' => 0, 'dislikes' => 0, 'modified' => '2026-01-03', 'url' => 'https://x.test/?p=3'],
        ['post_id' => 1, 'title' => 'A', 'views' => 10, 'likes' => 5, 'dislikes' => 4, 'modified' => '2026-01-01', 'url' => 'https://x.test/?p=1'],
    ]);
});

it('wraps a single topic, related article or tag in a list', function (): void {
    $r = kb_write(0, ['topics' => 'a', 'related_articles' => 'b', 'tags' => 'x']);

    expect($r['topic_refs'])->toBe([['help_topic', 'a']])
        ->and($r['article_refs'])->toBe([[['help'], 'b']])
        ->and($r['terms'])->toBe([[5, [101], 'help_topic'], [5, ['S(x)'], 'help_tag']])
        ->and($r['meta'])->toBe([[5, '_mkb_related_articles', [201]]]);
});

it('reads the new topic id as a number, whatever the type the term API handed back', function (): void {
    $r = kb_topic(['name' => 'N', 'icon' => 'fa-x'], ['term_id' => '9']);

    expect($r['term_read'])->toBe([9, 'help_topic'])
        ->and($r['options'][0][0])->toBe('taxonomy_help_topic_9')
        ->and($r['result']['term_id'])->toBe(9);
});

it('reads stored topic settings that are not a list as no settings', function (): void {
    $r = kb_topic(['name' => 'N'], ['term_id' => 9], [], null, [null]);

    expect($r['options'])->toBe([]);
});

it('reads the id of a new FAQ as a number', function (): void {
    $r = kb_faq(['question' => 'q', 'answer' => 'a'], true, '<!-- blocks -->', '14');

    expect($r['result'])->toBe(['read' => 14]);
});

it('ranks articles by dislikes minus likes on both sides of the comparison', function (): void {
    $posts = [];
    $meta = [];
    foreach ([[1, 5, 0], [2, 1, 5], [3, 3, 3], [4, 0, 2], [5, 9, 1]] as [$id, $dislikes, $likes]) {
        $posts[] = new WP_Post(['ID' => $id, 'post_title' => 'P'.$id, 'post_modified_gmt' => '2026-01-01']);
        $meta[$id] = ['views' => '1', 'likes' => (string) $likes, 'dislikes' => (string) $dislikes];
    }

    $r = kb_feedback([], $posts, $meta);

    expect(array_column($r['result']['articles'], 'post_id'))->toBe([5, 1, 3, 4, 2]);
});
