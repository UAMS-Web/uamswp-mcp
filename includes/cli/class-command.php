<?php

declare(strict_types=1);
/**
 * WP-CLI: wp uamswp-mcp <subcommand>
 */

namespace UAMSWP\MCP\Cli;

use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Provider_Gate;
use UAMSWP\MCP\Services\Value;
use WP_CLI;

use function WP_CLI\Utils\format_items;

defined('ABSPATH') || exit;

final class Command
{
    /**
     * List the abilities registered on this site.
     *
     * ## EXAMPLES
     *     wp uamswp-mcp abilities
     */
    public function abilities(): void
    {
        wp_get_abilities();
        $rows = [];
        foreach (Registry::registered_names() as $name) {
            $a = wp_get_ability($name);
            $rows[] = [
                'ability' => $name,
                'category' => $a instanceof \WP_Ability ? Value::call($a, 'get_category') : '',
                'label' => $a instanceof \WP_Ability ? Value::call($a, 'get_label') : '',
            ];
        }

        format_items('table', $rows, ['ability', 'category', 'label']);
    }

    /**
     * Run one ability from the shell, as a user.
     *
     * ## OPTIONS
     * <ability>
     * : Short name, e.g. describe-site, create-page
     *
     * [--input=<json>]
     * : JSON object of inputs.
     *
     * Run as a user with WP-CLI's global --user flag (required).
     *
     * ## EXAMPLES
     *     wp uamswp-mcp run describe-site --user=bpmore
     *     wp uamswp-mcp run create-page --user=bpmore --input='{"title":"Test","dry_run":true}'
     *
     * @param  array<mixed>  $args
     * @param  array<mixed>  $assoc
     */
    public function run(array $args, array $assoc): void
    {
        $this->become(Value::expect_string($assoc['user'] ?? ''));
        wp_get_abilities();
        $name = Value::str($args[0]);
        $ability = wp_get_ability('uamswp/'.$name);
        if (! $ability instanceof \WP_Ability) {
            WP_CLI::error('Unknown ability uamswp/'.$name);
        }

        $input = isset($assoc['input']) ? json_decode(Value::expect_string($assoc['input']), true) : [];
        if (isset($assoc['input']) && ! is_array($input)) {
            WP_CLI::error('Input must be a JSON object.');
        }

        $result = Value::call($ability, 'execute', $input);
        if (is_wp_error($result)) {
            $out = [
                'code' => $result->get_error_code(),
                'message' => $result->get_error_message(),
                'data' => $result->get_error_data(),
            ];
            // WordPress replaces a refusal's reason with its own message on this path; add it back.
            if ($result->get_error_code() === 'ability_invalid_permissions') {
                $out['reason'] = Registry::refusal('uamswp/'.$name, Value::expect_array($input));
            }

            WP_CLI::error((string) wp_json_encode($out, JSON_PRETTY_PRINT), false);
            // An exit status cannot be read from inside the process that exits, and the Unit suite's
            // WP_CLI::error() stand-in throws before this line even when told not to exit.
            // @pest-mutate-ignore: IncrementInteger, DecrementInteger
            exit(1);
        }

        WP_CLI::line((string) wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Phase 0 gate: create a provider through the writer and diff it against a provider
     * that was created through the admin form. Every ACF value, custom-table column,
     * post row field, and term assignment is compared.
     *
     * ## OPTIONS
     * --reference=<id>
     * : ID of a provider created through the admin form.
     *
     * [--keep]
     * : Keep the generated twin instead of deleting it.
     *
     * Run as a user with WP-CLI's global --user flag (required, needs edit_physicians).
     *
     * ## EXAMPLES
     *     wp uamswp-mcp diff-provider --reference=1234 --user=bpmore
     *
     * @subcommand diff-provider
     *
     * @param  array<mixed>  $args
     * @param  array<mixed>  $assoc
     */
    public function diff_provider(array $args, array $assoc): void
    {
        $this->become(Value::expect_string($assoc['user'] ?? ''));
        $ref = Value::int($assoc['reference'] ?? 0);
        if (! $ref || get_post_type($ref) !== 'provider') {
            WP_CLI::error('--reference must be a provider ID.');
        }

        $gate = new Provider_Gate;
        $built = $gate->build_input($ref);
        foreach ($built['skipped'] as $note) {
            WP_CLI::log('Skipped '.$note.'.');
        }

        $post = get_post($ref);
        // Gone since the check above: write_twin() refuses it.
        $title = $post->post_title ?? '';

        WP_CLI::log('Writing twin of #'.$ref.' ('.$title.') with '.count($built['input']).' fields …');
        $twin = $gate->write_twin($ref, $built['input']);
        if (is_wp_error($twin)) {
            $data = $twin->get_error_data();
            WP_CLI::error($data ? (string) wp_json_encode($data, JSON_PRETTY_PRINT) : $twin->get_error_message());

            return; // error() exits; its stub does not say so.
        }

        WP_CLI::log('Twin is #'.$twin);

        // 2. Compare in a fresh process. Values read back in the request that saved them can be
        // stale (ACF Custom Database Tables keeps per-request state); a new process reads what is stored.
        $runner = WP_CLI::get_runner();
        $cmd = 'uamswp-mcp compare-provider --reference='.$ref.' --twin='.$twin;
        // ?? keeps the read as quiet as empty() on the property was, magic getter included.
        $config = Value::lookup(is_object($runner) ? ($runner->config ?? null) : null);
        if (! empty($config['url'])) {
            $cmd .= ' --url='.Value::str($config['url']);
        }

        if (! empty($config['path'])) {
            $cmd .= ' --path='.Value::str($config['path']);
        }

        $run = WP_CLI::runcommand(
            $cmd,
            [
                'launch' => true,
                'return' => 'all',
                'exit_error' => false,
            ]
        );
        $out = json_decode(Value::str(Value::property($run, 'stdout')), true);
        $code = Value::int(Value::property($run, 'return_code'));
        if ($code !== 0 || ! is_array($out)) {
            if (empty($assoc['keep'])) {
                Provider_Gate::remove_twin($twin);
            }

            WP_CLI::error('compare-provider failed (exit '.$code.'): '.trim(Value::str(Value::property($run, 'stderr'))));
        }

        $out = Value::lookup($out);
        foreach ((array) ($out['notes'] ?? []) as $note) {
            WP_CLI::log(Value::str($note));
        }

        $diffs = (array) ($out['diffs'] ?? []);

        if (empty($assoc['keep'])) {
            $gone = Provider_Gate::remove_twin($twin);
            WP_CLI::log(
                is_wp_error($gone)
                    ? $gone->get_error_message()
                    : sprintf('Twin deleted, and taken out of %d list(s) and %d table row(s) (use --keep to retain it).', $gone['lists'], $gone['rows'])
            );
        }

        if ($diffs !== []) {
            format_items('table', $diffs, ['what', 'reference', 'twin']);
            WP_CLI::error(count($diffs).' difference(s). Phase 0 gate FAILED.');
        }

        WP_CLI::success('No differences. Phase 0 gate PASSED.');
    }

    /**
     * Compare a provider twin against its reference and print the result as JSON.
     * Called by diff-provider in a fresh process; can also be run on a kept twin.
     *
     * ## OPTIONS
     * --reference=<id>
     * : Reference provider ID.
     *
     * --twin=<id>
     * : Twin provider ID.
     *
     * @subcommand compare-provider
     *
     * @param  array<mixed>  $args
     * @param  array<mixed>  $assoc
     */
    public function compare_provider(array $args, array $assoc): void
    {
        $ref = Value::int($assoc['reference'] ?? 0);
        $twin = Value::int($assoc['twin'] ?? 0);
        if (get_post_type($ref) !== 'provider' || get_post_type($twin) !== 'provider') {
            WP_CLI::error('--reference and --twin must be provider IDs.');
        }

        $out = (new Provider_Gate)->compare($ref, $twin);
        WP_CLI::line((string) wp_json_encode($out));
    }

    /**
     * Show recent audit rows.
     *
     * [--limit=<n>]
     *
     * @param  array<mixed>  $args
     * @param  array<mixed>  $assoc
     */
    public function audit(array $args, array $assoc): void
    {
        $rows = Audit_Log::recent(Value::int($assoc['limit'] ?? 50));
        format_items('table', $rows, ['id', 'created_at', 'user_id', 'ability', 'post_id', 'outcome', 'duration_ms', 'message']);
    }

    /**
     * Install or repair the audit table.
     */
    public function install(): void
    {
        Audit_Log::install();
        WP_CLI::success('Audit table ready.');
    }

    /* ------------------------------------------------------------------ */

    private function become(string $user): void
    {
        if ($user === '') {
            // WP-CLI consumes --user as a global flag and sets the current user before the command runs.
            if (get_current_user_id()) {
                return;
            }

            WP_CLI::error('--user is required.');
        }

        $u = is_numeric($user) ? get_userdata((int) $user) : get_user_by('login', $user);
        if (! $u) {
            WP_CLI::error('Unknown user '.$user);

            return; // error() exits; its stub does not say so.
        }

        wp_set_current_user($u->ID);
    }
}
