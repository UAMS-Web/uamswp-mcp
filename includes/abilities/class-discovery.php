<?php

declare(strict_types=1);
/**
 * Read-only discovery abilities.
 */

namespace UAMSWP\MCP\Abilities;

use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Plain_Search;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;
use WP_Error;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type AbilityDefinition from Registry
 */
final class Discovery
{
    /**
     * @return array<string, AbilityDefinition>
     */
    public static function definitions(): array
    {
        return [

            'describe-site' => [
                'label' => 'Describe site',
                'description' => 'Identity of this UAMS site (theme template, campus, subsite), active integrations, page templates, registered UAMS blocks, and what the current user may do. Call this first.',
                'readonly' => true,
                'execute' => [self::class, 'describe_site'],
            ],

            'list-content-types' => [
                'label' => 'List content types',
                'description' => 'Post types the current user can write through this server, with their capability families and the abilities that apply.',
                'readonly' => true,
                'execute' => [self::class, 'list_content_types'],
            ],

            'get-schema' => [
                'label' => 'Get schema',
                'description' => 'Field schema for a post type, taxonomy, or UAMS block, generated from the live ACF field groups: names, types, required flags, choices, taxonomies, and conditional logic. Derived fields are listed separately and cannot be written.',
                'readonly' => true,
                'input' => [
                    'post_type' => [
                        'type' => 'string',
                        'description' => 'e.g. provider, location, page',
                    ],
                    'taxonomy' => [
                        'type' => 'string',
                        'description' => 'e.g. building, clinical_title',
                    ],
                    'block' => [
                        'type' => 'string',
                        'description' => 'ACF block short name, e.g. cta, action-bar',
                    ],
                ],
                'execute' => [self::class, 'get_schema'],
            ],

            'list-terms' => [
                'label' => 'List terms',
                'description' => 'Terms in a taxonomy, including taxonomies hidden from the core REST API. Use to find valid values for taxonomy fields.',
                'readonly' => true,
                'input' => [
                    'taxonomy' => ['type' => 'string'],
                    'search' => ['type' => 'string'],
                    'limit' => [
                        'type' => 'integer',
                        'default' => 200,
                        'maximum' => 1000,
                    ],
                ],
                'required' => ['taxonomy'],
                'execute' => [self::class, 'list_terms'],
            ],

            'search-content' => [
                'label' => 'Search content',
                'description' => 'Find posts of a type by title, slug, or text. Returns IDs, titles, status, URLs. Use before creating to avoid duplicates.',
                'readonly' => true,
                'input' => [
                    'post_type' => [
                        'type' => 'string',
                        'default' => 'page',
                    ],
                    'query' => ['type' => 'string'],
                    'status' => [
                        'type' => 'string',
                        'enum' => array_merge(['any'], Plain_Search::content_statuses()),
                        'default' => 'any',
                    ],
                    'parent' => ['type' => 'integer'],
                    'limit' => [
                        'type' => 'integer',
                        'default' => 20,
                        'maximum' => 100,
                    ],
                ],
                'execute' => [self::class, 'search_content'],
            ],

            'get-content' => [
                'label' => 'Get content',
                'description' => 'Canonical record for a post: core fields, template, header options, ACF values by field name with resolved references, taxonomy terms, and a block outline. Long text is truncated unless full is true.',
                'readonly' => true,
                'input' => [
                    'post_id' => ['type' => 'integer'],
                    'full' => [
                        'type' => 'boolean',
                        'default' => false,
                    ],
                ],
                'required' => ['post_id'],
                'execute' => [self::class, 'get_content'],
            ],

            'resolve-reference' => [
                'label' => 'Resolve reference',
                'description' => 'Turn a name, title, or slug into an ID for a post type or taxonomy. Returns candidates when ambiguous instead of guessing.',
                'readonly' => true,
                'input' => [
                    'post_type' => ['type' => 'string'],
                    'taxonomy' => ['type' => 'string'],
                    'reference' => ['type' => 'string'],
                ],
                'required' => ['reference'],
                'execute' => [self::class, 'resolve_reference'],
            ],

            'list-modules-pages' => [
                'label' => 'List modules-template pages',
                'description' => 'Pages still on the legacy templates/modules.php builder. These cannot be edited through MCP and are a cleanup backlog.',
                'readonly' => true,
                'permission' => static fn () => current_user_can('edit_pages'),
                'execute' => [self::class, 'list_modules_pages'],
            ],

            'get-change' => [
                'label' => 'Get change',
                'description' => 'The status of a change made through these tools, by its change number: held (waiting for an administrator in Tools > AI Changes), applied, rejected, failed, or undone, with when it was submitted, reviewed and undone. Call it before telling someone a change is still waiting. You can read changes you submitted; administrators can read any.',
                'readonly' => true,
                'input' => [
                    'change_id' => [
                        'type' => 'integer',
                        'minimum' => 1,
                    ],
                ],
                'required' => ['change_id'],
                'permission' => static fn (array $in): bool => Review_Queue::may_read(Value::int($in['change_id'] ?? 0)),
                'execute' => static fn (array $in): WP_Error|array => Review_Queue::summary(Value::int($in['change_id'])) ?? new WP_Error('uamswp_change', 'There is no change #'.Value::int($in['change_id']).'.'),
            ],
            'list-audit' => [
                'label' => 'List audit log',
                'description' => 'Recent MCP activity on this site (administrators only).',
                'readonly' => true,
                'input' => [
                    'limit' => [
                        'type' => 'integer',
                        'default' => 50,
                        'maximum' => 500,
                    ],
                ],
                'permission' => static fn () => current_user_can('manage_options'),
                'execute' => static fn (array $in): array => ['rows' => Audit_Log::recent(Value::int($in['limit'] ?? 50))],
            ],
        ];
    }

    /**
     * @return array<mixed>
     */
    public static function describe_site(): array
    {
        $plugin = Plugin::instance();
        $opts = function_exists('get_field') ? [
            'uamswp_template' => get_field('uamswp_template', 'option'),
            'uamswp_location' => get_field('uamswp_location', 'option'),
            'uamswp_uams_subsite' => get_field('uamswp_uams_subsite', 'option'),
            'uamswp_uamshealth_subsite' => get_field('uamswp_uamshealth_subsite', 'option'),
            'uamswp_institute' => get_field('uamswp_institute', 'option'),
        ] : [];
        $templates = function_exists('wp_get_theme') ? wp_get_theme()->get_page_templates(null, 'page') : [];
        $user = wp_get_current_user();

        return [
            'site' => [
                'name' => get_bloginfo('name'),
                'url' => home_url(),
                'blog_id' => get_current_blog_id(),
                'theme' => wp_get_theme()->get('Name').' '.wp_get_theme()->get('Version'),
                'wp' => get_bloginfo('version'),
                'acf' => function_exists('acf_get_setting') ? acf_get_setting('version') : null,
            ],
            'theme_options' => array_filter($opts),
            'integrations' => [
                'clinical' => $plugin->integration('clinical'),
                'kb' => $plugin->integration('kb'),
                'people' => $plugin->integration('people'),
            ],
            'categories' => Registry::active_categories(),
            'page_templates' => array_merge(['default' => 'Default (Gutenberg)'], $templates),
            'acf_blocks' => Block_Compiler::acf_block_names(),
            'user' => [
                'id' => $user->ID,
                'login' => $user->user_login,
                'roles' => $user->roles,
                'can' => [
                    'edit_pages' => current_user_can('edit_pages'),
                    'publish_pages' => current_user_can('publish_pages'),
                    'publish_posts' => current_user_can('publish_posts'),
                    'upload_files' => current_user_can('upload_files'),
                    'edit_physicians' => current_user_can('edit_physicians'),
                    'publish_physicians' => current_user_can('publish_physicians'),
                    'edit_locations' => current_user_can('edit_locations'),
                    'publish_locations' => current_user_can('publish_locations'),
                    'manage_options' => current_user_can('manage_options'),
                ],
            ],
            'rules' => [
                'Writes default to draft. Publishing requires set-status with confirm: true and the publish capability.',
                Review_Queue::HOLD_RULE,
                'Derived fields (provider full name, region, portal, location parent, excerpts, spotlight titles) are computed on save and rejected as input.',
                'Pages on templates/modules.php are read-only.',
                'Images must be sideloaded with media-from-url (alt text required) before being referenced.',
            ],
        ];
    }

    /**
     * @return array<mixed>
     */
    public static function list_content_types(): array
    {
        $types = [];
        foreach (get_post_types(['show_ui' => true], 'objects') as $pt) {
            if (in_array($pt->name, ['attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'wp_global_styles', 'mkb_feedback'], true)) {
                continue;
            }

            $types[$pt->name] = [
                'label' => $pt->labels->name,
                'hierarchical' => (bool) $pt->hierarchical,
                'supports' => array_keys(array_filter(get_all_post_type_supports($pt->name))),
                'taxonomies' => get_object_taxonomies($pt->name),
                'can_edit' => current_user_can(Value::str($pt->cap->edit_posts)),
                'can_publish' => current_user_can(Value::str($pt->cap->publish_posts)),
                'cap_family' => $pt->cap->edit_posts,
                'abilities' => self::abilities_for_type($pt->name),
            ];
        }

        return ['post_types' => $types];
    }

    /**
     * @return array<mixed>
     */
    private static function abilities_for_type(string $type): array
    {
        $map = [
            'page' => ['create-page', 'update-page'],
            'post' => ['create-post', 'update-post'],
            'provider' => ['create-provider', 'update-provider'],
            'location' => ['create-location', 'update-location'],
            'expertise' => ['create-expertise', 'update-expertise'],
            'condition' => ['create-condition', 'update-condition'],
            'treatment' => ['create-treatment', 'update-treatment'],
            'clinical-resource' => ['create-clinical-resource', 'update-clinical-resource'],
            'uamspeople' => ['create-person', 'update-person'],
        ];
        if (class_exists('MKB_Options') && \MKB_Options::option('article_cpt') === $type) {
            return ['create-kb-article', 'update-kb-article'];
        }

        if ($type === 'mkb_faq') {
            return ['create-faq'];
        }

        return $map[$type] ?? [];
    }

    /**
     * @param  array<mixed>  $in
     * @return WP_Error|array<mixed>
     */
    public static function get_schema(array $in): WP_Error|array
    {
        if (! empty($in['block'])) {
            // Strip an "acf/" prefix, not the letters a, c, f and "/": ltrim() turned "cta" into "ta".
            $short = Value::str($in['block']);
            $name = 'acf/'.(str_starts_with($short, 'acf/') ? substr($short, 4) : $short);
            if (! \WP_Block_Type_Registry::get_instance()->is_registered($name)) {
                return new WP_Error('uamswp_no_block', 'Unknown block. Registered: '.implode(', ', Block_Compiler::acf_block_names()));
            }

            return [
                'block' => $name,
                'schema' => Acf_Schema::json_schema(['block' => $name]),
                'usage' => 'Section spec: {"type": "'.substr($name, 4).'", "fields": {...}}',
            ];
        }

        if (! empty($in['taxonomy'])) {
            $tax = Value::str($in['taxonomy']);
            $obj = get_taxonomy($tax);
            if (! $obj) {
                return new WP_Error('uamswp_no_taxonomy', "Taxonomy {$tax} is not registered.");
            }

            return [
                'taxonomy' => $tax,
                'label' => $obj->label,
                'hierarchical' => (bool) $obj->hierarchical,
                'post_types' => $obj->object_type,
                'term_fields' => Acf_Schema::json_schema(['taxonomy' => $tax]),
            ];
        }

        $type = Value::str($in['post_type'] ?? 'page');
        if (! post_type_exists($type)) {
            return new WP_Error('uamswp_no_type', "Post type {$type} is not registered.");
        }

        $reject = Clinical_Types::rejected_fields($type);
        $schema = Acf_Schema::json_schema(['post_type' => $type], array_merge($reject, Acf_Schema::deprecated_names(['post_type' => $type])));
        $conds = [];
        foreach (Acf_Schema::fields_for(['post_type' => $type]) as $name => $f) {
            if (! empty($f['conditional_logic']) && is_array($f['conditional_logic'])) {
                $conds[$name] = self::describe_conditions($f['conditional_logic']);
            }
        }

        return [
            'post_type' => $type,
            'post_fields' => self::post_fields_schema($type),
            'fields' => $schema,
            'derived_readonly' => $reject,
            'deprecated_hidden' => Acf_Schema::deprecated_names(['post_type' => $type]),
            'conditional_logic' => $conds,
            'load_bearing_slugs' => Clinical_Types::load_bearing_slugs($type),
        ];
    }

    /**
     * @param  array<mixed>  $logic
     * @return array<mixed>
     */
    private static function describe_conditions(array $logic): array
    {
        $groups = [];
        foreach ($logic as $group) {
            $rules = [];
            foreach ((array) $group as $rule) {
                $rule = Value::lookup($rule);
                $f = function_exists('acf_get_field') ? acf_get_field($rule['field'] ?? '') : null;
                $rules[] = Value::str($f ? Value::row($f)['name'] : ($rule['field'] ?? '?')).' '.Value::str($rule['operator'] ?? '==').' '.Value::str($rule['value'] ?? '');
            }

            $groups[] = implode(' AND ', $rules);
        }

        return ['required_when' => implode(' OR ', $groups)];
    }

    /**
     * @return array<mixed>
     */
    public static function post_fields_schema(string $type): array
    {
        $obj = get_post_type_object($type);
        $props = [
            'title' => ['type' => 'string'],
            'slug' => [
                'type' => 'string',
                'description' => 'Optional; derived from title when omitted.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => ['draft', 'pending'],
                'default' => 'draft',
                'description' => 'Publishing happens through set-status.',
            ],
        ];
        if (post_type_supports($type, 'excerpt')) {
            $props['excerpt'] = ['type' => 'string'];
        }

        if ($obj && $obj->hierarchical) {
            $props['parent'] = [
                'type' => ['integer', 'string'],
                'description' => 'Parent ID, slug, or title.',
            ];
        }

        if (post_type_supports($type, 'page-attributes')) {
            $props['menu_order'] = ['type' => 'integer'];
        }

        if (post_type_supports($type, 'thumbnail')) {
            $props['featured_image'] = [
                'type' => ['integer', 'string'],
                'description' => 'Attachment ID or media-library URL.',
            ];
        }

        return $props;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function list_terms(array $in)
    {
        $tax = Value::str($in['taxonomy']);
        if (! taxonomy_exists($tax)) {
            return new WP_Error('uamswp_no_taxonomy', "Taxonomy {$tax} is not registered on this site.");
        }

        // PHPStan's WordPress stubs mark get_terms() @internal by misreading the tag on its $deprecated parameter.
        $terms = get_terms( // @phpstan-ignore function.internal (the call is the public API; the stub's tag is misplaced.)
            [
                'taxonomy' => $tax,
                'hide_empty' => false,
                'number' => min(1000, Value::int($in['limit'] ?? 200)),
                'search' => Value::str($in['search'] ?? ''),
            ]
        );
        if (is_wp_error($terms)) {
            return $terms;
        }

        return [
            'taxonomy' => $tax,
            'terms' => array_map(
                static fn ($t): array => [
                    'id' => $t->term_id,
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'parent' => $t->parent,
                    'count' => $t->count,
                ],
                $terms
            ),
        ];
    }

    /**
     * @param  array<mixed>  $in
     * @return WP_Error|array<mixed>
     */
    public static function search_content(array $in): WP_Error|array
    {
        $type = Value::str($in['post_type'] ?? 'page');
        if (! post_type_exists($type)) {
            return new WP_Error('uamswp_no_type', "Post type {$type} is not registered.");
        }

        $query = trim(Value::str($in['query'] ?? ''));
        // Unpublished items only for types the user can edit, as get-content does per item.
        $statuses = self::can_edit_type($type) ? Plain_Search::content_statuses() : ['publish'];
        $args = [
            'post_type' => $type,
            'post_status' => 'any' === ($in['status'] ?? 'any') ? $statuses : array_values(array_intersect(Value::strings((array) $in['status']), $statuses)),
            'posts_per_page' => min(100, Value::int($in['limit'] ?? 20)),
            'orderby' => $query === '' ? 'modified' : 'relevance',
            'order' => 'DESC',
            'no_found_rows' => true,
        ];
        // No query means "most recently modified", not an empty search.
        if ($query !== '') {
            $args['s'] = $query;
        }

        if (! $args['post_status']) {
            return ['results' => []]; // Only statuses this user may not see were asked for.
        }

        if (isset($in['parent'])) {
            $args['post_parent'] = Value::int($in['parent']);
        }

        $q = new \WP_Query(Plain_Search::args($args));
        $out = [];
        foreach ($q->posts as $p) {
            if (! $p instanceof \WP_Post) {
                continue;
            }

            $out[] = [
                'post_id' => $p->ID,
                'title' => $p->post_title,
                'slug' => $p->post_name,
                'status' => $p->post_status,
                'parent' => (int) $p->post_parent,
                'template' => get_page_template_slug($p) ?: 'default',
                'modified' => $p->post_modified_gmt,
                'url' => get_permalink($p),
                'edit_url' => get_edit_post_link($p, 'raw'),
            ];
        }

        return ['results' => $out];
    }

    /** Can the current user edit items of this post type (and so see unpublished ones)? */
    private static function can_edit_type(string $type): bool
    {
        $obj = get_post_type_object($type);

        return $obj && current_user_can(Value::str($obj->cap->edit_posts));
    }

    /**
     * @param  array<mixed>  $in
     * @return WP_Error|array<mixed>
     */
    public static function get_content(array $in): WP_Error|array
    {
        return Content_Reader::read(Value::int($in['post_id']), ! empty($in['full']));
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>
     */
    public static function resolve_reference(array $in): array
    {
        $r = new Reference_Resolver;
        if (! empty($in['taxonomy'])) {
            $res = $r->term(Value::str($in['taxonomy']), $in['reference']);

            return is_wp_error($res) ? [
                'resolved' => null,
                'message' => $res->get_error_message(),
                'candidates' => $res->get_error_data(),
            ] : ['resolved' => $res];
        }

        $res = $r->post(array_filter([Value::str($in['post_type'] ?? '')]), $in['reference']);
        $visible = (static fn ($id): bool => get_post_status(Value::int($id)) === 'publish' || current_user_can('edit_post', Value::int($id)));
        if (is_wp_error($res)) {
            $cands = array_values(
                array_filter(
                    (array) $res->get_error_data(),
                    static fn ($c): bool => is_array($c) && isset($c['id']) && $visible($c['id'])
                )
            );

            return [
                'resolved' => null,
                'message' => $res->get_error_message(),
                'candidates' => $cands,
            ];
        }

        if (! $visible($res)) {
            return [
                'resolved' => null,
                'message' => 'No post matches that reference.',
                'candidates' => [],
            ];
        }

        return [
            'resolved' => $res,
            'title' => get_the_title($res),
        ];
    }

    /**
     * @return array<mixed>
     */
    public static function list_modules_pages(): array
    {
        $q = new \WP_Query(
            [
                'post_type' => 'page',
                'post_status' => 'any',
                'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage -- a site has far fewer module pages.
                'meta_key' => '_wp_page_template', // phpcs:ignore WordPress.DB.SlowDBQuery -- one-off lookup by a unique key.
                'meta_value' => 'templates/modules.php', // phpcs:ignore WordPress.DB.SlowDBQuery -- one-off lookup by a unique key.
                'no_found_rows' => true,
                'fields' => 'ids',
            ]
        );
        $out = [];
        foreach ($q->posts as $id) {
            $out[] = [
                'post_id' => $id,
                'title' => get_the_title($id),
                'status' => get_post_status($id),
                'url' => get_permalink($id),
                'edit_url' => get_edit_post_link($id, 'raw'),
            ];
        }

        return [
            'count' => count($out),
            'pages' => $out,
        ];
    }
}
