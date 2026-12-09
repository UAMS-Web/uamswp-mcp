<?php

/**
 * Clinical: the ability definitions, and what write() and link_content() decide before and after
 * Acf_Writer, which is stubbed here. The writer's own behavior is the AcfWriter tests'.
 *
 * Every WordPress function is a Brain Monkey stub and every service call is redefined, so each test pins
 * what Clinical passes on (the exact arguments Acf_Writer receives) and what it returns. The Integration
 * suite reaches the same code only where Find-a-Doc and ACF PRO are installed, which CI does not have.
 *
 * @see includes/abilities/class-clinical.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Clinical;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';

/** Every Find-a-Doc type exists, with its own capability names. */
function clinical_site(bool $hierarchical = true): void
{
    Functions\when('post_type_exists')->justReturn(true);
    Functions\when('get_post_type_object')->alias(static fn (string $type): object => (object) ['cap' => (object) [
        'edit_posts' => 'edit_'.$type.'s',
        'publish_posts' => 'publish_'.$type.'s',
    ]]);
    Functions\when('is_post_type_hierarchical')->justReturn($hierarchical);
}

it('defines a create and an update ability for each Find-a-Doc type, then link-content', function (): void {
    clinical_site();

    expect(array_keys(Clinical::definitions()))->toBe([
        'create-provider', 'update-provider',
        'create-location', 'update-location',
        'create-expertise', 'update-expertise',
        'create-condition', 'update-condition',
        'create-treatment', 'update-treatment',
        'create-clinical-resource', 'update-clinical-resource',
        'link-content',
    ]);
});

it('skips a type whose post type is not registered', function (): void {
    Functions\when('post_type_exists')->alias(static fn (string $type): bool => $type === 'location');
    Functions\when('get_post_type_object')->justReturn(null);
    Functions\when('is_post_type_hierarchical')->justReturn(false);

    expect(array_keys(Clinical::definitions()))->toBe(['create-location', 'update-location', 'link-content']);
});

it('describes a create ability from its type and requires a title', function (): void {
    clinical_site();
    $cfg = Clinical_Types::types()['expertise'];

    $def = Clinical::definitions()['create-expertise'];

    expect($def['label'])->toBe('Create '.$cfg['label'])
        ->and($def['description'])->toBe('Create a draft '.$cfg['label'].' on uamshealth.com through the same save pipeline as the admin form. '.$cfg['notes'])
        ->and($def['required'])->toBe(['title'])
        ->and($def['idempotent'])->toBeTrue()
        ->and($def['input'])->toBe([
            'title' => ['type' => 'string'],
            'slug' => ['type' => 'string'],
            'excerpt' => [
                'type' => 'string',
                'description' => 'Only for types that support excerpts (expertise). Others derive it on save.',
            ],
            'featured_image' => ['type' => ['integer', 'string']],
            'menu_order' => ['type' => 'integer'],
            'client_token' => ['type' => 'string'],
            'fields' => [
                'type' => 'object',
                'description' => 'ACF fields by name for expertise. Call get-schema post_type=expertise for the full list, required flags, choices, and conditional logic. '.$cfg['notes'],
            ],
            'parent' => ['type' => ['integer', 'string']],
        ]);
});

it('describes an update ability from its type and requires the post id', function (): void {
    clinical_site();
    $cfg = Clinical_Types::types()['condition'];

    $def = Clinical::definitions()['update-condition'];

    expect($def['label'])->toBe('Update '.$cfg['label'])
        ->and($def['description'])->toBe('Partial update of an existing '.$cfg['label'].'. Only supplied fields change; the whole record is re-validated and re-derived.')
        ->and($def['required'])->toBe(['post_id'])
        ->and($def['idempotent'])->toBeTrue()
        ->and(array_keys($def['input']))->toBe(['post_id', 'title', 'slug', 'excerpt', 'featured_image', 'menu_order', 'client_token', 'fields', 'parent'])
        ->and($def['input']['post_id'])->toBe(['type' => 'integer']);
});

it('offers parent only on a hierarchical type that takes one', function (): void {
    clinical_site(false);

    expect(Clinical::definitions()['create-condition']['input'])->not->toHaveKey('parent');

    clinical_site();
    $defs = Clinical::definitions();

    expect($defs['create-condition']['input'])->toHaveKey('parent')
        ->and($defs['create-location']['input'])->not->toHaveKey('parent');
});

it('checks the type edit capability to create, from the post type object', function (): void {
    clinical_site();
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap) use (&$asked): bool {
        $asked[] = $cap;

        return $cap === 'edit_providers';
    });

    $create = Clinical::definitions()['create-provider']['permission'];

    expect($create())->toBeTrue()
        ->and($asked)->toBe(['edit_providers']);
});

it('falls back to the generic capabilities when the post type object is missing', function (): void {
    Functions\when('post_type_exists')->justReturn(true);
    Functions\when('get_post_type_object')->justReturn(null);
    Functions\when('is_post_type_hierarchical')->justReturn(false);
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap) use (&$asked): bool {
        $asked[] = $cap;

        return false;
    });

    $permission = Clinical::definitions()['create-provider']['permission'];

    expect($permission())->toBeFalse()->and($asked)->toBe(['edit_posts']);
});

it('checks the record itself to update one, and the type capability when no id is given', function (): void {
    clinical_site();
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap, mixed ...$args) use (&$asked): bool {
        $asked[] = [$cap, $args];

        return true;
    });
    $update = Clinical::definitions()['update-provider']['permission'];

    $update(['post_id' => '12']);
    $update(['post_id' => 0]);
    $update([]);

    expect($asked)->toBe([
        ['edit_post', [12]],
        ['edit_providers', []],
        ['edit_providers', []],
    ]);
});

it('hands a create call to write() with no post id, and an update call with its post id as a number', function (): void {
    clinical_site();
    $calls = [];
    Patchwork\redefine([Clinical::class, 'write'], static function (string $type, int $id, array $in) use (&$calls): array {
        $calls[] = [$type, $id, $in];

        return ['ok' => true];
    });
    $defs = Clinical::definitions();

    $created = $defs['create-clinical-resource']['execute'](['title' => 'T']);
    $updated = $defs['update-location']['execute'](['post_id' => '7', 'title' => 'U']);

    expect($created)->toBe(['ok' => true])
        ->and($updated)->toBe(['ok' => true])
        ->and($calls)->toBe([
            ['clinical-resource', 0, ['title' => 'T']],
            ['location', 7, ['post_id' => '7', 'title' => 'U']],
        ]);
});

it('defines link-content with its schema, requirements and callable', function (): void {
    clinical_site();

    $def = Clinical::definitions()['link-content'];
    $types = array_keys(Clinical_Types::types());

    expect($def['label'])->toBe('Link clinical content')
        ->and($def['description'])->toBe('Add or remove one relationship edge between two clinical records, e.g. provider→location, provider→expertise, expertise→condition, location→treatment. Almost every pair is two-way (Find-a-Doc for provider↔location and expertise↔expertise, ACF Extended for the rest), so linking one side updates the other; the mirrored flag in the response says which. Links to records that no longer exist are dropped, as the admin form does, and listed in dropped_missing.')
        ->and($def['input'])->toBe([
            'from' => ['type' => ['integer', 'string'], 'description' => 'Source post ID or title'],
            'from_type' => ['type' => 'string', 'enum' => $types],
            'to' => ['type' => ['integer', 'string']],
            'to_type' => ['type' => 'string', 'enum' => $types],
            'action' => ['type' => 'string', 'enum' => ['add', 'remove'], 'default' => 'add'],
        ])
        ->and($def['required'])->toBe(['from', 'from_type', 'to', 'to_type'])
        ->and($def['idempotent'])->toBeTrue()
        ->and($def['execute'])->toBe([Clinical::class, 'link_content']);
});

it('lets a user link from a type only when it exists and they hold its edit capability', function (): void {
    Functions\when('post_type_exists')->alias(static fn (string $type): bool => $type !== 'treatment');
    Functions\when('get_post_type_object')->alias(static fn (string $type): object => (object) ['cap' => (object) [
        'edit_posts' => 'edit_'.$type.'s',
        'publish_posts' => 'publish_'.$type.'s',
    ]]);
    Functions\when('is_post_type_hierarchical')->justReturn(false);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_providers' || $cap === 'edit_treatments');
    $permission = Clinical::definitions()['link-content']['permission'];

    expect($permission(['from_type' => 'provider']))->toBeTrue()
        ->and($permission(['from_type' => 'location']))->toBeFalse()
        ->and($permission(['from_type' => 'treatment']))->toBeFalse()
        ->and($permission([]))->toBeFalse();
});

/**
 * Runs Clinical::write() with every collaborator stubbed, and returns what the writer was given.
 *
 * @param  array<mixed>  $in
 * @param  array<mixed>|WP_Error  $result  what the writer returns
 * @return array{result: mixed, args: array<mixed>|null, meta: list<array<mixed>>}
 */
function clinical_write(string $type, int $post_id, array $in, array|WP_Error $result = ['post_id' => 5, 'warnings' => []], mixed $fwp = null): array
{
    $seen = ['args' => null, 'meta' => []];
    // Another test in the process may have defined FWP(), so it is stubbed to a plain return here.
    Functions\when('FWP')->justReturn($fwp);
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => $s === '' ? '' : 'S('.$s.')');
    Functions\when('sanitize_title')->alias(static fn (string $s): string => $s === '' ? '' : 'T('.$s.')');
    Functions\when('sanitize_textarea_field')->alias(static fn (string $s): string => $s === '' ? '' : 'A('.$s.')');
    Functions\when('post_type_supports')->alias(static fn (string $t, string $feature): bool => $t === 'expertise' && $feature === 'excerpt');
    Functions\when('update_post_meta')->alias(static function (int $id, string $key, mixed $value) use (&$seen): bool {
        $seen['meta'][] = [$id, $key, $value];

        return true;
    });
    Patchwork\redefine([Clinical_Types::class, 'rejected_fields'], static fn (string $t): array => ['rejected_'.$t]);
    Patchwork\redefine([Acf_Writer::class, 'write'], function (array $args) use (&$seen, $result) {
        $seen['args'] = $args;
        if (isset($args['after_save'])) {
            ($args['after_save'])(5);
        }

        return $result;
    });

    $out = Clinical::write($type, $post_id, $in);

    return ['result' => $out, 'args' => $seen['args'], 'meta' => $seen['meta']];
}

it('writes the plain post fields it was given, sanitized, and nothing else', function (): void {
    $r = clinical_write('expertise', 0, [
        'title' => 'Heart', 'slug' => 'heart-care', 'excerpt' => 'About hearts', 'menu_order' => '4',
    ]);

    expect($r['args']['post'])->toBe([
        'post_title' => 'S(Heart)',
        'post_name' => 'T(heart-care)',
        'post_excerpt' => 'A(About hearts)',
        'menu_order' => 4,
    ])
        ->and($r['args']['post_type'])->toBe('expertise')
        ->and($r['args']['post_id'])->toBe(0)
        ->and($r['args']['fields'])->toBe([])
        ->and($r['args']['dry_run'])->toBeFalse();
});

it('reads a title or slug of any scalar kind as text, and a non-text title as empty', function (): void {
    $r = clinical_write('condition', 0, ['title' => ['array'], 'slug' => 12]);

    expect($r['args']['post'])->toBe(['post_title' => '', 'post_name' => 'T(12)']);
});

it('keeps a menu order of zero and an empty title when they are supplied', function (): void {
    $r = clinical_write('condition', 0, ['menu_order' => 0, 'title' => '']);

    expect($r['args']['post'])->toBe(['post_title' => '', 'menu_order' => 0]);
});

it('ignores an excerpt for a type that does not support one', function (): void {
    $r = clinical_write('condition', 0, ['excerpt' => 'x']);

    expect($r['args']['post'])->toBe([]);
});

it('reads a non-text excerpt as empty', function (): void {
    $r = clinical_write('expertise', 0, ['excerpt' => ['a']]);

    expect($r['args']['post'])->toBe(['post_excerpt' => '']);
});

it('resolves a parent through the resolver for a type that takes one', function (): void {
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref) use (&$asked): int {
        $asked[] = [$types, $ref];

        return 77;
    });

    $r = clinical_write('condition', 0, ['parent' => 'Heart']);

    expect($r['args']['post'])->toBe(['post_parent' => 77])
        ->and($asked)->toBe([[['condition'], 'Heart']]);
});

it('returns the resolver error for a parent that does not resolve', function (): void {
    $error = new WP_Error('uamswp_no_post', 'No post.');
    Patchwork\redefine([Reference_Resolver::class, 'post'], function () use ($error): WP_Error {
        return $error;
    });

    $r = clinical_write('condition', 0, ['parent' => 'Missing']);

    expect($r['result'])->toBe($error)->and($r['args'])->toBeNull();
});

it('never resolves a parent for a type that has none', function (): void {
    $asked = 0;
    Patchwork\redefine([Reference_Resolver::class, 'post'], function () use (&$asked): int {
        $asked++;

        return 1;
    });

    $r = clinical_write('location', 0, ['parent' => 3]);

    expect($asked)->toBe(0)->and($r['args']['post'])->toBe([]);
});

it('sets the featured image from the resolved attachment', function (): void {
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function (mixed $ref) use (&$asked): int {
        $asked[] = $ref;

        return 31;
    });

    $r = clinical_write('condition', 0, ['featured_image' => 'photo.jpg']);

    expect($r['args']['post'])->toBe(['meta_input' => ['_thumbnail_id' => 31]])
        ->and($asked)->toBe(['photo.jpg']);
});

it('returns the resolver error for a featured image that does not resolve', function (): void {
    $error = new WP_Error('uamswp_no_attachment', 'No attachment.');
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function () use ($error): WP_Error {
        return $error;
    });

    $r = clinical_write('condition', 0, ['featured_image' => 'gone']);

    expect($r['result'])->toBe($error)->and($r['args'])->toBeNull();
});

it('does not resolve an empty featured image', function (): void {
    $asked = 0;
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function () use (&$asked): int {
        $asked++;

        return 1;
    });

    $r = clinical_write('condition', 0, ['featured_image' => '']);

    expect($asked)->toBe(0)->and($r['args']['post'])->toBe([]);
});

it('passes the fields, the rejected names, the form posts and the dry run flag to the writer', function (): void {
    $r = clinical_write('provider', 9, ['fields' => ['physician_title' => 'Dr'], 'dry_run' => true]);

    expect($r['args']['post_id'])->toBe(9)
        ->and($r['args']['fields'])->toBe(['physician_title' => 'Dr'])
        ->and($r['args']['reject'])->toBe(['rejected_provider'])
        ->and($r['args']['always_post'])->toBe(Clinical_Types::types()['provider']['form_posts'])
        ->and($r['args']['dry_run'])->toBeTrue();
});

it('has no form posts to force for a type that lists none', function (): void {
    $r = clinical_write('condition', 0, []);

    expect($r['args']['always_post'])->toBe([]);
});

it('warns about each high-visibility field the write supplies', function (): void {
    $r = clinical_write('location', 3, ['fields' => ['location_closing' => 'x', 'location_name' => 'y', 'location_hidden' => '1']]);

    expect($r['result']['warnings'])->toBe([
        'High-visibility field changed: location_closing. Confirm with the location owner before publishing.',
        'High-visibility field changed: location_hidden. Confirm with the location owner before publishing.',
    ]);
});

it('warns for a high-visibility field whose value is empty, and keeps the writer warnings first', function (): void {
    $r = clinical_write('location', 3, ['fields' => ['location_closing' => null]], ['post_id' => 3, 'warnings' => ['from writer']]);

    expect($r['result']['warnings'])->toBe([
        'from writer',
        'High-visibility field changed: location_closing. Confirm with the location owner before publishing.',
    ]);
});

it('adds no warning for a type with none configured', function (): void {
    $r = clinical_write('condition', 3, ['fields' => ['location_closing' => 'x']]);

    expect($r['result']['warnings'])->toBe([]);
});

it('returns a writer error untouched', function (): void {
    $error = new WP_Error('uamswp_invalid', 'Bad.');

    $r = clinical_write('condition', 3, [], $error);

    expect($r['result'])->toBe($error);
});

it('reads the writer result as it is when it has no warnings key', function (): void {
    $r = clinical_write('condition', 3, [], ['post_id' => 3]);

    expect($r['result'])->toBe(['post_id' => 3, 'warnings' => []]);
});

it('stores the client token on the saved post, after sanitizing it', function (): void {
    Functions\when('get_posts')->justReturn([]);

    $r = clinical_write('condition', 0, ['client_token' => 'tok-1']);

    expect($r['meta'])->toBe([[5, '_uamswp_mcp_client_token', 'S(tok-1)']]);
});

it('stores no token meta when no token was given', function (): void {
    $r = clinical_write('condition', 3, ['client_token' => '']);

    expect($r['meta'])->toBe([]);
});

it('reads a non-text client token as empty and stores nothing', function (): void {
    Functions\when('get_posts')->justReturn([]);

    $r = clinical_write('condition', 0, ['client_token' => ['x']]);

    expect($r['meta'])->toBe([]);
});

/** A FacetWP indexer that records the posts it is asked to index. */
function clinical_indexer(): object
{
    return new class
    {
        /** @var list<int> */
        public array $indexed = [];

        public function index(int $id): void
        {
            $this->indexed[] = $id;
        }
    };
}

it('asks FacetWP to index the saved post', function (): void {
    $indexer = clinical_indexer();

    clinical_write('condition', 3, [], ['post_id' => 5, 'warnings' => []], (object) ['indexer' => $indexer]);

    expect($indexer->indexed)->toBe([5]);
});

it('leaves FacetWP alone when it is not an object or has no indexer', function (): void {
    $indexer = clinical_indexer();
    clinical_write('condition', 3, []);

    $r = clinical_write('condition', 3, [], ['post_id' => 5, 'warnings' => []], (object) ['other' => $indexer]);

    expect($indexer->indexed)->toBe([])->and($r['result'])->toBe(['post_id' => 5, 'warnings' => []]);
});

it('looks a new post up by its client token and replays the match', function (): void {
    $query = null;
    Functions\when('get_posts')->alias(static function (array $q) use (&$query): array {
        $query = $q;

        return [41];
    });
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): array => ['post_id' => $id, 'title' => 'Found']);

    $r = clinical_write('treatment', 0, ['client_token' => ' tok ']);

    expect($r['result'])->toBe(['post_id' => 41, 'title' => 'Found', 'idempotent_replay' => true])
        ->and($r['args'])->toBeNull()
        ->and($query)->toBe([
            'post_type' => 'treatment',
            'post_status' => 'any',
            'meta_key' => '_uamswp_mcp_client_token',
            'meta_value' => 'S( tok )',
            'fields' => 'ids',
            'posts_per_page' => 1,
        ]);
});

it('replays an unreadable match as an empty record', function (): void {
    Functions\when('get_posts')->justReturn([41]);
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): array => []);

    $r = clinical_write('treatment', 0, ['client_token' => 'tok']);

    expect($r['result'])->toBe(['idempotent_replay' => true]);
});

it('writes when the client token matches nothing', function (): void {
    Functions\when('get_posts')->justReturn([]);

    $r = clinical_write('treatment', 0, ['client_token' => 'tok']);

    expect($r['args'])->not->toBeNull();
});

it('does not look a token up for an update, or when none was sent', function (): void {
    $asked = 0;
    Functions\when('get_posts')->alias(static function () use (&$asked): array {
        $asked++;

        return [41];
    });

    $update = clinical_write('treatment', 8, ['client_token' => 'tok']);
    $none = clinical_write('treatment', 0, []);

    expect($asked)->toBe(0)->and($update['args'])->not->toBeNull()->and($none['args'])->not->toBeNull();
});

/**
 * Runs Clinical::link_content() with the resolver, the schema and the writer stubbed.
 *
 * @param  array<string, mixed>  $in
 * @param  array<string, array<string, mixed>>  $defs  Acf_Schema::fields_for() for the source type
 * @param  list<int|string>  $current  what get_field() holds now
 * @return array{result: mixed, args: array<mixed>|null, field_reads: list<array<mixed>>}
 */
function clinical_link(array $in, array $defs, mixed $current = [], ?WP_Error $write_error = null, bool $can_edit = true): array
{
    $seen = ['args' => null, 'field_reads' => [], 'fields_for' => []];
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref): int {
        return $types === ['provider'] ? 10 : 20;
    });
    Functions\when('current_user_can')->alias(static fn (string $cap, int $id = 0): bool => $cap === 'edit_post' && $id === 10 && $can_edit);
    Patchwork\redefine([Clinical_Types::class, 'rejected_fields'], static fn (string $t): array => ['rejected_'.$t]);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static function (array $location) use (&$seen, $defs): array {
        $seen['fields_for'][] = $location;

        return $defs;
    });
    Functions\when('get_field')->alias(static function (string $key, int $id, bool $format) use (&$seen, $current): mixed {
        $seen['field_reads'][] = [$key, $id, $format];

        return $current;
    });
    Functions\when('get_post_type')->alias(static fn (int $id): string|false => $id === 99 ? false : 'location');
    Functions\when('get_the_title')->alias(static fn (int $id): string => 'Title '.$id);
    Patchwork\redefine([Acf_Writer::class, 'write'], function (array $args) use (&$seen, $write_error) {
        $seen['args'] = $args;

        return $write_error ?? ['post_id' => 10];
    });

    return ['result' => Clinical::link_content($in), 'args' => $seen['args'], 'field_reads' => $seen['field_reads'], 'fields_for' => $seen['fields_for']];
}

/**
 * The relationship field of a provider that links to locations.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, array<string, mixed>>
 */
function clinical_rel(array $extra = []): array
{
    return ['physician_locations' => ['key' => 'field_pl', 'type' => 'relationship', 'name' => 'physician_locations'] + $extra];
}

it('refuses a pair of types with no relationship field', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'provider', 'from' => 1, 'to' => 2], []);

    expect($r['result'])->toBeInstanceOf(WP_Error::class)
        ->and($r['result']->get_error_code())->toBe('uamswp_no_edge')
        ->and($r['result']->get_error_message())->toBe('No relationship field from provider to provider.');
});

it('returns the resolver error for either end that does not resolve', function (): void {
    $error = new WP_Error('uamswp_no_post', 'No post.');
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types) use ($error): int|WP_Error {
        return $types === ['provider'] ? 10 : $error;
    });

    $to_missing = Clinical::link_content(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2]);

    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types) use ($error): int|WP_Error {
        return $types === ['provider'] ? $error : 20;
    });
    $from_missing = Clinical::link_content(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2]);

    expect($to_missing)->toBe($error)->and($from_missing)->toBe($error);
});

it('resolves each end among its own type', function (): void {
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref) use (&$asked): int {
        $asked[] = [$types, $ref];

        return count($asked) * 10;
    });
    Functions\when('current_user_can')->justReturn(false);

    Clinical::link_content(['from_type' => 'provider', 'to_type' => 'location', 'from' => 'Dr Who', 'to' => 'Main']);

    expect($asked)->toBe([[['provider'], 'Dr Who'], [['location'], 'Main']]);
});

it('refuses a user who cannot edit the source record', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), [], null, false);

    expect($r['result']->get_error_code())->toBe('uamswp_forbidden')
        ->and($r['result']->get_error_message())->toBe('You cannot edit the source record.')
        ->and($r['result']->get_error_data())->toBe(['status' => 403])
        ->and($r['args'])->toBeNull();
});

it('refuses a source type that does not define the relationship field', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], []);

    expect($r['result']->get_error_code())->toBe('uamswp_no_field')
        ->and($r['result']->get_error_message())->toBe('Field physician_locations is not defined on provider.');
});

it('adds the target to the links the field already holds, once', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), ['5', 6, 20]);

    expect($r['args'])->toBe([
        'post_type' => 'provider',
        'post_id' => 10,
        'post' => [],
        'fields' => ['physician_locations' => [5, 6, 20]],
        'reject' => ['rejected_provider'],
        'dry_run' => false,
    ])
        ->and($r['field_reads'])->toBe([['field_pl', 10, false]])
        ->and($r['result']['now_linked_to'])->toBe([5, 6, 20]);
});

it('removes the target from the links the field holds', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2, 'action' => 'remove'], clinical_rel(), [5, 20, 6]);

    expect($r['args']['fields'])->toBe(['physician_locations' => [5, 6]])
        ->and($r['result']['action'])->toBe('remove')
        ->and($r['result']['now_linked_to'])->toBe([5, 6]);
});

it('treats an unknown action as adding, and reports add by default', function (): void {
    $default = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), [5]);
    $odd = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2, 'action' => 'nonsense'], clinical_rel(), [5]);

    expect($default['result']['action'])->toBe('add')
        ->and($default['result']['now_linked_to'])->toBe([5, 20])
        ->and($odd['result']['action'])->toBe('nonsense')
        ->and($odd['result']['now_linked_to'])->toBe([5, 20]);
});

it('drops links to posts that no longer exist, and says which', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), [5, 99, 0, 6]);

    expect($r['args']['fields'])->toBe(['physician_locations' => [5, 6, 20]])
        ->and($r['result']['dropped_missing'])->toBe([99]);
});

it('reads a field value that is not a list of ids as no links', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), ['']);

    expect($r['args']['fields'])->toBe(['physician_locations' => [20]]);
});

it('sets a single-value field to the one link, or to an empty string when none remain', function (): void {
    $single = ['physician_locations' => ['key' => 'field_pl', 'type' => 'post_object', 'name' => 'physician_locations']];

    $add = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], $single, []);
    $remove = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2, 'action' => 'remove'], $single, [20]);

    expect($add['args']['fields'])->toBe(['physician_locations' => 20])
        ->and($remove['args']['fields'])->toBe(['physician_locations' => '']);
});

it('keeps a list for a multiple-choice field of another type', function (): void {
    $multiple = clinical_rel(['multiple' => 1]);
    $multiple['physician_locations']['type'] = 'select';

    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], $multiple, [5]);

    expect($r['args']['fields'])->toBe(['physician_locations' => [5, 20]]);
});

it('returns the writer error', function (): void {
    $error = new WP_Error('uamswp_invalid', 'Bad.');

    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), [], $error);

    expect($r['result'])->toBe($error);
});

it('reports what was linked, whether it mirrors, and the dry run flag', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2, 'dry_run' => true], clinical_rel(), [5]);

    expect($r['result'])->toBe([
        'from' => ['id' => 10, 'title' => 'Title 10', 'field' => 'physician_locations'],
        'to' => ['id' => 20, 'title' => 'Title 20'],
        'action' => 'add',
        'now_linked_to' => [5, 20],
        'dropped_missing' => [],
        'mirrored' => true,
        'note' => 'Saving this side also updates the other record.',
        'dry_run' => true,
    ])
        ->and($r['args']['dry_run'])->toBeTrue();
});

it('says a field that does not mirror needs the reverse link', function (): void {
    $edge = Clinical_Types::edge_fields()['condition']['treatment'];
    $defs = [$edge => ['key' => 'field_ct', 'type' => 'relationship', 'name' => $edge]];
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types): int {
        return 10;
    });
    Functions\when('current_user_can')->justReturn(true);
    Patchwork\redefine([Clinical_Types::class, 'rejected_fields'], static fn (string $t): array => []);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $location): array => $defs);
    Functions\when('get_field')->justReturn([]);
    Functions\when('get_the_title')->justReturn('t');
    Patchwork\redefine([Acf_Writer::class, 'write'], function (array $args): array {
        return ['post_id' => 10];
    });

    $out = Clinical::link_content(['from_type' => 'condition', 'to_type' => 'treatment', 'from' => 1, 'to' => 2]);

    expect($out['mirrored'])->toBeFalse()
        ->and($out['note'])->toBe('Not two-way; call link-content again from the other side if the reverse field should show it.');
});

it('asks for the fields of the source type', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), []);

    expect($r['fields_for'])->toBe([['post_type' => 'provider']]);
});

it('reads a field with no value, which ACF reports as false, as no links', function (): void {
    $r = clinical_link(['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2], clinical_rel(), false);

    expect($r['args']['fields'])->toBe(['physician_locations' => [20]]);
});

it('keeps the links in order and without gaps whether the target is added or removed', function (): void {
    $in = ['from_type' => 'provider', 'to_type' => 'location', 'from' => 1, 'to' => 2];
    $duplicated = clinical_link($in, clinical_rel(), [5, 5, 6]);
    $middle = clinical_link($in + ['action' => 'remove'], clinical_rel(), [5, 20, 6]);
    $missing = clinical_link($in + ['action' => 'remove'], clinical_rel(), [99, 5, 20, 6]);

    expect($duplicated['args']['fields'])->toBe(['physician_locations' => [5, 6, 20]])
        ->and($middle['args']['fields'])->toBe(['physician_locations' => [5, 6]])
        ->and($missing['args']['fields'])->toBe(['physician_locations' => [5, 6]]);
});

it('lets a user link only from a source type that was named and exists', function (): void {
    Functions\when('post_type_exists')->alias(static fn (string $type): bool => $type !== '');
    Functions\when('get_post_type_object')->justReturn(null);
    Functions\when('is_post_type_hierarchical')->justReturn(false);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_posts');
    $permission = Clinical::definitions()['link-content']['permission'];

    expect($permission([]))->toBeFalse()->and($permission(['from_type' => 'provider']))->toBeTrue();
});

it('takes a single field value as a list of one, and replays an unreadable match as an error record', function (): void {
    Functions\when('get_posts')->justReturn([41]);
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): WP_Error => new WP_Error('uamswp_no_post', 'Gone.'));

    $replay = clinical_write('treatment', 0, ['client_token' => 'tok']);
    $fields = clinical_write('treatment', 0, ['fields' => 'x']);

    expect($replay['result']['idempotent_replay'])->toBeTrue()
        ->and($fields['args']['fields'])->toBe(['x']);
});

it('falls back to the generic edit and publish capabilities when the post type object is missing', function (): void {
    Functions\when('get_post_type_object')->justReturn(null);

    $caps = (new ReflectionMethod(Clinical::class, 'caps'))->invoke(null, 'provider');

    expect($caps)->toBe(['edit' => 'edit_posts', 'publish' => 'publish_posts']);
});
