<?php

declare(strict_types=1);
/**
 * Canonical, LLM-safe read model for any post.
 *
 * Stored content is written by other editors and, for clinical resources, syndicated
 * sources. Everything free-text is tag-stripped and long fields are truncated with a flag,
 * so tool results are data rather than instructions.
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Content_Reader
{
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; ContentReaderTest pins the limit at 1500 and 1501 characters.
    // @pest-mutate-ignore: IncrementInteger, DecrementInteger
    const TRUNCATE = 1500;

    /**
     * @param  bool  $full  when true, long text fields are not truncated.
     * @return WP_Error|array<mixed>
     */
    public static function read(int $post_id, bool $full = false): WP_Error|array
    {
        $post = get_post($post_id);
        if (! $post || $post->post_type === 'attachment') {
            return new WP_Error('uamswp_no_post', "No post {$post_id}.");
        }

        if (! current_user_can('edit_post', $post_id) && $post->post_status !== 'publish') {
            return new WP_Error('uamswp_forbidden', 'You cannot view this item.', ['status' => 403]);
        }

        $record = [
            'post_id' => $post->ID,
            'post_type' => $post->post_type,
            'status' => $post->post_status,
            'title' => $post->post_title,
            'slug' => $post->post_name,
            'parent' => (int) $post->post_parent,
            'author' => get_the_author_meta('display_name', (int) $post->post_author),
            'modified' => $post->post_modified_gmt,
            'permalink' => get_permalink($post),
            'edit_url' => get_edit_post_link($post, 'raw'),
            'excerpt' => self::text($post->post_excerpt, $full),
            'template' => get_page_template_slug($post) ?: 'default',
            'featured_image' => self::image((int) get_post_thumbnail_id($post)),
            'terms' => self::terms($post),
            'origin' => get_post_meta($post->ID, Audit_Log::META, true) ?: null,
        ];

        if (post_type_supports($post->post_type, 'editor')) {
            $record['content'] = self::content_summary($post->post_content, $full);
        }

        if (function_exists('acf_get_field_groups')) {
            $record['fields'] = self::acf_values($post, $full);
        }

        return $record;
    }

    /**
     * @return array<mixed>
     */
    private static function terms(\WP_Post $post): array
    {
        $out = [];
        foreach (get_object_taxonomies($post->post_type, 'objects') as $tax) {
            $terms = get_the_terms($post, $tax->name);
            if (is_array($terms) && $terms) {
                $out[$tax->name] = array_map(
                    static fn ($t): array => [
                        'id' => $t->term_id,
                        'name' => $t->name,
                        'slug' => $t->slug,
                    ],
                    $terms
                );
            }
        }

        return $out;
    }

    /**
     * @return array<mixed>
     */
    private static function acf_values(\WP_Post $post, bool $full): array
    {
        $out = [];
        foreach (Acf_Schema::fields_for(['post_type' => $post->post_type]) as $name => $field) {
            $out[$name] = self::format_value($field, get_field($field['key'], $post->ID, false), $full);
        }

        return $out;
    }

    /**
     * Raw ACF values in a compact, reference-friendly form: terms and posts become
     * {id, title}, images {id, url, alt}, text is stripped and truncated.
     *
     * @param  array<mixed>  $field
     * @param  mixed  $raw
     * @return mixed
     */
    private static function format_value(array $field, $raw, bool $full)
    {
        switch ($field['type']) {
            case 'repeater':
                $rows = [];
                foreach (is_array($raw) ? $raw : [] as $row) {
                    $r = [];
                    $cells = Value::lookup($row);
                    foreach ((array) ($field['sub_fields'] ?? []) as $sub) {
                        $sub = Value::expect_array($sub);
                        $key = Value::key($sub['key']);
                        if (isset($cells[$key])) {
                            $r[Value::key($sub['name'])] = self::format_value($sub, $cells[$key], $full);
                        }
                    }

                    $rows[] = $r;
                }

                return $rows;
            case 'group':
            case 'clone':
                $g = [];
                foreach ((array) ($field['sub_fields'] ?? []) as $sub) {
                    $sub = Value::expect_array($sub);
                    $key = Value::key($sub['key']);
                    if (is_array($raw) && isset($raw[$key])) {
                        $g[Value::key($sub['name'])] = self::format_value($sub, $raw[$key], $full);
                    }
                }

                return $g;
            case 'taxonomy':
                $ids = array_filter(array_map(Value::int(...), (array) $raw));
                $ts = [];
                foreach ($ids as $id) {
                    $t = get_term($id, Value::scalar($field['taxonomy']));
                    if ($t && ! is_wp_error($t)) {
                        $ts[] = [
                            'id' => $t->term_id,
                            'name' => $t->name,
                            'slug' => $t->slug,
                        ];
                    }
                }

                return in_array($field['field_type'] ?? 'select', ['multi_select', 'checkbox'], true) ? $ts : ($ts[0] ?? null);
            case 'post_object':
            case 'relationship':
                $ids = array_filter(array_map(Value::int(...), (array) $raw));
                $ps = [];
                foreach ($ids as $id) {
                    $ps[] = [
                        'id' => $id,
                        'title' => get_the_title($id),
                        'type' => get_post_type($id),
                        'status' => get_post_status($id),
                    ];
                }

                $multi = $field['type'] === 'relationship' || ! empty($field['multiple']);

                return $multi ? $ps : ($ps[0] ?? null);
            case 'image':
            case 'file':
                return self::image(Value::int($raw));
            case 'gallery':
                return array_map([self::class, 'image'], array_map(Value::int(...), (array) $raw));
            case 'true_false':
                return (bool) $raw;
            case 'wysiwyg':
            case 'textarea':
                return self::text(Value::str($raw), $full);
            case 'flexible_content':
                return is_array($raw) ? [
                    'layouts' => count($raw),
                    'note' => 'Flexible content is read-only through MCP.',
                ] : null;
            default:
                return $raw;
        }
    }

    /**
     * @return array<mixed>|null
     */
    public static function image(int $id): ?array
    {
        if (! $id) {
            return null;
        }

        return [
            'id' => $id,
            'url' => wp_get_attachment_url($id),
            'alt' => Value::str(get_post_meta($id, '_wp_attachment_image_alt', true)),
        ];
    }

    /**
     * @return array<mixed>|string
     */
    public static function text(string $html, bool $full = false): array|string
    {
        $plain = wp_strip_all_tags($html);
        // If the pattern engine gives up, keep the text with its spacing rather than lose it.
        $t = trim(preg_replace('/\s+/', ' ', $plain) ?? $plain);
        if (! $full && mb_strlen($t) > self::TRUNCATE) {
            return [
                'text' => mb_substr($t, 0, self::TRUNCATE).'…',
                'truncated' => true,
                'length' => mb_strlen($t),
            ];
        }

        return $t;
    }

    /**
     * Block outline plus stripped text so the model can see structure without raw HTML.
     *
     * @return array<mixed>
     */
    public static function content_summary(string $content, bool $full): array
    {
        $blocks = parse_blocks($content);
        $outline = [];
        $walk = static function (array $blocks, int $depth) use (&$walk, &$outline, $full): void {
            foreach ($blocks as $b) {
                $b = Value::lookup($b);
                if (empty($b['blockName'])) {
                    continue;
                }

                $entry = [
                    'block' => $b['blockName'],
                    'depth' => $depth,
                ];
                $is_acf = str_starts_with(Value::expect_string($b['blockName']), 'acf/');
                $data = $is_acf ? (Value::lookup($b['attrs'] ?? null)['data'] ?? null) : null;
                if (! empty($data)) {
                    $fields = [];
                    foreach (Value::each($data) as $k => $v) {
                        $k = Value::expect_string($k);
                        if (str_starts_with($k, '_')) {
                            continue;
                        }

                        if (is_string($v) && $v !== '') {
                            $fields[$k] = self::text($v);
                        } elseif (is_array($v) && ! empty($v['url']) && is_string($v['url'])) {
                            // Link fields: show where they point, so a caller can confirm a link.
                            $fields[$k] = $v['url'];
                        }
                    }

                    // Every key here is a string (expect_string() above), and array_slice() keeps string keys
                    // whether or not it is asked to, so preserve_keys cannot change the result.
                    // @pest-mutate-ignore: TrueToFalse
                    $entry['fields'] = $full ? $fields : array_slice($fields, 0, 24, true);
                } elseif (! empty($b['innerHTML'])) {
                    $entry['text'] = self::text(Value::expect_string($b['innerHTML']));
                }

                $outline[] = $entry;
                if (! empty($b['innerBlocks'])) {
                    $walk(Value::expect_array($b['innerBlocks']), $depth + 1);
                }
            }
        };
        $walk($blocks, 0);

        return [
            'has_blocks' => has_blocks($content),
            'outline' => $outline,
            'text' => self::text($content, $full),
        ];
    }
}
