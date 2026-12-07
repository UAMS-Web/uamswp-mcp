<?php

declare(strict_types=1);
/**
 * Tools > AI Changes: administrators approve or reject AI edits to live content and undo
 * applied AI changes (see Services\Review_Queue).
 */

namespace UAMSWP\MCP\Admin;

use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;

// Runs as the file loads, before any test starts, so no test covers it.
// @pest-mutate-ignore: BooleanOrToBooleanAnd
defined('ABSPATH') || exit;

final class Review_Page
{
    const SLUG = 'uamswp-mcp-changes';

    const ACTION = 'uamswp_mcp_change';

    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_'.self::ACTION, [self::class, 'handle']);
        add_action('admin_notices', [self::class, 'waiting_notice']);
    }

    public static function menu(): void
    {
        $waiting = current_user_can('manage_options') ? Review_Queue::count('held') : 0;
        // Review_Queue::count() is declared to return int, so the cast changes nothing.
        // @pest-mutate-ignore: RemoveIntegerCast
        $label = 'AI Changes'.($waiting ? ' <span class="awaiting-mod">'.(int) $waiting.'</span>' : '');
        add_management_page('AI Changes', $label, 'manage_options', self::SLUG, [self::class, 'render']);
    }

    private static function url(): string
    {
        return add_query_arg(['page' => self::SLUG], admin_url('tools.php'));
    }

    /** Dashboard and list screens: tell administrators when AI changes are waiting. */
    public static function waiting_notice(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $screen = get_current_screen();
        if (! $screen || ! in_array($screen->base, ['dashboard', 'edit'], true)) {
            return;
        }

        $n = Review_Queue::count('held');
        if ($n) {
            // Review_Queue::count() is declared to return int, so the cast changes nothing.
            // @pest-mutate-ignore: RemoveIntegerCast
            echo '<div class="notice notice-warning"><p><strong>'.(int) $n.' AI '.($n === 1 ? 'change is' : 'changes are').' waiting for review.</strong> <a href="'.esc_url(self::url()).'">Review in Tools &gt; AI Changes</a></p></div>';
        }
    }

    public static function handle(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die('Only site administrators can review AI changes.', 403);
        }

        $id = absint(Value::int(wp_unslash($_POST['change_id'] ?? 0))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Value::int() and absint() leave only a number.
        $op = sanitize_key(Value::text(wp_unslash($_POST['op'] ?? ''))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is applied.
        check_admin_referer(self::ACTION.'_'.$op.'_'.$id);
        switch ($op) {
            case 'approve':
                $r = Review_Queue::approve($id);
                $msg = is_wp_error($r) ? 'Change #'.$id.' could not be applied: '.$r->get_error_message() : 'Change #'.$id.' approved and applied.';
                break;
            case 'reject':
                $msg = Review_Queue::reject($id, sanitize_text_field(Value::text(wp_unslash($_POST['note'] ?? '')))) ? 'Change #'.$id.' rejected; nothing was changed.' : 'Change #'.$id.' is not waiting for review.'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() is applied.
                break;
            case 'undo':
            case 'undo_anyway':
                $r = Review_Queue::undo($id, $op === 'undo_anyway');
                if (is_wp_error($r)) {
                    $msg = 'Change #'.$id.' was not undone. '.$r->get_error_message().($r->get_error_code() === 'uamswp_changed_since' ? ' Use "Undo anyway" to undo it regardless.' : '');
                } else {
                    $msg = 'Change #'.$id.' undone: '.count($r['restored']).' record(s) restored'.($r['trashed'] ? ', '.count($r['trashed']).' new record(s) moved to the trash' : '').'.';
                }

                break;
            default:
                $msg = 'Unknown action.';
        }

        set_transient('uamswp_mcp_change_msg_'.get_current_user_id(), $msg, 300);
        wp_safe_redirect(self::url());
        exit;
    }

    /** The undo buttons, or why the change can no longer be undone (#93). */
    private static function undo_cell(int $id): string
    {
        $blocked = Review_Queue::undo_blocked($id);
        if ($blocked !== null) {
            return '<span class="description" style="white-space:normal">Can no longer be undone. '.esc_html($blocked).'</span>';
        }

        return self::button($id, 'undo', 'Undo').self::button($id, 'undo_anyway', 'Undo anyway', 'button-link');
    }

    /** What failed in an applied change that saved only part of what was asked (#26). */
    private static function failure_note(string $message): string
    {
        return $message === '' ? '' : '<p class="description" style="white-space:normal">A later step failed, so only part of this change may be saved: '.esc_html($message).'</p>';
    }

    private static function button(int $id, string $op, string $label, string $css = 'button'): string
    {
        return '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline">'
            .'<input type="hidden" name="action" value="'.esc_attr(self::ACTION).'">'
            .'<input type="hidden" name="op" value="'.esc_attr($op).'">'
            .'<input type="hidden" name="change_id" value="'.$id.'">'
            .wp_nonce_field(self::ACTION.'_'.$op.'_'.$id, '_wpnonce', true, false)
            .'<button type="submit" class="'.esc_attr($css).'">'.esc_html($label).'</button></form> ';
    }

    private static function who(int $user_id): string
    {
        $u = get_userdata($user_id);

        return $u ? $u->display_name : 'user #'.$user_id;
    }

    private static function posts(string $ids): string
    {
        $out = [];
        foreach (array_filter(array_map(intval(...), explode(',', $ids))) as $id) {
            $link = get_edit_post_link($id);
            $title = get_the_title($id);
            $title = $title !== '' ? $title : '#'.$id;
            $out[] = $link ? '<a href="'.esc_url($link).'">'.esc_html($title).'</a>' : esc_html('#'.$id);
        }

        return implode(', ', $out);
    }

    /**
     * What the held call asks for, field by field, with the current value where there is one.
     *
     * @param  array<mixed>  $row
     */
    private static function proposal(array $row): string
    {
        $in = (array) json_decode(Value::str($row['input']), true);
        $post_id = Value::int($in['post_id'] ?? 0);
        $lines = [];
        foreach ($in as $k => $v) {
            if (in_array($k, ['post_id', 'fields', 'dry_run', 'client_token'], true)) {
                continue;
            }

            $lines[] = '<li><code>'.esc_html($k).'</code>: '.esc_html(self::short($v)).'</li>';
        }

        foreach ((array) ($in['fields'] ?? []) as $name => $v) {
            $now = $post_id && function_exists('get_field') ? get_field($name, $post_id, false) : null;
            $lines[] = '<li><code>'.esc_html($name).'</code>: '.esc_html(self::short($now)).' <strong>&rarr;</strong> '.esc_html(self::short($v)).'</li>';
        }

        return '<ul style="margin:0">'.implode('', $lines).'</ul>';
    }

    /** @param mixed $v */
    private static function short($v): string
    {
        $s = is_scalar($v) || $v === null ? (string) $v : (string) wp_json_encode($v);
        $s = wp_strip_all_tags($s);
        if ($s === '') {
            return '(empty)';
        }

        return mb_strlen($s) > 140 ? mb_substr($s, 0, 137).'...' : $s;
    }

    public static function render(): void
    {
        if (! current_user_can('manage_options')) {
            echo '<div class="wrap"><h1>AI Changes</h1><p>Only site administrators can review AI changes.</p></div>';

            return;
        }

        $msg = get_transient('uamswp_mcp_change_msg_'.get_current_user_id());
        delete_transient('uamswp_mcp_change_msg_'.get_current_user_id());
        echo '<div class="wrap"><h1>AI Changes</h1>';
        if ($msg) {
            echo '<div class="notice notice-info inline"><p>'.esc_html(Value::str($msg)).'</p></div>';
        }

        echo '<p>Changes made through the AI tools (MCP). Edits to live content wait here until an administrator approves them. New drafts and edits to drafts are applied right away. Applied changes can be undone, except where the list below says why not.</p>';

        echo '<h2>Waiting for review</h2>';
        $held = Review_Queue::list('held');
        if ($held === []) {
            echo '<p>Nothing is waiting.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>#</th><th>Asked by</th><th>When (UTC)</th><th>Tool</th><th>Live records</th><th>Change</th><th></th></tr></thead><tbody>';
            foreach ($held as $r) {
                echo '<tr><td>'.Value::int($r['id']).'</td><td>'.esc_html(self::who(Value::int($r['user_id']))).'</td><td>'.esc_html(Value::str($r['created_at'])).'</td><td><code>'.esc_html(Value::str($r['ability'])).'</code></td><td>'.self::posts(Value::str($r['target_ids'])).'</td><td>'.self::proposal($r).'</td><td style="white-space:nowrap">' // phpcs:ignore WordPress.Security.EscapeOutput
                    .self::button(Value::int($r['id']), 'approve', 'Approve', 'button button-primary').self::button(Value::int($r['id']), 'reject', 'Reject').'</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
            }

            echo '</tbody></table>';
        }

        echo '<h2>Applied changes</h2><p class="description">Undo puts every record the change touched back the way it was, and moves records it created to the trash.</p>';
        $applied = Review_Queue::list('applied', 50);
        if ($applied === []) {
            echo '<p>None yet.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>#</th><th>By</th><th>When (UTC)</th><th>Tool</th><th>Records touched</th><th>Approved by</th><th></th></tr></thead><tbody>';
            foreach ($applied as $r) {
                echo '<tr><td>'.Value::int($r['id']).'</td><td>'.esc_html(self::who(Value::int($r['user_id']))).'</td><td>'.esc_html(Value::str($r['created_at'])).'</td><td><code>'.esc_html(Value::str($r['ability'])).'</code></td><td>'.self::posts(Value::str($r['target_ids'])).'</td><td>'.($r['reviewed_by'] ? esc_html(self::who(Value::int($r['reviewed_by']))) : '(draft, no review needed)').'</td><td style="white-space:nowrap">' // phpcs:ignore WordPress.Security.EscapeOutput
                    .self::undo_cell(Value::int($r['id'])).self::failure_note(Value::str($r['message'])).'</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
            }

            echo '</tbody></table>';
        }

        echo '<h2>Closed</h2>';
        $closed = array_merge(Review_Queue::list('rejected', 20), Review_Queue::list('undone', 20), Review_Queue::list('failed', 20));
        if ($closed === []) {
            echo '<p>None.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>#</th><th>Status</th><th>By</th><th>Tool</th><th>Records</th><th>Note</th></tr></thead><tbody>';
            foreach ($closed as $r) {
                echo '<tr><td>'.Value::int($r['id']).'</td><td>'.esc_html(Value::str($r['status'])).'</td><td>'.esc_html(self::who(Value::int($r['user_id']))).'</td><td><code>'.esc_html(Value::str($r['ability'])).'</code></td><td>'.self::posts(Value::str($r['target_ids'])).'</td><td>'.esc_html(Value::str($r['message'])).'</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
            }

            echo '</tbody></table>';
        }

        echo '</div>';
    }
}
