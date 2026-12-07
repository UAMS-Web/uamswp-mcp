<?php

declare(strict_types=1);
/**
 * Tools > UAMSWP MCP Gate: the Phase 0 gate (the same test as `wp uamswp-mcp diff-provider`)
 * for servers without a command line.
 *
 * Two requests, like the command's two processes: the form post writes the twin and redirects;
 * the next page load compares it, so the compare reads what is stored rather than per-request
 * state (see Provider_Gate). The twin is a draft and is deleted after the compare unless kept.
 */

namespace UAMSWP\MCP\Admin;

use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Provider_Gate;
use UAMSWP\MCP\Services\Value;
use WP_Error;

// Runs as the file loads, before any test starts, so no test covers it.
// @pest-mutate-ignore: BooleanOrToBooleanAnd
defined('ABSPATH') || exit;

final class Gate_Page
{
    const SLUG = 'uamswp-mcp-gate';

    const ACTION = 'uamswp_mcp_gate';

    const ABILITY = 'uamswp/phase0-gate';

    public static function hooks(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_'.self::ACTION, [self::class, 'handle_write']);
    }

    public static function menu(): void
    {
        if (post_type_exists('provider')) {
            $hook = add_management_page('UAMSWP MCP Gate', 'UAMSWP MCP Gate', 'manage_options', self::SLUG, [self::class, 'render']);
            add_action('load-'.$hook, [self::class, 'on_load']);
        }
    }

    /** Step 2 runs before any output, so a bad nonce gets a real 403 and a reload shows the stored result. */
    public static function on_load(): void
    {
        if (! isset($_GET['step']) || $_GET['step'] !== 'compare' || ! self::allowed()) {
            return;
        }
        check_admin_referer(self::ACTION.'_compare');
        self::run_compare();
        wp_safe_redirect(self::page_url());
        exit;
    }

    /** Site admins who can also create providers (the twin is written as the current user). */
    private static function allowed(): bool
    {
        $type = get_post_type_object('provider');

        return $type && current_user_can('manage_options') && current_user_can(Value::str($type->cap->create_posts)) && current_user_can(Value::str($type->cap->delete_posts));
    }

    private static function key(string $what): string
    {
        return 'uamswp_mcp_gate_'.$what.'_'.get_current_user_id();
    }

    /**
     * @param  array<mixed>  $args
     */
    private static function page_url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('tools.php'));
    }

    /** Step 1 (form post): write the twin, then send the browser to step 2. */
    public static function handle_write(): void
    {
        if (! self::allowed()) {
            wp_die('You need to be a site administrator who can create and delete providers.', 403);
        }
        check_admin_referer(self::ACTION);
        // absint() turns any non-numeric default into 0, as it does '', so the default cannot change the result.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $ref = absint(Value::int(wp_unslash($_POST['reference_other'] ?? ''))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Value::int() and absint() leave only a number.
        // absint() turns any non-numeric default into 0, as it does '', so the default cannot change the result.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $ref = $ref ?: absint(Value::int(wp_unslash($_POST['reference'] ?? ''))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Value::int() and absint() leave only a number.
        $keep = ! empty($_POST['keep']);
        if (! $ref || get_post_type($ref) !== 'provider') {
            self::finish($ref, new WP_Error('uamswp_gate', 'Pick a provider, or enter a provider ID.'), 0, 0);

            return;
        }
        $start = microtime(true);
        $gate = new Provider_Gate;
        $built = $gate->build_input($ref);
        $twin = $gate->write_twin($ref, $built['input']);
        if (is_wp_error($twin)) {
            $data = $twin->get_error_data();
            self::finish($ref, new WP_Error('uamswp_gate', 'The writer could not save the twin: '.($data ? wp_json_encode($data) : $twin->get_error_message())), 0, microtime(true) - $start);

            return;
        }
        set_transient(
            self::key('pending'),
            [
                'reference' => $ref,
                'twin' => $twin,
                'keep' => $keep,
                'fields' => count($built['input']),
                'skipped' => $built['skipped'],
                'seconds' => microtime(true) - $start,
            ],
            HOUR_IN_SECONDS
        );
        // wp_nonce_url() escapes & for HTML, which breaks a redirect; build the URL raw.
        wp_safe_redirect(
            self::page_url(
                [
                    'step' => 'compare',
                    '_wpnonce' => wp_create_nonce(self::ACTION.'_compare'),
                ]
            )
        );
        exit;
    }

    /** Step 2: compare, delete the twin unless kept, keep the result for display. */
    private static function run_compare(): void
    {
        $pending = get_transient(self::key('pending'));
        delete_transient(self::key('pending'));
        if (! is_array($pending)) {
            return; // Already compared (page reloaded) or expired; the stored result, if any, still shows.
        }
        $ref = Value::int($pending['reference']);
        $twin = Value::int($pending['twin']);
        // Only ever compare or delete a draft twin this screen made.
        $tp = get_post($twin);
        if (! $tp || $tp->post_type !== 'provider' || $tp->post_status !== 'draft' || ! str_ends_with($tp->post_title, Provider_Gate::TWIN_SUFFIX)) {
            self::finish($ref, new WP_Error('uamswp_gate', 'The twin #'.$twin.' is no longer a draft twin; nothing compared.'), $twin, Value::float($pending['seconds']));

            return;
        }
        $start = microtime(true);
        $out = (new Provider_Gate)->compare($ref, $twin);
        $notes = array_merge(
            array_map(
                static fn ($s): string => 'Skipped '.Value::str($s).'.',
                (array) $pending['skipped']
            ),
            ['Twin #'.$twin.' written with '.Value::int($pending['fields']).' fields.'],
            $out['notes']
        );
        if (empty($pending['keep'])) {
            $gone = Provider_Gate::remove_twin($twin);
            $notes[] = is_wp_error($gone)
                ? $gone->get_error_message()
                : sprintf('Twin deleted, and taken out of %d list(s) and %d table row(s).', $gone['lists'], $gone['rows']);
        } else {
            $notes[] = 'Twin kept as a draft: '.get_edit_post_link($twin, 'raw');
        }
        self::finish($ref, $out['diffs'], $twin, Value::float($pending['seconds']) + microtime(true) - $start, $notes);
    }

    /**
     * Store the outcome for display and record it in the audit log.
     *
     * @param  array<mixed>|WP_Error  $diffs
     * @param  array<mixed>  $notes
     */
    private static function finish(int $ref, $diffs, int $twin, float $seconds, array $notes = []): void
    {
        $error = is_wp_error($diffs) ? $diffs->get_error_message() : '';
        $diffs = is_wp_error($diffs) ? [] : $diffs;
        $passed = $error === '' && ! $diffs;
        set_transient(
            self::key('result'),
            [
                'reference' => $ref,
                'twin' => $twin,
                'passed' => $passed,
                'error' => $error,
                'diffs' => $diffs,
                'notes' => $notes,
                'time' => current_time('mysql'),
            ],
            DAY_IN_SECONDS
        );
        if ($error !== '') {
            $message = $error;
        } else {
            $message = $passed ? 'Phase 0 gate PASSED.' : count($diffs).' difference(s). Phase 0 gate FAILED.';
        }
        // No post_id in the result: the reference must not get the "touched through MCP" badge.
        Audit_Log::record(self::ABILITY, ['reference' => $ref], $passed ? ['message' => $message] : new WP_Error('uamswp_gate', $message), $seconds);
        if ($error !== '' && ! headers_sent() && doing_action('admin_post_'.self::ACTION)) {
            wp_safe_redirect(self::page_url());
            exit;
        }
    }

    public static function render(): void
    {
        if (! self::allowed()) {
            echo '<div class="wrap"><h1>UAMSWP MCP Gate</h1><p>You need to be a site administrator who can create and delete providers.</p></div>';

            return;
        }
        $result = get_transient(self::key('result'));
        $recent = get_posts(
            [
                'post_type' => 'provider',
                'post_status' => 'publish',
                'posts_per_page' => 10,
                'orderby' => 'ID', // Creation order; a post date can be changed by hand.
                'order' => 'DESC',
            ]
        );
        ?>
		<div class="wrap">
			<h1>UAMSWP MCP Gate</h1>
			<p>Checks that the MCP plugin saves a provider exactly the way the admin form does. It copies a provider into a new <strong>draft</strong> through the plugin, compares every field with the original, then deletes the draft and takes it back out of every list it was added to. The original provider is not changed. Same test as <code>wp uamswp-mcp diff-provider</code>.</p>

			<?php if (is_array($result)) { ?>
				<?php $ref_title = get_the_title(Value::int($result['reference'])); ?>
				<div class="notice <?php echo $result['passed'] ? 'notice-success' : 'notice-error'; ?> inline" style="padding:8px 12px">
					<p style="font-size:1.2em"><strong><?php echo $result['passed'] ? 'PASSED' : 'FAILED'; ?></strong>
					for #<?php echo esc_html((string) Value::int($result['reference'])); ?> <?php echo esc_html($ref_title); ?>
					<span style="color:#666">(<?php echo esc_html(Value::str($result['time'])); ?>)</span></p>
					<?php if ($result['error']) { ?>
						<p><?php echo esc_html(Value::str($result['error'])); ?></p>
					<?php } elseif ($result['passed']) { ?>
						<p>No differences.</p>
					<?php } else { ?>
						<p><?php echo count(Value::expect_array($result['diffs'])); ?> difference(s):</p>
					<?php } ?>
				</div>
				<?php if ($result['diffs']) { ?>
					<table class="widefat striped" style="max-width:1100px">
						<thead><tr><th>What</th><th>Original</th><th>Copy made by the plugin</th></tr></thead>
						<tbody>
						<?php foreach (Value::expect_array($result['diffs']) as $d) { ?>
							<?php $d = Value::row($d); ?>
							<tr><td><code><?php echo esc_html(Value::str($d['what'])); ?></code></td><td><?php echo esc_html(Value::str($d['reference'])); ?></td><td><?php echo esc_html(Value::str($d['twin'])); ?></td></tr>
						<?php } ?>
						</tbody>
					</table>
				<?php } ?>
				<?php if ($result['notes']) { ?>
					<ul style="list-style:disc;margin-left:20px">
						<?php foreach (Value::expect_array($result['notes']) as $n) { ?>
							<li><?php echo esc_html(Value::str($n)); ?></li>
						<?php } ?>
					</ul>
				<?php } ?>
			<?php } ?>

			<h2>Run the gate</h2>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
				<?php wp_nonce_field(self::ACTION); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="uamswp-gate-ref">Provider</label></th>
						<td>
							<select id="uamswp-gate-ref" name="reference">
								<?php foreach ($recent as $p) { ?>
									<option value="<?php echo (int) $p->ID; ?>">#<?php echo (int) $p->ID; ?> <?php echo esc_html($p->post_title); ?> (<?php echo esc_html((string) get_the_date('Y-m-d', $p)); ?>)</option>
								<?php } ?>
							</select>
							<p class="description">The 10 most recently created published providers (the date shown can be edited, so it may be older). Use one created recently in the admin form; older providers can fail on data saved by older versions of the site.</p>
							<p><label>Or provider ID: <input type="number" min="1" name="reference_other" class="small-text" style="width:8em"></label></p>
						</td>
					</tr>
					<tr>
						<th scope="row">Copy</th>
						<td><label><input type="checkbox" name="keep" value="1"> Keep the draft copy instead of deleting it</label></td>
					</tr>
				</table>
				<?php submit_button('Run gate'); ?>
			</form>
		</div>
		<?php
    }
}
