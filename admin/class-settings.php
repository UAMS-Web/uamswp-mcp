<?php

declare(strict_types=1);
/**
 * Settings screen: allowed users, enabled categories, rate limits, audit viewer.
 */

namespace UAMSWP\MCP\Admin;

use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Value;

// Runs as the file loads, before any test starts, so no test covers it.
// @pest-mutate-ignore: BooleanOrToBooleanAnd
defined('ABSPATH') || exit;

final class Settings
{
    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_init', [self::class, 'register']);
        add_filter('manage_pages_columns', [self::class, 'origin_column']);
        add_filter('manage_posts_columns', [self::class, 'origin_column']);
        add_action('manage_pages_custom_column', [self::class, 'origin_cell'], 10, 2);
        add_action('manage_posts_custom_column', [self::class, 'origin_cell'], 10, 2);
        // Admin Columns Pro replaces the list columns with saved views (4 for pages, about 40 for
        // providers on uamshealth.com), so the MCP column rarely shows, and many provider views have
        // no Title column. Every view has a primary column (the one with Edit | Trash), so the rows
        // of AI-touched posts get a class and a small style puts the label there.
        add_filter('post_class', [self::class, 'origin_row_class'], 10, 3);
        add_action('admin_head-edit.php', [self::class, 'origin_row_style']);
    }

    public static function menu(): void
    {
        add_options_page('UAMSWP MCP', 'UAMSWP MCP', 'manage_options', 'uamswp-mcp', [self::class, 'render']);
    }

    public static function register(): void
    {
        register_setting(
            'uamswp_mcp',
            Plugin::OPTION,
            [
                'type' => 'array',
                'sanitize_callback' => [self::class, 'sanitize'],
                'default' => Plugin::default_settings(),
            ]
        );
    }

    /**
     * @param  mixed  $in
     * @return array<mixed>
     */
    public static function sanitize($in): array
    {
        $in = is_array($in) ? $in : [];
        $out = Plugin::default_settings();
        $out['allowed_users'] = self::user_ids($in['allowed_users'] ?? []);
        // The page sends the IDs it listed. An allowed user it did not list (no editing rights now,
        // or past the first 500) had no checkbox to submit, so keep them: a save changes only the
        // users it showed (#68). Without that list, as from code or WP-CLI, the given list is final.
        if (isset($in['shown_users'])) {
            $kept = array_diff(self::user_ids(Plugin::settings()['allowed_users']), self::user_ids(explode(',', Value::str($in['shown_users']))));
            $out['allowed_users'] = array_values(array_unique(array_merge($out['allowed_users'], $kept)));
        }

        $out['enabled_categories'] = array_values(array_intersect(array_keys(Registry::categories()), Value::strings((array) ($in['enabled_categories'] ?? []))));
        $out['rate_limit_reads'] = max(0, Value::int($in['rate_limit_reads'] ?? 120));
        $out['rate_limit_writes'] = max(0, Value::int($in['rate_limit_writes'] ?? 20));
        $out['audit_retention'] = max(7, Value::int($in['audit_retention'] ?? 180));
        $out['brandorg_editable'] = ! empty($in['brandorg_editable']);

        return $out;
    }

    /**
     * @param  mixed  $ids
     * @return int[] Nonzero integer IDs.
     */
    private static function user_ids($ids): array
    {
        return array_values(array_filter(array_map(Value::int(...), (array) $ids)));
    }

    /**
     * The audit table's Post cell. A deleted post, or one this user cannot edit, has no edit URL,
     * so it shows the number alone.
     */
    private static function post_cell(int $post_id): string
    {
        if (! $post_id) {
            return '';
        }

        $edit = get_edit_post_link($post_id);

        return $edit ? '<a href="'.esc_url($edit).'">#'.$post_id.'</a>' : '#'.$post_id;
    }

    /**
     * The users the page lists: everyone Plugin::can_edit_any_content() accepts, that is anyone
     * who can edit posts or, where Find-a-Doc is active, providers (a doc_editor can only edit
     * providers; #68).
     *
     * @return array<object> WP_User objects: ID, display_name, user_login and roles are read.
     */
    private static function eligible_users(): array
    {
        $caps = ['edit_posts'];
        $provider = get_post_type_object('provider');
        if ($provider) {
            $caps[] = Value::str($provider->cap->edit_posts);
        }

        return array_map(
            Value::expect_object(...),
            get_users(
                [
                    'capability__in' => array_unique($caps),
                    'orderby' => 'display_name',
                    'number' => 500,
                ]
            )
        );
    }

    public static function render(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $s = Plugin::settings();
        $users = self::eligible_users();
        $shown = array_map(static fn (object $u): int => Value::int(Value::property($u, 'ID')), $users);
        $unlisted = array_diff(self::user_ids($s['allowed_users']), $shown);
        $live = Registry::active_categories();
        ?>
		<div class="wrap">
			<h1>UAMSWP MCP</h1>
			<p>Endpoint: <code><?php echo esc_html(rest_url('mcp/uamswp')); ?></code>. Connect with an Application Password over HTTPS. Only users listed below can reach the transport; with no one listed, administrators only.</p>
			<form method="post" action="options.php">
				<?php settings_fields('uamswp_mcp'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Allowed users</th>
						<td>
							<?php foreach ($users as $u) { ?>
								<label style="display:block"><input type="checkbox" name="<?php echo esc_attr(Plugin::OPTION); ?>[allowed_users][]" value="<?php echo esc_attr((string) Value::int(Value::property($u, 'ID'))); ?>" <?php checked(in_array(Value::property($u, 'ID'), Value::expect_array($s['allowed_users']), true)); ?>> <?php echo esc_html(Value::str(Value::property($u, 'display_name')).' ('.Value::str(Value::property($u, 'user_login')).', '.implode(', ', Value::strings(Value::expect_array(Value::property($u, 'roles')))).')'); ?></label>
							<?php } ?>
							<input type="hidden" name="<?php echo esc_attr(Plugin::OPTION); ?>[shown_users]" value="<?php echo esc_attr(implode(',', $shown)); ?>">
							<p class="description">Lists everyone who can edit posts or providers.</p>
							<?php if ($unlisted !== []) { ?>
								<p class="description">Also allowed, not listed above: <?php echo esc_html(implode(', ', array_map(static fn (int $id): string => get_userdata($id)->user_login ?? '#'.$id, $unlisted))); ?>. Saving keeps them.</p>
							<?php } ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Enabled categories</th>
						<td>
							<?php foreach (Registry::categories() as $slug => $cat) { ?>
								<label style="display:block"><input type="checkbox" name="<?php echo esc_attr(Plugin::OPTION); ?>[enabled_categories][]" value="<?php echo esc_attr($slug); ?>" <?php checked(empty($s['enabled_categories']) || in_array($slug, Value::expect_array($s['enabled_categories']), true)); ?>> <?php echo esc_html($cat['label']); ?> <?php echo in_array($slug, $live, true) ? '<span style="color:#2e7d32">(live)</span>' : '<span style="color:#888">(integration not detected)</span>'; ?></label>
							<?php } ?>
							<p class="description">Leave all checked to enable every detected integration.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Rate limits per user per minute</th>
						<td>
							Reads <input type="number" min="0" name="<?php echo esc_attr(Plugin::OPTION); ?>[rate_limit_reads]" value="<?php echo esc_attr((string) Value::int($s['rate_limit_reads'])); ?>">
							Writes <input type="number" min="0" name="<?php echo esc_attr(Plugin::OPTION); ?>[rate_limit_writes]" value="<?php echo esc_attr((string) Value::int($s['rate_limit_writes'])); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row">Audit retention (days)</th>
						<td><input type="number" min="7" name="<?php echo esc_attr(Plugin::OPTION); ?>[audit_retention]" value="<?php echo esc_attr((string) Value::int($s['audit_retention'])); ?>"></td>
					</tr>
					<?php if (post_type_exists('provider')) { ?>
					<tr>
						<th scope="row">Provider Brand organization</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr(Plugin::OPTION); ?>[brandorg_editable]" value="1" <?php checked(! empty($s['brandorg_editable'])); ?>> Show the Brand tab on the provider edit screen so editors can see and change Brand organization</label>
							<p class="description">Off (the default) keeps it hidden, as Find-a-Doc does. The values stay saved either way; turning this on only makes them visible and editable. With it on, saving a provider in the admin form also saves this field.</p>
						</td>
					</tr>
					<?php } ?>
				</table>
				<?php submit_button(); ?>
			</form>
			<h2>Recent activity</h2>
			<table class="widefat striped">
				<thead><tr><th>When (UTC)</th><th>User</th><th>Ability</th><th>Post</th><th>Outcome</th><th>ms</th><th>Message</th></tr></thead>
				<tbody>
				<?php foreach (Audit_Log::recent(50) as $row) { ?>
					<?php $row = Value::row($row); ?>
					<tr>
						<td><?php echo esc_html(Value::str($row['created_at'])); ?></td>
						<td><?php echo esc_html(get_the_author_meta('user_login', Value::int($row['user_id']))); ?></td>
						<td><code><?php echo esc_html(Value::str($row['ability'])); ?></code></td>
						<td><?php echo self::post_cell(Value::int($row['post_id'])); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in post_cell().?></td>
						<td><?php echo esc_html(Value::str($row['outcome'])); ?></td>
						<td><?php echo esc_html((string) Value::int($row['duration_ms'])); ?></td>
						<td><?php echo esc_html(mb_substr(Value::str($row['message']), 0, 120)); ?></td>
					</tr>
				<?php } ?>
				</tbody>
			</table>
		</div>
		<?php
    }

    /**
     * @param  array<mixed>  $cols
     * @return array<mixed>
     */
    public static function origin_column(array $cols): array
    {
        $cols['uamswp_mcp'] = 'MCP';

        return $cols;
    }

    /**
     * @param  string[]  $classes
     * @param  string[]  $css_class
     * @param  int  $post_id
     * @return string[]
     */
    public static function origin_row_class($classes, $css_class = [], $post_id = 0): array
    {
        $classes = (array) $classes;
        if (is_admin() && $post_id && get_post_meta((int) $post_id, Audit_Log::META, true)) {
            $classes[] = 'uamswp-mcp-ai';
        }

        return $classes;
    }

    public static function origin_row_style(): void
    {
        echo '<style>.wp-list-table tr.uamswp-mcp-ai .column-primary::after{content:"AI-assisted";display:inline-block;margin-left:6px;padding:0 6px;border-radius:3px;background:#9d2235;color:#fff;font-size:11px;font-weight:600;line-height:18px}</style>';
    }

    public static function origin_cell(string $col, int $post_id): void
    {
        if ($col !== 'uamswp_mcp') {
            return;
        }
        $raw = get_post_meta($post_id, Audit_Log::META, true);
        if (! $raw) {
            return;
        }
        $o = json_decode(Value::scalar($raw), true);
        if (is_array($o)) {
            echo '<span title="'.esc_attr(Value::str($o['ability'] ?? '').' by user '.Value::str($o['user'] ?? '')).'" style="color:#9d2235;font-weight:600">AI-assisted</span><br><small>'.esc_html(human_time_diff(Value::int($o['time'] ?? time()))).' ago</small>';
        }
    }
}
