<?php

declare(strict_types=1);
/**
 * MinervaKB articles, topics, and FAQs.
 *
 * MinervaKB stores article meta with plain update_post_meta calls behind a form nonce, so a
 * programmatic write that sets the same keys is equivalent. Topic settings live in a site
 * option named taxonomy_<topic_tax>_<term_id>, not in term meta.
 */

namespace UAMSWP\MCP\Abilities;

use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Plain_Search;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Value;
use WP_Error;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type AbilityDefinition from Registry
 */
final class Kb
{
    public static function article_type(): string
    {
        return class_exists('MKB_Options') ? Value::str(\MKB_Options::option('article_cpt')) : 'kb';
    }

    public static function topic_tax(): string
    {
        return class_exists('MKB_Options') ? Value::str(\MKB_Options::option('article_cpt_category')) : 'kbtopic';
    }

    public static function tag_tax(): string
    {
        return class_exists('MKB_Options') ? Value::str(\MKB_Options::option('article_cpt_tag')) : 'kbtag';
    }

    /**
     * @return array<string, AbilityDefinition>
     */
    public static function definitions(): array
    {
        $type = self::article_type();
        if (! post_type_exists($type)) {
            return [];
        }

        $common = [
            'title' => ['type' => 'string'],
            'slug' => ['type' => 'string'],
            'excerpt' => ['type' => 'string'],
            'sections' => [
                'type' => 'array',
                'items' => ['type' => 'object'],
                'description' => 'Section spec (prose markdown, html, or UAMS blocks). MinervaKB shortcodes may be used inside html sections: [mkb-tip], [mkb-warning], [mkb-info], [mkb-related].',
            ],
            'content_mode' => [
                'type' => 'string',
                'enum' => ['replace', 'append'],
                'default' => 'replace',
            ],
            'topics' => [
                'type' => 'array',
                'items' => ['type' => ['string', 'integer']],
                'description' => 'Topic names, slugs, or IDs ('.self::topic_tax().')',
            ],
            'tags' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'related_articles' => [
                'type' => 'array',
                'items' => ['type' => ['string', 'integer']],
            ],
            'restrict_role' => [
                'type' => 'string',
                'description' => 'Optional role slug to restrict readers (MinervaKB content restriction).',
            ],
            'featured_image' => ['type' => ['integer', 'string']],
            'client_token' => ['type' => 'string'],
        ];

        return [
            'create-kb-article' => [
                'label' => 'Create KB article',
                'description' => 'Create a draft knowledge base article with topics, tags, and related articles.',
                'input' => $common,
                'required' => ['title'],
                'permission' => static fn () => current_user_can('edit_posts'),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write(0, $in),
            ],
            'update-kb-article' => [
                'label' => 'Update KB article',
                'description' => 'Partial update of a knowledge base article.',
                'input' => array_merge(['post_id' => ['type' => 'integer']], $common),
                'required' => ['post_id'],
                'permission' => static fn (array $in): bool => ! empty($in['post_id']) && current_user_can('edit_post', Value::int($in['post_id'])),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write(Value::int($in['post_id']), $in),
            ],
            'search-kb' => [
                'label' => 'Search KB',
                'description' => 'Search knowledge base articles by text, optionally within a topic.',
                'readonly' => true,
                'input' => [
                    'query' => ['type' => 'string'],
                    'topic' => ['type' => ['string', 'integer']],
                    'limit' => [
                        'type' => 'integer',
                        'default' => 20,
                        'maximum' => 100,
                    ],
                ],
                'execute' => [self::class, 'search'],
            ],
            'list-kb-topics' => [
                'label' => 'List KB topics',
                'description' => 'Knowledge base topics with hierarchy and article counts.',
                'readonly' => true,
                'execute' => static fn () => Discovery::list_terms(
                    [
                        'taxonomy' => self::topic_tax(),
                        'limit' => 500,
                    ]
                ),
            ],
            'create-kb-topic' => [
                'label' => 'Create KB topic',
                'description' => 'Create a knowledge base topic (optionally nested) with MinervaKB display settings.',
                'input' => [
                    'name' => ['type' => 'string'],
                    'slug' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'parent' => ['type' => ['string', 'integer']],
                    'icon' => [
                        'type' => 'string',
                        'description' => 'Font Awesome class, e.g. fa-book',
                    ],
                    'color' => [
                        'type' => 'string',
                        'description' => 'Hex color',
                    ],
                    'image' => ['type' => ['integer', 'string']],
                ],
                'required' => ['name'],
                'permission' => static fn () => current_user_can('manage_categories'),
                'execute' => [self::class, 'create_topic'],
            ],
            'create-faq' => [
                'label' => 'Create FAQ',
                'description' => 'Create a MinervaKB FAQ entry (question as title, answer as content).',
                'input' => [
                    'question' => ['type' => 'string'],
                    'answer' => [
                        'type' => 'string',
                        'description' => 'Markdown',
                    ],
                    'category' => [
                        'type' => ['string', 'integer'],
                        'description' => 'mkb_faq_category name, slug, or ID',
                    ],
                ],
                'required' => ['question', 'answer'],
                'permission' => static fn (): bool => post_type_exists('mkb_faq') && current_user_can('edit_posts'),
                'execute' => [self::class, 'create_faq'],
            ],
            'kb-feedback-summary' => [
                'label' => 'KB feedback summary',
                'description' => 'Views, likes, dislikes, and recent feedback per article so you can find underperforming articles.',
                'readonly' => true,
                'input' => [
                    'limit' => [
                        'type' => 'integer',
                        'default' => 50,
                        'maximum' => 500,
                    ],
                ],
                'execute' => [self::class, 'feedback_summary'],
            ],
        ];
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function write(int $post_id, array $in)
    {
        $type = self::article_type();
        $resolver = new Reference_Resolver;
        $extra = [];

        // Resolve every topic and related article before writing, so an unknown one changes nothing.
        $topics = null;
        if (isset($in['topics'])) {
            $topics = [];
            foreach ((array) $in['topics'] as $t) {
                $r = $resolver->term(self::topic_tax(), $t);
                if (is_wp_error($r)) {
                    return $r;
                }

                $topics[] = $r;
            }
        }

        $related = null;
        if (isset($in['related_articles'])) {
            $related = [];
            foreach ((array) $in['related_articles'] as $ref) {
                $r = $resolver->post([$type], $ref);
                if (is_wp_error($r)) {
                    return $r;
                }

                $related[] = $r;
            }
        }

        $result = Content::write($type, $post_id, array_diff_key($in, array_flip(['topics', 'tags', 'related_articles', 'restrict_role'])), $extra);
        if (is_wp_error($result) || ! empty($in['dry_run'])) {
            return $result;
        }

        $id = Value::int($result['post_id']);

        if ($topics !== null) {
            wp_set_object_terms($id, $topics, self::topic_tax());
        }

        if (isset($in['tags'])) {
            wp_set_object_terms($id, array_map(static fn (mixed $tag): string => sanitize_text_field(Value::text($tag)), (array) $in['tags']), self::tag_tax());
        }

        if ($related !== null) {
            update_post_meta($id, '_mkb_related_articles', $related);
        }

        if (isset($in['restrict_role'])) {
            update_post_meta($id, '_mkb_restrict_role', sanitize_key(Value::text($in['restrict_role'])));
        }

        return Content_Reader::read($id);
    }

    /**
     * @param  array<mixed>  $in
     * @return WP_Error|array<mixed>
     */
    public static function search(array $in): WP_Error|array
    {
        $args = [
            'post_type' => self::article_type(),
            'query' => Value::str($in['query'] ?? ''),
            'limit' => Value::int($in['limit'] ?? 20),
        ];
        if (! empty($in['topic'])) {
            $r = (new Reference_Resolver)->term(self::topic_tax(), $in['topic']);
            if (is_wp_error($r)) {
                return $r;
            }

            $kb = [
                'post_type' => self::article_type(),
                'post_status' => ['publish', 'draft', 'pending'],
                'posts_per_page' => $args['limit'],
                'tax_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery -- one-off lookup by a unique key.
                    [
                        'taxonomy' => self::topic_tax(),
                        'terms' => $r,
                    ],
                ], // phpcs:ignore WordPress.DB.SlowDBQuery
            ];
            if (trim($args['query']) !== '') {
                $kb['s'] = $args['query'];
            }

            $q = new \WP_Query(Plain_Search::args($kb));
            $out = [];
            foreach ($q->posts as $p) {
                if (! $p instanceof \WP_Post) {
                    continue;
                }

                $out[] = [
                    'post_id' => $p->ID,
                    'title' => $p->post_title,
                    'status' => $p->post_status,
                    'url' => get_permalink($p),
                    'edit_url' => get_edit_post_link($p, 'raw'),
                ];
            }

            return ['results' => $out];
        }

        return Discovery::search_content($args);
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function create_topic(array $in)
    {
        $tax = self::topic_tax();
        $resolver = new Reference_Resolver;
        $args = ['description' => sanitize_textarea_field(Value::str($in['description'] ?? ''))];
        if (! empty($in['slug'])) {
            $args['slug'] = sanitize_title(Value::scalar($in['slug']));
        }

        if (! empty($in['parent'])) {
            $p = $resolver->term($tax, $in['parent']);
            if (is_wp_error($p)) {
                return $p;
            }

            $args['parent'] = $p;
        }

        if (! empty($in['dry_run'])) {
            return [
                'dry_run' => true,
                'would_create' => array_merge(
                    [
                        'name' => $in['name'],
                        'taxonomy' => $tax,
                    ],
                    $args
                ),
            ];
        }

        $t = wp_insert_term(sanitize_text_field(Value::text($in['name'])), $tax, $args);
        if (is_wp_error($t)) {
            return $t;
        }

        $term_id = (int) $t['term_id'];
        // MinervaKB per-topic settings (template-helper.php reads get_option('taxonomy_<tax>_<id>')).
        $opt = (array) get_option('taxonomy_'.$tax.'_'.$term_id, []);
        if (! empty($in['icon'])) {
            $opt['topic_icon'] = sanitize_text_field(Value::text($in['icon']));
        }

        if (! empty($in['color'])) {
            $opt['topic_color'] = sanitize_hex_color(Value::scalar($in['color'])) ?: '';
        }

        if (! empty($in['image'])) {
            $img = $resolver->attachment($in['image']);
            if (! is_wp_error($img)) {
                $opt['topic_image'] = wp_get_attachment_url($img);
            }
        }

        if ($opt !== []) {
            update_option('taxonomy_'.$tax.'_'.$term_id, $opt);
        }

        $term = get_term($term_id, $tax);
        if (! $term instanceof \WP_Term) {
            return is_wp_error($term) ? $term : new WP_Error('uamswp_no_term', "The new topic {$term_id} could not be read back.");
        }

        return [
            'term_id' => $term_id,
            'name' => $term->name,
            'slug' => $term->slug,
            'url' => get_term_link($term),
        ];
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function create_faq(array $in)
    {
        if (! post_type_exists('mkb_faq')) {
            return new WP_Error('uamswp_no_faq', 'MinervaKB FAQ is disabled on this site.');
        }

        $compiler = new Block_Compiler;
        $content = $compiler->compile(
            [
                [
                    'type' => 'prose',
                    'markdown' => Value::str($in['answer']),
                ],
            ],
            null,
            'mkb_faq'
        );
        if (is_wp_error($content)) {
            return $content;
        }

        if (! empty($in['dry_run'])) {
            return [
                'dry_run' => true,
                'would_create' => [
                    'title' => $in['question'],
                    'content' => $content,
                ],
            ];
        }

        $id = wp_insert_post(
            wp_slash(
                [
                    'post_type' => 'mkb_faq',
                    'post_status' => 'draft',
                    'post_title' => sanitize_text_field(Value::text($in['question'])),
                    'post_content' => $content,
                ]
            ),
            true
        );
        if (is_wp_error($id)) {
            return $id;
        }

        if (! empty($in['category']) && taxonomy_exists('mkb_faq_category')) {
            $r = (new Reference_Resolver)->term('mkb_faq_category', $in['category']);
            if (! is_wp_error($r)) {
                wp_set_object_terms($id, [$r], 'mkb_faq_category');
            }
        }

        return Content_Reader::read((int) $id);
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>
     */
    public static function feedback_summary(array $in): array
    {
        $q = new \WP_Query(
            [
                'post_type' => self::article_type(),
                'post_status' => 'publish',
                'posts_per_page' => min(500, Value::int($in['limit'] ?? 50)),
                'orderby' => 'modified',
                'order' => 'DESC',
                'no_found_rows' => true,
            ]
        );
        $out = [];
        foreach ($q->posts as $p) {
            if (! $p instanceof \WP_Post) {
                continue;
            }

            $out[] = [
                'post_id' => $p->ID,
                'title' => $p->post_title,
                'views' => Value::int(get_post_meta($p->ID, '_mkb_views', true)),
                'likes' => Value::int(get_post_meta($p->ID, '_mkb_likes', true)),
                'dislikes' => Value::int(get_post_meta($p->ID, '_mkb_dislikes', true)),
                'modified' => $p->post_modified_gmt,
                'url' => get_permalink($p),
            ];
        }

        usort(
            $out,
            static fn (array $a, array $b): int => ($b['dislikes'] - $b['likes']) <=> ($a['dislikes'] - $a['likes'])
        );

        return ['articles' => $out];
    }
}
