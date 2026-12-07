<?php

declare(strict_types=1);
/**
 * Media sideloading with mandatory alt text and optional credit.
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Media
{
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; MediaTest pins the limit at exactly 20 MB and one byte over it.
    // @pest-mutate-ignore: IncrementInteger, DecrementInteger
    const MAX_BYTES = 20971520; // 20 MB

    /**
     * @param  array<mixed>  $args  {url, alt, title?, caption?, credit?, source_url?, source_name?, attach_to?}
     * @return array<mixed>|WP_Error
     */
    public static function from_url(array $args)
    {
        $url = esc_url_raw(Value::str($args['url'] ?? ''));
        $alt = trim(Value::str($args['alt'] ?? ''));
        if (! $url || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return new WP_Error('uamswp_bad_url', 'A valid http(s) URL is required.');
        }

        if ($alt === '' && empty($args['decorative'])) {
            return new WP_Error('uamswp_alt_required', 'Alt text is required (or set decorative: true for a purely decorative image).');
        }

        if (! current_user_can('upload_files')) {
            return new WP_Error('uamswp_forbidden', 'You cannot upload files.', ['status' => 403]);
        }

        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/media.php';
        require_once ABSPATH.'wp-admin/includes/image.php';

        $head = wp_safe_remote_head($url, ['timeout' => 15]);
        if (! is_wp_error($head)) {
            $len = (int) wp_remote_retrieve_header($head, 'content-length');
            if ($len > self::MAX_BYTES) {
                return new WP_Error('uamswp_too_large', 'File exceeds 20 MB.');
            }
        }

        $tmp = download_url($url, 60);
        if (is_wp_error($tmp)) {
            return $tmp;
        }

        // The HEAD request can fail or report no length, or the wrong one, so the limit
        // is checked again against the downloaded file.
        if (filesize($tmp) > self::MAX_BYTES) {
            wp_delete_file($tmp);

            return new WP_Error('uamswp_too_large', 'File exceeds 20 MB.');
        }

        $file = [
            'name' => sanitize_file_name(basename(wp_parse_url($url, PHP_URL_PATH) ?: 'upload')),
            'tmp_name' => $tmp,
        ];
        $attach_to = Value::int($args['attach_to'] ?? 0);
        $post_data = [];
        if (! empty($args['title'])) {
            $post_data['post_title'] = sanitize_text_field(Value::text($args['title']));
        }

        if (! empty($args['caption'])) {
            $post_data['post_excerpt'] = sanitize_text_field(Value::text($args['caption']));
        }

        $id = media_handle_sideload($file, $attach_to, null, $post_data);
        if (is_wp_error($id)) {
            wp_delete_file($tmp);

            return $id;
        }

        update_post_meta($id, '_wp_attachment_image_alt', $alt);
        // Theme media-credit conventions (lib/media-credit.php).
        if (! empty($args['credit'])) {
            update_post_meta($id, '_media_credit', sanitize_text_field(Value::text($args['credit'])));
        }

        if (! empty($args['source_url'])) {
            update_post_meta($id, '_wp_attachment_source_url', esc_url_raw(Value::scalar($args['source_url'])));
        }

        if (! empty($args['source_name'])) {
            update_post_meta($id, '_wp_attachment_source_name', sanitize_text_field(Value::text($args['source_name'])));
        }

        $meta = wp_get_attachment_metadata($id);

        return [
            'attachment_id' => (int) $id,
            'url' => wp_get_attachment_url($id),
            'width' => (int) ($meta['width'] ?? 0),
            'height' => (int) ($meta['height'] ?? 0),
            'mime' => get_post_mime_type($id),
            'alt' => $alt,
        ];
    }
}

// cspell:ignore filesize sideload sideloading
