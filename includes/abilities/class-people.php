<?php

declare(strict_types=1);
/**
 * People Showcase (post type uamspeople).
 *
 * Fields are plain post meta with a _ps prefix, defined by the uamspeople_custom_fields
 * filter (site admins can add more in settings). The plugin's save_post_uamspeople handler
 * uamspeople_save_info() writes every field from $_POST whenever $_POST is non-empty, so
 * this class guarantees an empty $_POST during writes and detaches that handler for the
 * duration, then writes the meta itself.
 */

namespace UAMSWP\MCP\Abilities;

use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Value;
use WP_Error;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type AbilityDefinition from Registry
 */
final class People
{
    const TYPE = 'uamspeople';

    /** The entry's page template, set on People Showcase's edit screen. */
    const TEMPLATE_META = '_uamspeople_page_template';

    /**
     * @return array<array{key: string, label: string, type: string}> field name (without _ps) => {key,label,type}
     */
    public static function fields(): array
    {
        $out = [];
        foreach ((array) apply_filters('uamspeople_custom_fields', []) as $slug => $f) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- People Showcase's own hook.
            // A filter may hand back an ArrayAccess entry, which reads as it stands.
            // Without the check an array reads the same, a scalar reads as no key through `??`, and an
            // object that is not ArrayAccess raises the same Error message from PHP that lookup() raises.
            // @pest-mutate-ignore: InstanceOfToTrue
            $f = $f instanceof \ArrayAccess ? $f : Value::lookup($f);
            $key = Value::str($f['key'] ?? '');
            if (! $key) {
                continue;
            }

            $out[$slug] = [
                'key' => $key,
                'label' => Value::str($f['label'] ?? $slug),
                'type' => Value::str($f['type'] ?? 'text'),
            ];
        }

        return $out;
    }

    /**
     * @return array<mixed> taxonomy => slot, an array with at least a 'label'.
     */
    public static function taxonomies(): array
    {
        if (function_exists('uamspeople_taxonomy_slots')) {
            return Value::expect_array(uamspeople_taxonomy_slots());
        }

        // People Showcase 2.2.6.4, the released version on the sites, has no slot table
        // (it arrived later on the plugin's master branch). Use the taxonomies it registered.
        $out = [];
        foreach (['uamspeople-categories', 'uamspeople-taxonomy', 'uamspeople-ctaxonomy', 'uamspeople-dtaxonomy'] as $tax) {
            $t = get_taxonomy($tax);
            if ($t && in_array(self::TYPE, (array) $t->object_type, true)) {
                $out[$tax] = [
                    'tax' => $tax,
                    'label' => (string) $t->label,
                ];
            }
        }

        return $out;
    }

    /**
     * @return array<string, AbilityDefinition>
     */
    public static function definitions(): array
    {
        if (! post_type_exists(self::TYPE)) {
            return [];
        }

        $field_props = [];
        foreach (self::fields() as $slug => $f) {
            $field_props[$slug] = [
                'type' => 'string',
                'description' => $f['label'].' ('.$f['type'].')',
            ];
        }

        $group_props = [];
        foreach (self::taxonomies() as $tax => $slot) {
            $group_props[$tax] = [
                'type' => 'array',
                'items' => ['type' => ['string', 'integer']],
                'description' => Value::str(Value::row($slot)['label']).' terms (names, slugs, or IDs)',
            ];
        }

        $common = [
            'name' => [
                'type' => 'string',
                'description' => 'Full display name (post title). Sort key "Last, First" is derived on save.',
            ],
            'bio_markdown' => [
                'type' => 'string',
                'description' => 'Long bio (post content) as Markdown.',
            ],
            'fields' => [
                'type' => 'object',
                'properties' => $field_props,
                'additionalProperties' => false,
                'description' => 'People Showcase fields for this site.',
            ],
            'groups' => [
                'type' => 'object',
                'properties' => $group_props,
                'additionalProperties' => false,
            ],
            'featured_image' => ['type' => ['integer', 'string']],
            'menu_order' => [
                'type' => 'integer',
                'description' => 'Display order (lower first).',
            ],
            'client_token' => ['type' => 'string'],
        ];

        return [
            'create-person' => [
                'label' => 'Create person',
                'description' => 'Create a draft People Showcase entry.',
                'input' => $common,
                'required' => ['name'],
                'permission' => static fn () => current_user_can('edit_posts'),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write(0, $in),
            ],
            'update-person' => [
                'label' => 'Update person',
                'description' => 'Partial update of a People Showcase entry.',
                'input' => array_merge(['post_id' => ['type' => 'integer']], $common),
                'required' => ['post_id'],
                'permission' => static fn (array $in): bool => ! empty($in['post_id']) && current_user_can('edit_post', Value::int($in['post_id'])),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write(Value::int($in['post_id']), $in),
            ],
            'search-people' => [
                'label' => 'Search people',
                'description' => 'Find People Showcase entries by name.',
                'readonly' => true,
                'input' => [
                    'query' => ['type' => 'string'],
                    'limit' => [
                        'type' => 'integer',
                        'default' => 20,
                    ],
                ],
                'execute' => static fn (array $in): WP_Error|array => Discovery::search_content(array_merge($in, ['post_type' => self::TYPE])),
            ],
            'list-people-groups' => [
                'label' => 'List people groups',
                'description' => 'The People Showcase taxonomies enabled on this site (names vary per site) and their terms.',
                'readonly' => true,
                'execute' => static function (): WP_Error|array {
                    $out = [];
                    foreach (self::taxonomies() as $tax => $slot) {
                        $list = Discovery::list_terms(
                            [
                                'taxonomy' => $tax,
                                'limit' => 500,
                            ]
                        );
                        if (is_wp_error($list)) {
                            return $list;
                        }

                        $out[$tax] = [
                            'label' => Value::row($slot)['label'],
                            'terms' => $list['terms'] ?? [],
                        ];
                    }

                    return [
                        'taxonomies' => $out,
                        'fields' => self::fields(),
                    ];
                },
            ],
            'reorder-people' => [
                'label' => 'Reorder people',
                'description' => 'Set display order for a list of people (menu_order), replacing the drag-to-reorder admin action.',
                'input' => [
                    'ordered_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                    ],
                ],
                'required' => ['ordered_ids'],
                'permission' => static fn () => current_user_can('edit_others_posts'),
                'idempotent' => true,
                'execute' => static function (array $in): array {
                    if (! empty($in['dry_run'])) {
                        return [
                            'dry_run' => true,
                            'order' => $in['ordered_ids'],
                        ];
                    }

                    foreach (array_values((array) $in['ordered_ids']) as $i => $id) {
                        if (get_post_type(Value::int($id)) === self::TYPE) {
                            wp_update_post(
                                [
                                    'ID' => Value::int($id),
                                    'menu_order' => $i,
                                ]
                            );
                        }
                    }

                    return ['order' => $in['ordered_ids']];
                },
            ],
        ];
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function write(int $post_id, array $in)
    {
        $resolver = new Reference_Resolver;
        $fields = self::fields();
        $errors = [];
        $meta = [];
        foreach ((array) ($in['fields'] ?? []) as $slug => $value) {
            if (! isset($fields[$slug])) {
                $errors[] = [
                    'field' => "fields.{$slug}",
                    'message' => 'Unknown field. Known: '.implode(', ', array_keys($fields)),
                ];

                continue;
            }

            $meta[$fields[$slug]['key']] = $fields[$slug]['type'] === 'wysiwyg' ? wp_kses_post(Value::str($value)) : sanitize_text_field(Value::str($value));
        }

        $terms = [];
        foreach ((array) ($in['groups'] ?? []) as $tax => $refs) {
            if (! isset(self::taxonomies()[$tax])) {
                $errors[] = [
                    'field' => "groups.{$tax}",
                    'message' => 'Taxonomy not enabled on this site.',
                ];

                continue;
            }

            $ids = [];
            foreach ((array) $refs as $ref) {
                $r = $resolver->term($tax, $ref);
                if (is_wp_error($r)) {
                    $errors[] = [
                        'field' => "groups.{$tax}",
                        'message' => $r->get_error_message(),
                        'candidates' => $r->get_error_data(),
                    ];

                    continue 2;
                }

                $ids[] = $r;
            }

            $terms[$tax] = $ids;
        }

        if ($errors !== []) {
            return new WP_Error('uamswp_validation', 'Validation failed.', ['errors' => $errors]);
        }

        $post = ['post_type' => self::TYPE];
        if (isset($in['name'])) {
            $post['post_title'] = sanitize_text_field(Value::text($in['name']));
        }

        if (isset($in['bio_markdown'])) {
            $c = (new Block_Compiler($resolver))->compile(
                [
                    [
                        'type' => 'prose',
                        'markdown' => Value::str($in['bio_markdown']),
                    ],
                ],
                $post_id ?: null,
                self::TYPE
            );
            if (is_wp_error($c)) {
                return $c;
            }

            $post['post_content'] = $c;
        }

        if (isset($in['menu_order'])) {
            $post['menu_order'] = Value::int($in['menu_order']);
        }

        if (isset($in['featured_image'])) {
            $img = $resolver->attachment($in['featured_image']);
            if (is_wp_error($img)) {
                return $img;
            }

            // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
            // @pest-mutate-ignore: RemoveIntegerCast
            $post['meta_input'] = ['_thumbnail_id' => (int) $img];
        }

        if (! empty($in['dry_run'])) {
            return [
                'dry_run' => true,
                'post' => $post,
                'meta' => $meta,
                'terms' => $terms,
            ];
        }

        // Guard: the plugin's form handler must not see request data.
        $saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
        $_POST = [];
        remove_action('save_post_uamspeople', 'uamspeople_save_info');
        // People Showcase 2.2.6.4, the released version, writes the entry's page template from the
        // request on every save, because its nonce check never fails, so an empty request blanks it.
        // Its main branch (August 24, 2026) only writes it when the edit form sent one. Keep it.
        $template = $post_id && metadata_exists('post', $post_id, self::TEMPLATE_META) ? get_post_meta($post_id, self::TEMPLATE_META, true) : null;
        try {
            if ($post_id) {
                $post['ID'] = $post_id;
                $r = wp_update_post(wp_slash($post), true);
            } else {
                $post['post_status'] = 'draft';
                $r = wp_insert_post(wp_slash($post), true);
            }
        } finally {
            $_POST = $saved_post;
            if (function_exists('uamspeople_save_info')) {
                add_action('save_post_uamspeople', 'uamspeople_save_info');
            }

            if ($template !== null) {
                update_post_meta($post_id, self::TEMPLATE_META, $template);
            }
        }

        if (is_wp_error($r)) {
            return $r;
        }

        $id = (int) $r;
        foreach ($meta as $k => $v) {
            update_post_meta($id, $k, $v);
        }

        if (! $post_id && ! isset($meta['_pssorttext'])) {
            update_post_meta($id, '_pssorttext', get_the_title($id));
        }

        foreach ($terms as $tax => $ids) {
            wp_set_object_terms($id, $ids, $tax);
        }

        if (! empty($in['client_token'])) {
            update_post_meta($id, '_uamswp_mcp_client_token', sanitize_text_field(Value::text($in['client_token'])));
        }

        $record = Content_Reader::read($id);
        if (is_wp_error($record)) {
            return $record;
        }

        $record['people'] = [];
        foreach ($fields as $slug => $f) {
            $record['people'][$slug] = get_post_meta($id, $f['key'], true);
        }

        $record['sort_key'] = get_post_meta($id, '_ps_lastname', true);

        return $record;
    }
}
