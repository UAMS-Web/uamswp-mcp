<?php

/**
 * Discovery: the read-only abilities, with every WordPress function a Brain Monkey stub and every
 * service redefined, so each test pins what Discovery itself decides.
 *
 * The definitions are pinned against tests/Unit/fixtures/discovery-definitions.json.
 *
 * @see includes/abilities/class-discovery.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Plain_Search;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Review_Queue;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpPostStandIn.php';
require_once __DIR__.'/../Support/WpQueryStandIn.php';

if (! class_exists('WP_Block_Type_Registry')) {
    /** The registry of block names, holding whatever a test sets in $names. */
    final class WP_Block_Type_Registry
    {
        /** @var list<string> */
        public static array $names = [];

        public static function get_instance(): self
        {
            return new self;
        }

        public function is_registered(string $name): bool
        {
            return in_array($name, self::$names, true);
        }
    }
}

afterEach(function (): void {
    WP_Block_Type_Registry::$names = [];
    if (class_exists('MKB_Options')) {
        MKB_Options::$options = [];
    }
});

/**
 * @param  array<mixed>  $value
 * @return array<mixed>
 */
function discovery_mark(array $value): array
{
    $out = [];
    foreach ($value as $key => $item) {
        if ($item instanceof Closure) {
            $out[$key] = '__closure__';
        } elseif (is_array($item) && count($item) === 2 && is_string($item[0] ?? null) && is_string($item[1] ?? null) && class_exists($item[0]) && method_exists($item[0], $item[1])) {
            $out[$key] = '__callable__:'.$item[0].'::'.$item[1];
        } elseif (is_array($item)) {
            $out[$key] = discovery_mark($item);
        } else {
            $out[$key] = $item;
        }
    }

    return $out;
}

it('defines the discovery abilities as they were pinned', function (): void {
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => ['publish', 'draft']);
    $pinned = json_decode((string) file_get_contents(__DIR__.'/fixtures/discovery-definitions.json'), true);

    expect(discovery_mark(Discovery::definitions()))->toBe($pinned);
});

it('lets a user list modules pages only with edit_pages, and the audit only with manage_options', function (): void {
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => []);
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap) use (&$asked): bool {
        $asked[] = $cap;

        return true;
    });
    $defs = Discovery::definitions();

    $defs['list-modules-pages']['permission']();
    $defs['list-audit']['permission']();

    expect($asked)->toBe(['edit_pages', 'manage_options']);
});

it('reads a change through the review queue, by its number, and defaults a missing number to zero', function (): void {
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => []);
    $asked = [];
    Patchwork\redefine([Review_Queue::class, 'may_read'], static function (int $id) use (&$asked): bool {
        $asked[] = $id;

        return true;
    });
    $permission = Discovery::definitions()['get-change']['permission'];

    $permission(['change_id' => '12']);
    $permission([]);

    expect($asked)->toBe([12, 0]);
});

it('returns the change summary, or an error naming the change when there is none', function (): void {
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => []);
    Patchwork\redefine([Review_Queue::class, 'summary'], static fn (int $id): ?array => $id === 4 ? ['id' => 4] : null);
    $execute = Discovery::definitions()['get-change']['execute'];

    $found = $execute(['change_id' => '4']);
    $missing = $execute(['change_id' => 9]);

    expect($found)->toBe(['id' => 4])
        ->and($missing)->toBeInstanceOf(WP_Error::class)
        ->and($missing->get_error_code())->toBe('uamswp_change')
        ->and($missing->get_error_message())->toBe('There is no change #9.');
});

it('lists the audit log with the limit asked for, or fifty', function (): void {
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => []);
    $limits = [];
    Patchwork\redefine([Audit_Log::class, 'recent'], static function (int $limit) use (&$limits): array {
        $limits[] = $limit;

        return [['row' => $limit]];
    });
    $execute = Discovery::definitions()['list-audit']['execute'];

    $asked = $execute(['limit' => '7']);
    $default = $execute([]);

    expect($asked)->toBe(['rows' => [['row' => 7]]])
        ->and($default)->toBe(['rows' => [['row' => 50]]])
        ->and($limits)->toBe([7, 50]);
});

/**
 * Stubs describe_site() and runs it. $acf false leaves ACF out, $theme_templates false leaves wp_get_theme out.
 *
 * @return array<mixed>
 */
function discovery_describe(bool $acf = true, array $integrations = [], array $caps = [], array $empty_options = ['uamswp_institute']): array
{
    $plugin = new Plugin;
    $reflection = new ReflectionProperty(Plugin::class, 'instance');
    $reflection->setValue(null, $plugin);
    Patchwork\redefine([Plugin::class, 'integration'], fn (string $name): bool => $integrations[$name] ?? false);
    Patchwork\redefine([Registry::class, 'active_categories'], static fn (): array => ['discovery', 'content']);
    Patchwork\redefine([Block_Compiler::class, 'acf_block_names'], static fn (): array => ['cta', 'action-bar']);
    if ($acf) {
        Functions\when('get_field')->alias(static fn (string $name, string $where): string => in_array($name, $empty_options, true) ? '' : $where.':'.$name);
        Functions\when('acf_get_setting')->alias(static fn (string $s): string => 'acf-'.$s);
    }

    $theme = new class
    {
        public function get(string $key): string
        {
            return $key === 'Name' ? 'UAMS 2020' : '2.5';
        }

        /** @return array<string, string> */
        public function get_page_templates(mixed $post, string $type): array
        {
            return $post === null && $type === 'page' ? ['templates/marketing.php' => 'Marketing'] : [];
        }
    };
    Functions\when('wp_get_theme')->justReturn($theme);
    Functions\when('wp_get_current_user')->justReturn((object) ['ID' => 3, 'user_login' => 'jo', 'roles' => ['editor']]);
    Functions\when('get_bloginfo')->alias(static fn (string $k): string => 'info-'.$k);
    Functions\when('home_url')->justReturn('https://x.test');
    Functions\when('get_current_blog_id')->justReturn(2);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $caps[$cap] ?? false);

    return Discovery::describe_site();
}

afterEach(function (): void {
    (new ReflectionProperty(Plugin::class, 'instance'))->setValue(null, null);
});

it('describes the site, its theme, integrations, categories, templates and blocks', function (): void {
    $out = discovery_describe(true, ['clinical' => true, 'kb' => false, 'people' => true]);

    expect($out['site'])->toBe([
        'name' => 'info-name',
        'url' => 'https://x.test',
        'blog_id' => 2,
        'theme' => 'UAMS 2020 2.5',
        'wp' => 'info-version',
        'acf' => 'acf-version',
    ])
        ->and($out['theme_options'])->toBe([
            'uamswp_template' => 'option:uamswp_template',
            'uamswp_location' => 'option:uamswp_location',
            'uamswp_uams_subsite' => 'option:uamswp_uams_subsite',
            'uamswp_uamshealth_subsite' => 'option:uamswp_uamshealth_subsite',
        ])
        ->and($out['integrations'])->toBe(['clinical' => true, 'kb' => false, 'people' => true])
        ->and($out['categories'])->toBe(['discovery', 'content'])
        ->and($out['page_templates'])->toBe(['default' => 'Default (Gutenberg)', 'templates/marketing.php' => 'Marketing'])
        ->and($out['acf_blocks'])->toBe(['cta', 'action-bar'])
        ->and($out['user']['id'])->toBe(3)
        ->and($out['user']['login'])->toBe('jo')
        ->and($out['user']['roles'])->toBe(['editor']);
});

it('reports each capability of the current user', function (): void {
    $out = discovery_describe(true, [], ['edit_pages' => true, 'manage_options' => true]);

    expect($out['user']['can'])->toBe([
        'edit_pages' => true,
        'publish_pages' => false,
        'publish_posts' => false,
        'upload_files' => false,
        'edit_physicians' => false,
        'publish_physicians' => false,
        'edit_locations' => false,
        'publish_locations' => false,
        'manage_options' => true,
    ]);
});

it('states the rules, led by the review hold', function (): void {
    $out = discovery_describe();

    expect($out['rules'])->toBe([
        'Writes default to draft. Publishing requires set-status with confirm: true and the publish capability.',
        Review_Queue::HOLD_RULE,
        'Derived fields (provider full name, region, portal, location parent, excerpts, spotlight titles) are computed on save and rejected as input.',
        'Pages on templates/modules.php are read-only.',
        'Images must be sideloaded with media-from-url (alt text required) before being referenced.',
    ]);
});

/** A post type object as get_post_types() returns one. */
function discovery_type(string $name, string $label = 'Label', bool|int $hierarchical = false): object
{
    return (object) [
        'name' => $name,
        'labels' => (object) ['name' => $label],
        'hierarchical' => $hierarchical,
        'cap' => (object) ['edit_posts' => 'edit_'.$name, 'publish_posts' => 'publish_'.$name],
    ];
}

it('lists each content type with its supports, taxonomies, rights and abilities, skipping the internal ones', function (): void {
    $asked = null;
    Functions\when('get_post_types')->alias(static function (array $args, string $output) use (&$asked): array {
        $asked = [$args, $output];

        return [
            discovery_type('attachment'),
            discovery_type('page', 'Pages', 1),
            discovery_type('post', 'Posts'),
            discovery_type('provider', 'Providers'),
            discovery_type('location'),
            discovery_type('expertise'),
            discovery_type('condition'),
            discovery_type('treatment'),
            discovery_type('clinical-resource'),
            discovery_type('uamspeople'),
            discovery_type('mkb_faq'),
            discovery_type('other'),
            ...array_map(static fn (string $n): object => discovery_type($n), ['attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'wp_global_styles', 'mkb_feedback']),
        ];
    });
    Functions\when('get_all_post_type_supports')->justReturn(['title' => true, 'editor' => false, 'excerpt' => true]);
    Functions\when('get_object_taxonomies')->alias(static fn (string $t): array => ['tax-'.$t]);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_page' ? false : str_starts_with($cap, 'edit_'));

    $types = Discovery::list_content_types()['post_types'];

    expect($asked)->toBe([['show_ui' => true], 'objects'])
        ->and(array_keys($types))->toBe(['page', 'post', 'provider', 'location', 'expertise', 'condition', 'treatment', 'clinical-resource', 'uamspeople', 'mkb_faq', 'other'])
        ->and($types['page'])->toBe([
            'label' => 'Pages',
            'hierarchical' => true,
            'supports' => ['title', 'excerpt'],
            'taxonomies' => ['tax-page'],
            'can_edit' => false,
            'can_publish' => false,
            'cap_family' => 'edit_page',
            'abilities' => ['create-page', 'update-page'],
        ])
        ->and($types['post']['hierarchical'])->toBeFalse()
        ->and($types['post']['can_edit'])->toBeTrue()
        ->and($types['post']['abilities'])->toBe(['create-post', 'update-post'])
        ->and($types['provider']['abilities'])->toBe(['create-provider', 'update-provider'])
        ->and($types['location']['abilities'])->toBe(['create-location', 'update-location'])
        ->and($types['expertise']['abilities'])->toBe(['create-expertise', 'update-expertise'])
        ->and($types['condition']['abilities'])->toBe(['create-condition', 'update-condition'])
        ->and($types['treatment']['abilities'])->toBe(['create-treatment', 'update-treatment'])
        ->and($types['clinical-resource']['abilities'])->toBe(['create-clinical-resource', 'update-clinical-resource'])
        ->and($types['uamspeople']['abilities'])->toBe(['create-person', 'update-person'])
        ->and($types['mkb_faq']['abilities'])->toBe(['create-faq'])
        ->and($types['other']['abilities'])->toBe([]);
});

it('refuses a block that is not registered, naming those that are', function (): void {
    Patchwork\redefine([Block_Compiler::class, 'acf_block_names'], static fn (): array => ['cta', 'hero']);

    $out = Discovery::get_schema(['block' => 'nope']);

    expect($out->get_error_code())->toBe('uamswp_no_block')
        ->and($out->get_error_message())->toBe('Unknown block. Registered: cta, hero');
});

it('returns the schema of a block, with or without the acf prefix', function (): void {
    WP_Block_Type_Registry::$names = ['acf/cta'];
    $asked = [];
    Patchwork\redefine([Acf_Schema::class, 'json_schema'], static function (array $loc) use (&$asked): array {
        $asked[] = $loc;

        return ['schema' => true];
    });

    $bare = Discovery::get_schema(['block' => 'cta']);
    $prefixed = Discovery::get_schema(['block' => 'acf/cta']);

    expect($bare)->toBe([
        'block' => 'acf/cta',
        'schema' => ['schema' => true],
        'usage' => 'Section spec: {"type": "cta", "fields": {...}}',
    ])
        ->and($prefixed)->toBe($bare)
        ->and($asked)->toBe([['block' => 'acf/cta'], ['block' => 'acf/cta']]);
});

it('prefers a block to a taxonomy when both are given, and a taxonomy to a post type', function (): void {
    WP_Block_Type_Registry::$names = ['acf/cta'];
    Patchwork\redefine([Acf_Schema::class, 'json_schema'], static fn (array $loc): array => $loc);
    Functions\when('get_taxonomy')->justReturn((object) ['label' => 'L', 'hierarchical' => false, 'object_type' => ['page']]);

    $both = Discovery::get_schema(['block' => 'cta', 'taxonomy' => 'building']);
    $tax = Discovery::get_schema(['block' => '', 'taxonomy' => 'building', 'post_type' => 'page']);

    expect($both['block'])->toBe('acf/cta')->and($tax['taxonomy'])->toBe('building');
});

it('returns the schema of a taxonomy, or an error for one that is not registered', function (): void {
    Patchwork\redefine([Acf_Schema::class, 'json_schema'], static fn (array $loc): array => ['for' => $loc]);
    Functions\when('get_taxonomy')->alias(static fn (string $t): object|false => $t === 'building' ? (object) ['label' => 'Building', 'hierarchical' => 1, 'object_type' => ['location']] : false);

    $found = Discovery::get_schema(['taxonomy' => 'building']);
    $missing = Discovery::get_schema(['taxonomy' => 'zzz']);

    expect($found)->toBe([
        'taxonomy' => 'building',
        'label' => 'Building',
        'hierarchical' => true,
        'post_types' => ['location'],
        'term_fields' => ['for' => ['taxonomy' => 'building']],
    ])
        ->and($missing->get_error_code())->toBe('uamswp_no_taxonomy')
        ->and($missing->get_error_message())->toBe('Taxonomy zzz is not registered.');
});

/**
 * Stubs for the post type branch of get_schema().
 *
 * @param  array<string, array<mixed>>  $fields  what Acf_Schema::fields_for returns
 */
function discovery_post_type_schema(array $fields = []): void
{
    Functions\when('post_type_exists')->alias(static fn (string $t): bool => $t !== 'zzz');
    Patchwork\redefine([Clinical_Types::class, 'rejected_fields'], static fn (string $t): array => ['rej_'.$t]);
    Patchwork\redefine([Clinical_Types::class, 'load_bearing_slugs'], static fn (string $t): array => ['slug_'.$t]);
    Patchwork\redefine([Acf_Schema::class, 'deprecated_names'], static fn (array $loc): array => ['old_'.$loc['post_type']]);
    Patchwork\redefine([Acf_Schema::class, 'json_schema'], static fn (array $loc, array $exclude = []): array => ['loc' => $loc, 'exclude' => $exclude]);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static function (array $loc) use ($fields): array {
        $GLOBALS['discovery_fields_for'][] = $loc;

        return $fields;
    });
    Functions\when('get_post_type_object')->justReturn(null);
    Functions\when('post_type_supports')->justReturn(false);
}

it('returns the schema of a post type, defaulting to page', function (): void {
    discovery_post_type_schema();

    $out = Discovery::get_schema(['post_type' => 'provider']);
    $default = Discovery::get_schema([]);

    expect($out)->toBe([
        'post_type' => 'provider',
        'post_fields' => [
            'title' => ['type' => 'string'],
            'slug' => ['type' => 'string', 'description' => 'Optional; derived from title when omitted.'],
            'status' => ['type' => 'string', 'enum' => ['draft', 'pending'], 'default' => 'draft', 'description' => 'Publishing happens through set-status.'],
        ],
        'fields' => ['loc' => ['post_type' => 'provider'], 'exclude' => ['rej_provider', 'old_provider']],
        'derived_readonly' => ['rej_provider'],
        'deprecated_hidden' => ['old_provider'],
        'conditional_logic' => [],
        'load_bearing_slugs' => ['slug_provider'],
    ])
        ->and($default['post_type'])->toBe('page');
});

it('refuses a post type that is not registered', function (): void {
    discovery_post_type_schema();

    $out = Discovery::get_schema(['post_type' => 'zzz']);

    expect($out->get_error_code())->toBe('uamswp_no_type')
        ->and($out->get_error_message())->toBe('Post type zzz is not registered.');
});

it('describes the conditional logic of each field that has some', function (): void {
    discovery_post_type_schema([
        'a' => ['conditional_logic' => [[['field' => 'f1', 'operator' => '!=', 'value' => 'x'], ['field' => 'f2']], [['field' => 'f3', 'operator' => '==', 'value' => 'y']]]],
        'b' => ['conditional_logic' => 0],
        'c' => [],
        'd' => ['conditional_logic' => 'not an array'],
    ]);
    Functions\when('acf_get_field')->alias(static fn (string $key): array|false => $key === 'f1' ? ['name' => 'first'] : false);

    $out = Discovery::get_schema(['post_type' => 'page']);

    expect($out['conditional_logic'])->toBe(['a' => ['required_when' => 'first != x AND f2 ==  OR f3 == y']]);
});

it('falls back to the raw key for a condition on a field ACF does not know', function (): void {
    discovery_post_type_schema([
        'a' => ['conditional_logic' => [[['operator' => '==']]]],
    ]);
    Functions\when('acf_get_field')->justReturn(false);

    $out = Discovery::get_schema(['post_type' => 'page']);

    expect($out['conditional_logic'])->toBe(['a' => ['required_when' => '? == ']]);
});

it('describes the post fields a type supports', function (): void {
    Functions\when('get_post_type_object')->justReturn((object) ['hierarchical' => true]);
    Functions\when('post_type_supports')->alias(static fn (string $t, string $f): bool => in_array($f, ['excerpt', 'page-attributes', 'thumbnail'], true));

    $all = Discovery::post_fields_schema('page');

    Functions\when('get_post_type_object')->justReturn((object) ['hierarchical' => false]);
    Functions\when('post_type_supports')->justReturn(false);
    $none = Discovery::post_fields_schema('post');
    Functions\when('get_post_type_object')->justReturn(null);
    $unregistered = Discovery::post_fields_schema('x');

    expect(array_keys($all))->toBe(['title', 'slug', 'status', 'excerpt', 'parent', 'menu_order', 'featured_image'])
        ->and($all['excerpt'])->toBe(['type' => 'string'])
        ->and($all['parent'])->toBe(['type' => ['integer', 'string'], 'description' => 'Parent ID, slug, or title.'])
        ->and($all['menu_order'])->toBe(['type' => 'integer'])
        ->and($all['featured_image'])->toBe(['type' => ['integer', 'string'], 'description' => 'Attachment ID or media-library URL.'])
        ->and(array_keys($none))->toBe(['title', 'slug', 'status'])
        ->and(array_keys($unregistered))->toBe(['title', 'slug', 'status']);
});

it('asks for supports on the type it was given', function (): void {
    Functions\when('get_post_type_object')->justReturn(null);
    $asked = [];
    Functions\when('post_type_supports')->alias(static function (string $t, string $f) use (&$asked): bool {
        $asked[] = [$t, $f];

        return false;
    });

    Discovery::post_fields_schema('thing');

    expect($asked)->toBe([['thing', 'excerpt'], ['thing', 'page-attributes'], ['thing', 'thumbnail']]);
});

it('refuses terms of a taxonomy that is not registered', function (): void {
    Functions\when('taxonomy_exists')->justReturn(false);

    $out = Discovery::list_terms(['taxonomy' => 'zzz']);

    expect($out->get_error_code())->toBe('uamswp_no_taxonomy')
        ->and($out->get_error_message())->toBe('Taxonomy zzz is not registered on this site.');
});

it('lists terms with the search, the limit capped at a thousand, and the default of two hundred', function (): void {
    Functions\when('taxonomy_exists')->justReturn(true);
    $args = [];
    Functions\when('get_terms')->alias(static function (array $a) use (&$args): array {
        $args[] = $a;

        return [(object) ['term_id' => 1, 'name' => 'N', 'slug' => 's', 'parent' => 0, 'count' => 3]];
    });

    $out = Discovery::list_terms(['taxonomy' => 'building', 'search' => 'ab', 'limit' => '5000']);
    Discovery::list_terms(['taxonomy' => 'building']);
    Discovery::list_terms(['taxonomy' => 'building', 'limit' => 30]);

    expect($out)->toBe([
        'taxonomy' => 'building',
        'terms' => [['id' => 1, 'name' => 'N', 'slug' => 's', 'parent' => 0, 'count' => 3]],
    ])
        ->and($args)->toBe([
            ['taxonomy' => 'building', 'hide_empty' => false, 'number' => 1000, 'search' => 'ab'],
            ['taxonomy' => 'building', 'hide_empty' => false, 'number' => 200, 'search' => ''],
            ['taxonomy' => 'building', 'hide_empty' => false, 'number' => 30, 'search' => ''],
        ]);
});

it('returns the term lookup error', function (): void {
    Functions\when('taxonomy_exists')->justReturn(true);
    $error = new WP_Error('x', 'y');
    Functions\when('get_terms')->justReturn($error);
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);

    expect(Discovery::list_terms(['taxonomy' => 'b']))->toBe($error);
});

/**
 * Stubs search_content() and returns what WP_Query was built with.
 *
 * @param  array<mixed>  $posts
 * @return array<mixed>
 */
function discovery_search(array $in, bool $can_edit = true, array $posts = []): array
{
    $record = ['args' => null, 'result' => null];
    Functions\when('post_type_exists')->alias(static fn (string $t): bool => $t !== 'zzz');
    Functions\when('get_post_type_object')->justReturn((object) ['cap' => (object) ['edit_posts' => 'edit_pages']]);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'edit_pages' && $can_edit);
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => ['publish', 'draft']);
    Patchwork\redefine([Plain_Search::class, 'args'], static function (array $args) use (&$record): array {
        $record['args'] = $args;

        return $args;
    });
    Patchwork\redefine([WP_Query::class, '__construct'], function (array $args = []) use ($posts): void {
        $this->query_vars = $args;
        $this->posts = $posts;
    });
    Functions\when('get_page_template_slug')->alias(static fn (object $p): string => $p->ID === 1 ? 'templates/marketing.php' : '');
    Functions\when('get_permalink')->alias(static fn (object $p): string => 'https://x.test/?p='.$p->ID);
    Functions\when('get_edit_post_link')->alias(static fn (object $p, string $ctx): string => 'edit-'.$p->ID.'-'.$ctx);
    $record['result'] = Discovery::search_content($in);

    return $record;
}

it('refuses to search a post type that is not registered', function (): void {
    $out = discovery_search(['post_type' => 'zzz'])['result'];

    expect($out->get_error_code())->toBe('uamswp_no_type')
        ->and($out->get_error_message())->toBe('Post type zzz is not registered.');
});

it('searches pages by default, most recently modified first, with every status an editor may see', function (): void {
    $r = discovery_search([]);

    expect($r['args'])->toBe([
        'post_type' => 'page',
        'post_status' => ['publish', 'draft'],
        'posts_per_page' => 20,
        'orderby' => 'modified',
        'order' => 'DESC',
        'no_found_rows' => true,
    ])
        ->and($r['result'])->toBe(['results' => []]);
});

it('orders a text search by relevance, trimmed, and limits it to a hundred', function (): void {
    $r = discovery_search(['query' => '  heart  ', 'limit' => '500', 'post_type' => 'provider']);

    expect($r['args'])->toBe([
        'post_type' => 'provider',
        'post_status' => ['publish', 'draft'],
        'posts_per_page' => 100,
        'orderby' => 'relevance',
        'order' => 'DESC',
        'no_found_rows' => true,
        's' => 'heart',
    ]);
});

it('treats a blank query as no query', function (): void {
    $r = discovery_search(['query' => '   ']);

    expect($r['args']['orderby'])->toBe('modified')->and($r['args'])->not->toHaveKey('s');
});

it('shows a user who cannot edit the type only published items', function (): void {
    $r = discovery_search([], false);

    expect($r['args']['post_status'])->toBe(['publish']);
});

it('shows a user who cannot edit a type that is not registered only published items', function (): void {
    Functions\when('get_post_type_object')->justReturn(null);
    $record = null;
    Functions\when('post_type_exists')->justReturn(true);
    Functions\when('current_user_can')->justReturn(true);
    Patchwork\redefine([Plain_Search::class, 'content_statuses'], static fn (): array => ['publish', 'draft']);
    Patchwork\redefine([Plain_Search::class, 'args'], static function (array $args) use (&$record): array {
        $record = $args;

        return $args;
    });
    Patchwork\redefine([WP_Query::class, '__construct'], function (array $args = []): void {
        $this->posts = [];
    });

    Discovery::search_content([]);

    expect($record['post_status'])->toBe(['publish']);
});

it('filters the statuses asked for down to those the user may see', function (): void {
    $some = discovery_search(['status' => ['draft', 'trash']]);
    $none = discovery_search(['status' => ['trash']]);
    $viewer = discovery_search(['status' => ['draft', 'publish']], false);

    expect($some['args']['post_status'])->toBe(['draft'])
        ->and($none['result'])->toBe(['results' => []])
        ->and($viewer['args']['post_status'])->toBe(['publish']);
});

it('asks for the status as a single value too', function (): void {
    $r = discovery_search(['status' => 'draft']);

    expect($r['args']['post_status'])->toBe(['draft']);
});

it('restricts to a parent, including parent zero', function (): void {
    $with = discovery_search(['parent' => '7']);
    $zero = discovery_search(['parent' => 0]);
    $without = discovery_search([]);

    expect($with['args']['post_parent'])->toBe(7)
        ->and($zero['args']['post_parent'])->toBe(0)
        ->and($without['args'])->not->toHaveKey('post_parent');
});

it('returns each matching post and skips anything that is not a post', function (): void {
    $a = new WP_Post(['ID' => 1, 'post_title' => 'A', 'post_name' => 'a', 'post_status' => 'publish', 'post_parent' => '4', 'post_modified_gmt' => '2026-01-02']);
    $b = new WP_Post(['ID' => 2, 'post_title' => 'B', 'post_name' => 'b', 'post_status' => 'draft']);

    $r = discovery_search([], true, [$a, 'stray', $b]);

    expect($r['result'])->toBe(['results' => [
        [
            'post_id' => 1,
            'title' => 'A',
            'slug' => 'a',
            'status' => 'publish',
            'parent' => 4,
            'template' => 'templates/marketing.php',
            'modified' => '2026-01-02',
            'url' => 'https://x.test/?p=1',
            'edit_url' => 'edit-1-raw',
        ],
        [
            'post_id' => 2,
            'title' => 'B',
            'slug' => 'b',
            'status' => 'draft',
            'parent' => 0,
            'template' => 'default',
            'modified' => '',
            'url' => 'https://x.test/?p=2',
            'edit_url' => 'edit-2-raw',
        ],
    ]]);
});

it('reads a post by id, with the full text only when asked', function (): void {
    $calls = [];
    Patchwork\redefine([Content_Reader::class, 'read'], static function (int $id, bool $full) use (&$calls): array {
        $calls[] = [$id, $full];

        return ['id' => $id];
    });

    $short = Discovery::get_content(['post_id' => '5']);
    Discovery::get_content(['post_id' => 5, 'full' => true]);
    Discovery::get_content(['post_id' => 5, 'full' => false]);

    expect($short)->toBe(['id' => 5])->and($calls)->toBe([[5, false], [5, true], [5, false]]);
});

it('resolves a term reference in the taxonomy it was given', function (): void {
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $tax, mixed $ref) use (&$asked): int|WP_Error {
        $asked[] = [$tax, $ref];

        return $ref === 'gone' ? new WP_Error('uamswp_no_term', 'No such term.', [['id' => 1]]) : 12;
    });

    $found = Discovery::resolve_reference(['taxonomy' => 'building', 'reference' => 'Main']);
    $missing = Discovery::resolve_reference(['taxonomy' => 'building', 'reference' => 'gone']);

    expect($found)->toBe(['resolved' => 12])
        ->and($missing)->toBe(['resolved' => null, 'message' => 'No such term.', 'candidates' => [['id' => 1]]])
        ->and($asked)->toBe([['building', 'Main'], ['building', 'gone']]);
});

/**
 * Stubs the post branch of resolve_reference(). Every post is published unless listed in $private.
 *
 * @param  array<mixed>|WP_Error|int  $result
 * @param  list<int>  $private  ids a user may not see
 * @param  list<int>  $editable  private ids the user may edit
 * @return array{result: array<mixed>, types: list<array<mixed>>}
 */
function discovery_resolve(array $in, array|WP_Error|int $result, array $private = [], array $editable = []): array
{
    $record = ['types' => []];
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);
    Functions\when('get_post_status')->alias(static fn (int $id): string => in_array($id, $private, true) ? 'draft' : 'publish');
    Functions\when('current_user_can')->alias(static fn (string $cap, int $id): bool => $cap === 'edit_post' && in_array($id, $editable, true));
    Functions\when('get_the_title')->alias(static fn (int $id): string => 'Title '.$id);
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref) use (&$record, $result): array|WP_Error|int {
        $record['types'][] = $types;

        return $result;
    });
    $record['result'] = Discovery::resolve_reference($in);

    return $record;
}

it('resolves a post reference among the type given, or among all when none', function (): void {
    $typed = discovery_resolve(['post_type' => 'page', 'reference' => 'Home'], 5);
    $untyped = discovery_resolve(['reference' => 'Home'], 5);
    $blank = discovery_resolve(['post_type' => '', 'reference' => 'Home'], 5);

    expect($typed['result'])->toBe(['resolved' => 5, 'title' => 'Title 5'])
        ->and($typed['types'])->toBe([['page']])
        ->and($untyped['types'])->toBe([[]])
        ->and($blank['types'])->toBe([[]]);
});

it('does not reveal a post the user may not see', function (): void {
    $hidden = discovery_resolve(['reference' => 'x'], 5, [5]);
    $editable = discovery_resolve(['reference' => 'x'], 5, [5], [5]);

    expect($hidden['result'])->toBe(['resolved' => null, 'message' => 'No post matches that reference.', 'candidates' => []])
        ->and($editable['result'])->toBe(['resolved' => 5, 'title' => 'Title 5']);
});

it('offers only the candidates the user may see when a reference is ambiguous', function (): void {
    $error = new WP_Error('uamswp_ambiguous', 'Several match.', [['id' => 1], ['id' => 2], 'junk', ['title' => 'no id'], ['id' => 3]]);

    $r = discovery_resolve(['reference' => 'x'], $error, [2, 3], [3]);

    expect($r['result'])->toBe(['resolved' => null, 'message' => 'Several match.', 'candidates' => [['id' => 1], ['id' => 3]]]);
});

it('offers no candidates when the error carries no data', function (): void {
    $r = discovery_resolve(['reference' => 'x'], new WP_Error('uamswp_no_post', 'None.'));

    expect($r['result'])->toBe(['resolved' => null, 'message' => 'None.', 'candidates' => []]);
});

it('lists the pages still on the Modules template', function (): void {
    $args = null;
    Patchwork\redefine([WP_Query::class, '__construct'], function (array $a = []) use (&$args): void {
        $args = $a;
        $this->posts = [11, 12];
    });
    Functions\when('get_the_title')->alias(static fn (int $id): string => 'T'.$id);
    Functions\when('get_post_status')->justReturn('publish');
    Functions\when('get_permalink')->alias(static fn (int $id): string => 'u'.$id);
    Functions\when('get_edit_post_link')->alias(static fn (int $id, string $ctx): string => 'e'.$id.$ctx);

    $out = Discovery::list_modules_pages();

    expect($out)->toBe([
        'count' => 2,
        'pages' => [
            ['post_id' => 11, 'title' => 'T11', 'status' => 'publish', 'url' => 'u11', 'edit_url' => 'e11raw'],
            ['post_id' => 12, 'title' => 'T12', 'status' => 'publish', 'url' => 'u12', 'edit_url' => 'e12raw'],
        ],
    ])
        ->and($args)->toBe([
            'post_type' => 'page',
            'post_status' => 'any',
            'posts_per_page' => 500,
            'meta_key' => '_wp_page_template',
            'meta_value' => 'templates/modules.php',
            'no_found_rows' => true,
            'fields' => 'ids',
        ]);
});

it('gives the MinervaKB article type the article abilities, and no other type', function (): void {
    // Loaded here and not at the top of the file: AbsentMinervaKbTest needs the class absent before it runs.
    require_once __DIR__.'/../Support/MkbOptionsStandIn.php';
    MKB_Options::$options = ['article_cpt' => 'kb'];
    Functions\when('get_post_types')->justReturn([discovery_type('kb'), discovery_type('page'), discovery_type('mkb_faq')]);
    Functions\when('get_all_post_type_supports')->justReturn([]);
    Functions\when('get_object_taxonomies')->justReturn([]);
    Functions\when('current_user_can')->justReturn(true);

    $types = Discovery::list_content_types()['post_types'];

    expect($types['kb']['abilities'])->toBe(['create-kb-article', 'update-kb-article'])
        ->and($types['page']['abilities'])->toBe(['create-page', 'update-page'])
        ->and($types['mkb_faq']['abilities'])->toBe(['create-faq']);
});

it('gives a renamed MinervaKB article type the article abilities, ahead of the map', function (): void {
    require_once __DIR__.'/../Support/MkbOptionsStandIn.php';
    MKB_Options::$options = ['article_cpt' => 'page'];
    Functions\when('get_post_types')->justReturn([discovery_type('page')]);
    Functions\when('get_all_post_type_supports')->justReturn([]);
    Functions\when('get_object_taxonomies')->justReturn([]);
    Functions\when('current_user_can')->justReturn(true);

    $types = Discovery::list_content_types()['post_types'];

    expect($types['page']['abilities'])->toBe(['create-kb-article', 'update-kb-article']);
});

it('reports the institute option when it has a value', function (): void {
    $out = discovery_describe(true, [], [], []);

    expect($out['theme_options']['uamswp_institute'])->toBe('option:uamswp_institute');
});

it('reads the fields of the post type asked for', function (): void {
    $GLOBALS['discovery_fields_for'] = [];
    discovery_post_type_schema();

    Discovery::get_schema(['post_type' => 'provider']);

    expect($GLOBALS['discovery_fields_for'])->toContain(['post_type' => 'provider']);
});

it('reads a condition group that is not a list as a list of one rule, and asks ACF for the field key it has', function (): void {
    $asked = [];
    discovery_post_type_schema(['a' => ['conditional_logic' => ['junk', [['operator' => '==']]]]]);
    Functions\when('acf_get_field')->alias(static function (string $key) use (&$asked): false {
        $asked[] = $key;

        return false;
    });

    $out = Discovery::get_schema(['post_type' => 'page']);

    expect($out['conditional_logic'])->toBe(['a' => ['required_when' => '? ==  OR ? == ']])
        ->and($asked)->toBe(['', '']);
});

it('returns nothing, without querying, when only statuses the user may not see were asked for', function (): void {
    $r = discovery_search(['status' => ['trash']]);

    expect($r['result'])->toBe(['results' => []])->and($r['args'])->toBeNull();
});
