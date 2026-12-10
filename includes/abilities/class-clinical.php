<?php

declare(strict_types=1);
/**
 * uamshealth.com Find-a-Doc content: providers, locations, expertise, conditions,
 * treatments, clinical resources, and relationship edges.
 *
 * Every write goes through Acf_Writer so the plugin's acf/save_post chain runs exactly as
 * it does for the admin form (see includes/class.fad-acf-functions.php in Find-a-Doc).
 */

namespace UAMSWP\MCP\Abilities;

use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Value;
use WP_Error;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type AbilityDefinition from Registry
 */
final class Clinical
{
    /**
     * @return array{edit: string, publish: string}
     */
    private static function caps(string $type): array
    {
        $obj = get_post_type_object($type);

        return $obj ? [
            'edit' => Value::str($obj->cap->edit_posts),
            'publish' => Value::str($obj->cap->publish_posts),
        ] : [
            'edit' => 'edit_posts',
            'publish' => 'publish_posts',
        ];
    }

    /**
     * @return array<string, AbilityDefinition>
     */
    public static function definitions(): array
    {
        $defs = [];
        foreach (Clinical_Types::types() as $type => $cfg) {
            if (! post_type_exists($type)) {
                continue;
            }

            $caps = self::caps($type);
            $fields = [
                'type' => 'object',
                'description' => 'ACF fields by name for '.$type.'. Call get-schema post_type='.$type.' for the full list, required flags, choices, and conditional logic. '.$cfg['notes'],
            ];
            $post = [
                'title' => ['type' => 'string'],
                'slug' => ['type' => 'string'],
                'excerpt' => [
                    'type' => 'string',
                    'description' => 'Only for types that support excerpts (expertise). Others derive it on save.',
                ],
                'featured_image' => ['type' => ['integer', 'string']],
                'menu_order' => ['type' => 'integer'],
                'client_token' => ['type' => 'string'],
                'fields' => $fields,
            ];
            if (empty($cfg['no_parent']) && is_post_type_hierarchical($type)) {
                $post['parent'] = ['type' => ['integer', 'string']];
            }

            $defs['create-'.$type] = [
                'label' => 'Create '.$cfg['label'],
                'description' => 'Create a draft '.$cfg['label'].' on uamshealth.com through the same save pipeline as the admin form. '.$cfg['notes'],
                'input' => $post,
                'required' => ['title'],
                'permission' => static fn () => current_user_can($caps['edit']),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write($type, 0, $in),
            ];
            $defs['update-'.$type] = [
                'label' => 'Update '.$cfg['label'],
                'description' => 'Partial update of an existing '.$cfg['label'].'. Only supplied fields change; the whole record is re-validated and re-derived.',
                'input' => array_merge(['post_id' => ['type' => 'integer']], $post),
                'required' => ['post_id'],
                'permission' => static fn (array $in) => ! empty($in['post_id']) ? current_user_can('edit_post', Value::int($in['post_id'])) : current_user_can($caps['edit']),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write($type, Value::int($in['post_id']), $in),
            ];
        }

        $defs['link-content'] = [
            'label' => 'Link clinical content',
            'description' => 'Add or remove one relationship edge between two clinical records, e.g. provider→location, provider→expertise, expertise→condition, location→treatment. Almost every pair is two-way (Find-a-Doc for provider↔location and expertise↔expertise, ACF Extended for the rest), so linking one side updates the other; the mirrored flag in the response says which. Links to records that no longer exist are dropped, as the admin form does, and listed in dropped_missing.',
            'input' => [
                'from' => [
                    'type' => ['integer', 'string'],
                    'description' => 'Source post ID or title',
                ],
                'from_type' => [
                    'type' => 'string',
                    'enum' => array_keys(Clinical_Types::types()),
                ],
                'to' => ['type' => ['integer', 'string']],
                'to_type' => [
                    'type' => 'string',
                    'enum' => array_keys(Clinical_Types::types()),
                ],
                'action' => [
                    'type' => 'string',
                    'enum' => ['add', 'remove'],
                    'default' => 'add',
                ],
            ],
            'required' => ['from', 'from_type', 'to', 'to_type'],
            // The source type's edit capability, not edit_posts, so provider editors such as
            // doc_editor can link from providers they may edit. link_content() then checks
            // edit_post on the source record itself.
            'permission' => static function (array $in): bool {
                $type = Value::str($in['from_type'] ?? '');

                return post_type_exists($type) && current_user_can(self::caps($type)['edit']);
            },
            'idempotent' => true,
            'execute' => [self::class, 'link_content'],
        ];

        return $defs;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function write(string $type, int $post_id, array $in)
    {
        $cfg = Clinical_Types::types()[$type];
        $resolver = new Reference_Resolver;
        $post = [];

        if (! $post_id && ! empty($in['client_token'])) {
            /** @var list<int> $dup */
            $dup = get_posts(
                [
                    'post_type' => $type,
                    'post_status' => 'any',
                    'meta_key' => '_uamswp_mcp_client_token', // phpcs:ignore WordPress.DB.SlowDBQuery -- one-off lookup by a unique key.
                    'meta_value' => sanitize_text_field(Value::text($in['client_token'])), // phpcs:ignore WordPress.DB.SlowDBQuery -- one-off lookup by a unique key.
                    'fields' => 'ids',
                    'posts_per_page' => 1,
                ]
            );
            if ($dup) {
                return array_merge((array) Content_Reader::read($dup[0]), ['idempotent_replay' => true]);
            }
        }

        if (isset($in['title'])) {
            $post['post_title'] = sanitize_text_field(Value::text($in['title']));
        }

        if (isset($in['slug'])) {
            $post['post_name'] = sanitize_title(Value::scalar($in['slug']));
        }

        if (isset($in['excerpt']) && post_type_supports($type, 'excerpt')) {
            $post['post_excerpt'] = sanitize_textarea_field(Value::text($in['excerpt']));
        }

        if (isset($in['menu_order'])) {
            $post['menu_order'] = Value::int($in['menu_order']);
        }

        if (isset($in['parent']) && empty($cfg['no_parent'])) {
            $p = $resolver->post([$type], $in['parent']);
            if (is_wp_error($p)) {
                return $p;
            }

            // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
            // @pest-mutate-ignore: RemoveIntegerCast
            $post['post_parent'] = (int) $p;
        }

        if (isset($in['featured_image']) && $in['featured_image'] !== '') {
            $img = $resolver->attachment($in['featured_image']);
            if (is_wp_error($img)) {
                return $img;
            }

            // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
            // @pest-mutate-ignore: RemoveIntegerCast
            $post['meta_input'] = ['_thumbnail_id' => (int) $img];
        }

        $fields = (array) ($in['fields'] ?? []);
        $warnings = [];
        foreach ($cfg['warn'] ?? [] as $w) {
            if (array_key_exists($w, $fields)) {
                $warnings[] = "High-visibility field changed: {$w}. Confirm with the location owner before publishing.";
            }
        }

        $token = ! empty($in['client_token']) ? sanitize_text_field(Value::text($in['client_token'])) : '';
        $writer = new Acf_Writer($resolver);
        $result = $writer->write(
            [
                'post_type' => $type,
                'post_id' => $post_id,
                'post' => $post,
                'fields' => $fields,
                'reject' => Clinical_Types::rejected_fields($type),
                'always_post' => $cfg['form_posts'] ?? [],
                'dry_run' => ! empty($in['dry_run']),
                'after_save' => static function (int $id) use ($token): void {
                    if ($token) {
                        update_post_meta($id, '_uamswp_mcp_client_token', $token);
                    }

                    // FacetWP indexes on acf/save_post already; make sure the index sees the final post row.
                    $facetwp = function_exists('FWP') ? FWP() : null;
                    if (is_object($facetwp) && isset($facetwp->indexer)) {
                        Value::call($facetwp->indexer, 'index', $id);
                    }
                },
            ]
        );
        if (is_array($result)) {
            $result['warnings'] = array_merge(Value::expect_array($result['warnings'] ?? []), $warnings);
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function link_content(array $in)
    {
        $resolver = new Reference_Resolver;
        $edges = Clinical_Types::edge_fields();
        $ft = Value::str($in['from_type']);
        $tt = Value::str($in['to_type']);
        $field = $edges[$ft][$tt] ?? null;
        if (! $field) {
            return new WP_Error('uamswp_no_edge', "No relationship field from {$ft} to {$tt}.");
        }

        $from = $resolver->post([$ft], $in['from']);
        if (is_wp_error($from)) {
            return $from;
        }

        $to = $resolver->post([$tt], $in['to']);
        if (is_wp_error($to)) {
            return $to;
        }

        if (! current_user_can('edit_post', $from)) {
            return new WP_Error('uamswp_forbidden', 'You cannot edit the source record.', ['status' => 403]);
        }

        $defs = Acf_Schema::fields_for(['post_type' => $ft]);
        if (! isset($defs[$field])) {
            return new WP_Error('uamswp_no_field', "Field {$field} is not defined on {$ft}.");
        }

        $current = array_map(Value::int(...), (array) get_field($defs[$field]['key'], $from, false));
        $current = array_filter($current);
        // Links to posts that no longer exist are dropped, as the admin form drops them on save;
        // otherwise one deleted record would block every change to this field.
        $missing = array_values(
            array_filter(
                $current,
                static fn (int $id): bool => ! get_post_type($id)
            )
        );
        $current = array_diff($current, $missing);
        $action = Value::str($in['action'] ?? 'add');
        $next = $action === 'remove' ? array_values(array_diff($current, [$to])) : array_values(array_unique(array_merge($current, [$to])));
        $multi = $defs[$field]['type'] === 'relationship' || ! empty($defs[$field]['multiple']);
        $value = $multi ? $next : ($next[0] ?? '');

        $writer = new Acf_Writer($resolver);
        $r = $writer->write(
            [
                'post_type' => $ft,
                'post_id' => $from,
                'post' => [],
                'fields' => [$field => $value],
                'reject' => Clinical_Types::rejected_fields($ft),
                'dry_run' => ! empty($in['dry_run']),
            ]
        );
        if (is_wp_error($r)) {
            return $r;
        }

        $synced = Clinical_Types::mirrored($defs[$field]);

        return [
            'from' => [
                'id' => $from,
                'title' => get_the_title($from),
                'field' => $field,
            ],
            'to' => [
                'id' => $to,
                'title' => get_the_title($to),
            ],
            'action' => $action,
            'now_linked_to' => $next,
            'dropped_missing' => $missing,
            'mirrored' => $synced,
            'note' => $synced ? 'Saving this side also updates the other record.' : 'Not two-way; call link-content again from the other side if the reverse field should show it.',
            'dry_run' => ! empty($in['dry_run']),
        ];
    }
}
