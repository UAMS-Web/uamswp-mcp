<?php

declare(strict_types=1);
/**
 * Pages and posts on any UAMS 2020 site.
 */

namespace UAMSWP\MCP\Abilities;

use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Media;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Value;
use WP_Error;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type AbilityDefinition from Registry
 */
final class Content
{
    const MODULES_TEMPLATE = 'templates/modules.php';

    /**
     * @return array<string, AbilityDefinition>
     */
    public static function definitions(): array
    {
        $sections = [
            'type' => 'array',
            'description' => 'Ordered section spec compiled to UAMS blocks. Each section is an object with a "type" key: {"type":"prose","markdown":...}, {"type":"html","html":...}, {"type":"section","heading":...,"background_color":...,"sections":[...]}, or {"type":"<ACF block short name>","fields":{...}}. Call get-schema with block=<name> for fields.',
            'items' => ['type' => 'object'],
        ];
        $page_fields = [
            'type' => 'object',
            'description' => 'ACF page fields by name: page_title_options (none|hidden|graphic|landingpage|hero), page_landing_page_heading (max 62), page_landing_page_description (max 117), page_landing_page_cover_image, page_cover_image, page_description, page_hero, page_subsection, page_hide_breadcrumbs, page_hide_from_menu, page_hide_child_menu, page_nav_alt_name. See get-schema post_type=page.',
        ];
        $post_fields = [
            'type' => 'object',
            'description' => 'ACF post fields by name: post_title_options (none|cover), post_cover_image, post_hide_author. See get-schema post_type=post.',
        ];
        $common = [
            'title' => ['type' => 'string'],
            'slug' => ['type' => 'string'],
            'excerpt' => ['type' => 'string'],
            'featured_image' => [
                'type' => ['integer', 'string'],
                'description' => 'Attachment ID or media-library URL',
            ],
            'sections' => $sections,
            'content_mode' => [
                'type' => 'string',
                'enum' => ['replace', 'append'],
                'default' => 'replace',
                'description' => 'On update: replace all content or append sections.',
            ],
            'client_token' => [
                'type' => 'string',
                'description' => 'Idempotency token; a repeat create with the same token returns the existing post.',
            ],
        ];

        return [
            'create-page' => [
                'label' => 'Create page',
                'description' => 'Create a draft page. Content is a section spec compiled to UAMS 2020 blocks; the marketing template block whitelist is enforced. Parent, template, header options, and page attributes are supported.',
                'input' => array_merge(
                    $common,
                    [
                        'parent' => [
                            'type' => ['integer', 'string'],
                            'description' => 'Parent page ID, slug, or title',
                        ],
                        'template' => [
                            'type' => 'string',
                            'description' => 'default or templates/marketing.php',
                            'default' => 'default',
                        ],
                        'fields' => $page_fields,
                    ]
                ),
                'required' => ['title'],
                'permission' => static fn () => current_user_can('edit_pages'),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write('page', 0, $in),
            ],
            'update-page' => [
                'label' => 'Update page',
                'description' => 'Update an existing page. Partial: only supplied keys change. Pages on templates/modules.php are refused.',
                'input' => array_merge(
                    ['post_id' => ['type' => 'integer']],
                    $common,
                    [
                        'parent' => ['type' => ['integer', 'string']],
                        'template' => ['type' => 'string'],
                        'fields' => $page_fields,
                    ]
                ),
                'required' => ['post_id'],
                'permission' => static fn (array $in) => ! empty($in['post_id']) ? current_user_can('edit_post', Value::int($in['post_id'])) : current_user_can('edit_pages'),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write('page', Value::int($in['post_id']), $in),
            ],
            'create-post' => [
                'label' => 'Create post',
                'description' => 'Create a draft news post with categories, tags, featured image, and optional external link (post format link + post_custom_link).',
                'input' => array_merge(
                    $common,
                    [
                        'categories' => [
                            'type' => 'array',
                            'items' => ['type' => ['string', 'integer']],
                        ],
                        'tags' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                        'external_link' => [
                            'type' => 'string',
                            'description' => 'Sets post format to link and post_custom_link so the theme links out.',
                        ],
                        'fields' => $post_fields,
                    ]
                ),
                'required' => ['title'],
                'permission' => static fn () => current_user_can('edit_posts'),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write('post', 0, $in),
            ],
            'update-post' => [
                'label' => 'Update post',
                'description' => 'Update an existing post. Partial update.',
                'input' => array_merge(
                    ['post_id' => ['type' => 'integer']],
                    $common,
                    [
                        'categories' => [
                            'type' => 'array',
                            'items' => ['type' => ['string', 'integer']],
                        ],
                        'tags' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                        'external_link' => ['type' => 'string'],
                        'fields' => $post_fields,
                    ]
                ),
                'required' => ['post_id'],
                'permission' => static fn (array $in) => ! empty($in['post_id']) ? current_user_can('edit_post', Value::int($in['post_id'])) : current_user_can('edit_posts'),
                'idempotent' => true,
                'execute' => static fn (array $in) => self::write('post', Value::int($in['post_id']), $in),
            ],
            'media-from-url' => [
                'label' => 'Sideload media from URL',
                'description' => 'Download an image or document into the media library. Alt text is required (or decorative: true). Returns the attachment ID to use in image fields.',
                'input' => [
                    'url' => ['type' => 'string'],
                    'alt' => ['type' => 'string'],
                    'decorative' => [
                        'type' => 'boolean',
                        'default' => false,
                    ],
                    'title' => ['type' => 'string'],
                    'caption' => ['type' => 'string'],
                    'credit' => [
                        'type' => 'string',
                        'description' => 'Photo credit (theme _media_credit)',
                    ],
                    'source_url' => ['type' => 'string'],
                    'source_name' => ['type' => 'string'],
                    'attach_to' => ['type' => 'integer'],
                ],
                'required' => ['url'],
                'permission' => static fn () => current_user_can('upload_files'),
                'execute' => static function (array $in) {
                    if (! empty($in['dry_run'])) {
                        return [
                            'dry_run' => true,
                            'would_download' => $in['url'],
                        ];
                    }

                    return Media::from_url($in);
                },
            ],
            'set-status' => [
                'label' => 'Set status',
                'description' => 'Move content between draft, pending, and publish. Publishing requires confirm: true and the publish capability for that post type. Never deletes.',
                'input' => [
                    'post_id' => ['type' => 'integer'],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['draft', 'pending', 'publish', 'private'],
                    ],
                    'confirm' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Must be true to publish or make private.',
                    ],
                ],
                'required' => ['post_id', 'status'],
                'permission' => static fn (array $in): bool => ! empty($in['post_id']) && current_user_can('edit_post', Value::int($in['post_id'])),
                'execute' => [self::class, 'set_status'],
            ],
            'trash-content' => [
                'label' => 'Trash content',
                'description' => 'Move a post to the trash (recoverable in wp-admin). Requires confirm: true. Permanent deletion is not available through MCP.',
                'destructive' => true,
                'input' => [
                    'post_id' => ['type' => 'integer'],
                    'confirm' => [
                        'type' => 'boolean',
                        'default' => false,
                    ],
                ],
                'required' => ['post_id', 'confirm'],
                'permission' => static fn (array $in): bool => ! empty($in['post_id']) && current_user_can('delete_post', Value::int($in['post_id'])),
                'execute' => static function (array $in): WP_Error|array {
                    if (empty($in['confirm'])) {
                        return new WP_Error('uamswp_confirm', 'confirm: true is required to trash content.');
                    }

                    if (! empty($in['dry_run'])) {
                        return [
                            'dry_run' => true,
                            'would_trash' => Value::int($in['post_id']),
                        ];
                    }

                    $r = wp_trash_post(Value::int($in['post_id']));

                    return $r ? [
                        'post_id' => Value::int($in['post_id']),
                        'status' => 'trash',
                    ] : new WP_Error('uamswp_trash_failed', 'Could not trash the post.');
                },
            ],
        ];
    }

    /**
     * Shared page/post writer used by the four create/update abilities and reusable for
     * KB articles (same shape, different post type).
     *
     * @param  array<mixed>  $in
     * @param  array<mixed>  $extra_post
     * @return array<mixed>|WP_Error
     */
    public static function write(string $type, int $post_id, array $in, array $extra_post = [])
    {
        $resolver = new Reference_Resolver;
        $existing = $post_id ? get_post($post_id) : null;
        if ($post_id && (! $existing || $existing->post_type !== $type)) {
            return new WP_Error('uamswp_no_post', "No {$type} with ID {$post_id}.");
        }

        if ($existing && get_page_template_slug($existing) === self::MODULES_TEMPLATE) {
            return new WP_Error('uamswp_modules_page', 'This page uses the legacy Modules template and is read-only through MCP. Rebuild it on the default template first (see list-modules-pages).');
        }

        // Idempotent create.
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

        $post = $extra_post;
        if (isset($in['title'])) {
            $post['post_title'] = sanitize_text_field(Value::text($in['title']));
        }

        if (isset($in['slug'])) {
            $post['post_name'] = sanitize_title(Value::scalar($in['slug']));
        }

        if (isset($in['excerpt'])) {
            $post['post_excerpt'] = sanitize_textarea_field(Value::text($in['excerpt']));
        }

        if (isset($in['menu_order'])) {
            $post['menu_order'] = Value::int($in['menu_order']);
        }

        if (isset($in['parent']) && $in['parent'] !== '') {
            $parent = $resolver->post([$type], $in['parent']);
            if (is_wp_error($parent)) {
                return $parent;
            }

            // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
            // @pest-mutate-ignore: RemoveIntegerCast
            $post['post_parent'] = (int) $parent;
        }

        if (isset($in['template']) && $type === 'page') {
            $template = Value::str($in['template']);
            if ($template === self::MODULES_TEMPLATE) {
                return new WP_Error('uamswp_modules_page', 'The Modules template is not supported for new content.');
            }

            $known = array_keys(wp_get_theme()->get_page_templates(null, 'page'));
            if ($template !== 'default' && ! in_array($template, $known, true)) {
                return new WP_Error('uamswp_bad_template', 'Unknown template. Available: default, '.implode(', ', $known));
            }

            $post['page_template'] = $template;
        }

        if (! $post_id && empty($post['post_status'])) {
            $post['post_status'] = 'draft';
        }

        // Featured image.
        if (isset($in['featured_image']) && $in['featured_image'] !== '') {
            $img = $resolver->attachment($in['featured_image']);
            if (is_wp_error($img)) {
                return $img;
            }

            $meta_input = Value::expect_array($post['meta_input'] ?? []);
            // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
            // @pest-mutate-ignore: RemoveIntegerCast
            $meta_input['_thumbnail_id'] = (int) $img;
            $post['meta_input'] = $meta_input;
        }

        // Content.
        $compiled = null;
        if (isset($in['sections'])) {
            $template_for_compile = $post['page_template'] ?? ($existing ? get_page_template_slug($existing) : 'default');
            $compiler = new Block_Compiler($resolver);
            $compiled = $compiler->compile((array) $in['sections'], $post_id ?: null, $type, $type === 'page' ? Value::str($template_for_compile) : null);
            if (is_wp_error($compiled)) {
                return $compiled;
            }

            if ($existing && 'append' === ($in['content_mode'] ?? 'replace')) {
                $compiled = rtrim($existing->post_content)."\n\n".$compiled;
            }

            $post['post_content'] = $compiled;
        }

        // Posts: categories, tags, external link.
        $after_save = null;
        if ($type === 'post') {
            if (isset($in['categories'])) {
                $ids = [];
                foreach ((array) $in['categories'] as $c) {
                    $r = $resolver->term('category', $c);
                    if (is_wp_error($r)) {
                        return $r;
                    }

                    $ids[] = $r;
                }

                $post['post_category'] = $ids;
            }

            if (isset($in['tags'])) {
                $post['tags_input'] = array_map(static fn (mixed $tag): string => sanitize_text_field(Value::text($tag)), (array) $in['tags']);
            }

            if (! empty($in['external_link'])) {
                $link = esc_url_raw(Value::scalar($in['external_link']));
                $after_save = static function (int $id) use ($link): void {
                    set_post_format($id, 'link');
                    update_post_meta($id, 'post_custom_link', $link);
                };
            }
        }

        $token = ! empty($in['client_token']) ? sanitize_text_field(Value::text($in['client_token'])) : '';
        $writer = new Acf_Writer($resolver);
        $result = $writer->write(
            [
                'post_type' => $type,
                'post_id' => $post_id,
                'post' => $post,
                'fields' => (array) ($in['fields'] ?? []),
                'reject' => Clinical_Types::rejected_fields($type),
                'dry_run' => ! empty($in['dry_run']),
                'after_save' => static function (int $id) use ($after_save, $token): void {
                    if ($token) {
                        update_post_meta($id, '_uamswp_mcp_client_token', $token);
                    }

                    if ($after_save) {
                        $after_save($id);
                    }
                },
            ]
        );
        if (is_wp_error($result)) {
            return $result;
        }

        if ($compiled !== null && empty($in['dry_run'])) {
            $result['content'] = Content_Reader::content_summary($compiled, false);
        }

        if (! empty($in['dry_run']) && $compiled !== null) {
            $result['compiled_blocks'] = $compiled;
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $in
     * @return array<mixed>|WP_Error
     */
    public static function set_status(array $in)
    {
        $id = Value::int($in['post_id']);
        $status = Value::str($in['status']);
        $post = get_post($id);
        if (! $post) {
            return new WP_Error('uamswp_no_post', "No post {$id}.");
        }

        $obj = get_post_type_object($post->post_type);
        // Edit Flow (uamshealth.com) replaces core's "pending" with "pending-review" and unregisters
        // it; a post saved as "pending" there drops out of the admin status views.
        if ($status === 'pending' && ! get_post_status_object('pending') && get_post_status_object('pending-review')) {
            $status = 'pending-review';
        }

        if (in_array($status, ['publish', 'private'], true)) {
            if (! $obj) {
                return new WP_Error('uamswp_no_type', "Post type {$post->post_type} is not registered.");
            }

            if (! current_user_can(Value::str($obj->cap->publish_posts))) {
                return new WP_Error('uamswp_forbidden', 'You cannot publish '.Value::str($obj->labels->name).'. Set status to pending for review instead.', ['status' => 403]);
            }

            if (empty($in['confirm'])) {
                return new WP_Error('uamswp_confirm', 'Publishing requires confirm: true.');
            }
        }

        if (! empty($in['dry_run'])) {
            return [
                'dry_run' => true,
                'post_id' => $id,
                'from' => $post->post_status,
                'to' => $status,
            ];
        }

        $r = wp_update_post(
            [
                'ID' => $id,
                'post_status' => $status,
            ],
            true
        );
        if (is_wp_error($r)) {
            return $r;
        }

        return [
            'post_id' => $id,
            'status' => get_post_status($id),
            'permalink' => get_permalink($id),
        ];
    }
}
