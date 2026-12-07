<?php

declare(strict_types=1);
/**
 * Turns human references (names, titles, slugs, URLs) into IDs, refusing to guess.
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Reference_Resolver
{
    /**
     * @param  mixed  $ref  term ID, slug, or name.
     */
    public function term(string $taxonomy, $ref): WP_Error|int
    {
        if (! taxonomy_exists($taxonomy)) {
            return new WP_Error('uamswp_bad_taxonomy', "Taxonomy {$taxonomy} is not registered on this site.");
        }

        if (is_numeric($ref)) {
            $t = get_term((int) $ref, $taxonomy);

            return ($t && ! is_wp_error($t)) ? (int) $t->term_id : new WP_Error('uamswp_no_term', "No term {$ref} in {$taxonomy}.");
        }

        $ref = trim(Value::str($ref));
        $t = get_term_by('slug', sanitize_title($ref), $taxonomy);
        if ($t instanceof \WP_Term) {
            return (int) $t->term_id;
        }

        $t = get_term_by('name', $ref, $taxonomy);
        if ($t instanceof \WP_Term) {
            return (int) $t->term_id;
        }

        // PHPStan's WordPress stubs mark get_terms() @internal by misreading the tag on its $deprecated parameter.
        $matches = get_terms( // @phpstan-ignore function.internal (the call is the public API; the stub's tag is misplaced.)
            [
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
                'search' => $ref,
                'number' => 10,
            ]
        );
        $cands = [];
        // get_terms() returns a WP_Error only for a taxonomy that is not registered, which this
        // method refuses above; with these arguments it returns an array, so the cast changes nothing.
        // @pest-mutate-ignore: RemoveArrayCast
        foreach ((array) $matches as $m) {
            $cands[] = [
                'id' => Value::property($m, 'term_id'),
                'name' => Value::property($m, 'name'),
                'slug' => Value::property($m, 'slug'),
            ];
        }

        if (count($cands) === 1) {
            return Value::int($cands[0]['id']);
        }

        return new WP_Error(
            'uamswp_ambiguous_term',
            $cands !== [] ? "\"{$ref}\" matches several {$taxonomy} terms; use the id or slug." : "No {$taxonomy} term matches \"{$ref}\".",
            $cands
        );
    }

    /**
     * @param  string[]  $post_types  allowed types (empty = any).
     * @param  mixed  $ref  ID, slug, or title.
     */
    public function post(array $post_types, $ref): WP_Error|int
    {
        $post_types = array_values(array_filter($post_types));
        if (is_numeric($ref)) {
            $p = get_post((int) $ref);
            if (! $p || ($post_types && ! in_array($p->post_type, $post_types, true))) {
                return new WP_Error('uamswp_no_post', "No post {$ref} of type ".implode('|', $post_types).'.');
            }

            return (int) $p->ID;
        }

        $ref = trim(Value::str($ref));
        $args = Plain_Search::args(
            [
                'post_type' => $post_types ?: 'any',
                'post_status' => Plain_Search::content_statuses(),
                'posts_per_page' => 10,
                'no_found_rows' => true,
                'fields' => 'ids',
            ]
        );
        /** @var array{post_type?: string|array<int, string>, post_status?: array<int, string>, posts_per_page?: int, no_found_rows?: bool, fields?: string, suppress_filters?: bool, name?: string, title?: string, s?: string} $slug_args */
        $slug_args = array_merge($args, ['name' => sanitize_title($ref)]);
        /** @var list<int> $by_slug */
        $by_slug = get_posts($slug_args);
        if (count($by_slug) === 1) {
            return $by_slug[0];
        }

        /** @var array{post_type?: string|array<int, string>, post_status?: array<int, string>, posts_per_page?: int, no_found_rows?: bool, fields?: string, suppress_filters?: bool, name?: string, title?: string, s?: string} $title_args */
        $title_args = array_merge($args, ['title' => $ref]);
        /** @var list<int> $by_title */
        $by_title = get_posts($title_args);
        if (count($by_title) === 1) {
            return $by_title[0];
        }

        /** @var array{post_type?: string|array<int, string>, post_status?: array<int, string>, posts_per_page?: int, no_found_rows?: bool, fields?: string, suppress_filters?: bool, name?: string, title?: string, s?: string} $search_args */
        $search_args = array_merge($args, ['s' => $ref]);
        /** @var list<int> $search */
        $search = get_posts($search_args);
        $cands = [];
        foreach (array_unique(array_merge($by_title, $search)) as $post_id) {
            $cands[] = [
                'id' => $post_id,
                'title' => get_the_title($post_id),
                'type' => get_post_type($post_id),
                'status' => get_post_status($post_id),
            ];
        }

        if (count($cands) === 1) {
            return $cands[0]['id'];
        }

        return new WP_Error(
            'uamswp_ambiguous_post',
            $cands !== [] ? "\"{$ref}\" matches several posts; use the id." : "No post matches \"{$ref}\".",
            $cands
        );
    }

    /**
     * Attachment by ID or by a URL already in the media library. Remote URLs must be
     * sideloaded first through media-from-url, so that alt text is supplied deliberately.
     *
     * @param  mixed  $ref
     */
    public function attachment($ref): int|WP_Error
    {
        if (is_numeric($ref)) {
            return get_post_type((int) $ref) === 'attachment' ? (int) $ref : new WP_Error('uamswp_no_attachment', "No attachment {$ref}.");
        }

        if (is_string($ref) && filter_var($ref, FILTER_VALIDATE_URL)) {
            $id = attachment_url_to_postid($ref);
            if ($id) {
                return (int) $id;
            }

            return new WP_Error('uamswp_remote_image', 'URL is not in the media library. Use media-from-url first (alt text is required).');
        }

        return new WP_Error('uamswp_bad_attachment', 'Expected an attachment ID or media library URL.');
    }

    /**
     * @param  mixed  $ref
     */
    public function user($ref): int|WP_Error
    {
        if (is_numeric($ref)) {
            return get_userdata((int) $ref) ? (int) $ref : new WP_Error('uamswp_no_user', "No user {$ref}.");
        }

        $login = Value::str($ref);
        $u = get_user_by('login', $login) ?: get_user_by('email', $login);

        return $u ? (int) $u->ID : new WP_Error('uamswp_no_user', "No user \"{$login}\".");
    }
}
