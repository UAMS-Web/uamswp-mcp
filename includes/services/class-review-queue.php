<?php

declare(strict_types=1);
/**
 * Review queue and undo for AI changes (decided by Brent on September 27, 2026: hold AI edits to
 * live content for review; administrators review AI work; every AI change has a one-click undo).
 *
 * - A write tool call that would change a published (or scheduled) record is not applied. It is
 *   stored with a dry-run preview, and an administrator approves or rejects it in
 *   Tools > AI Changes. Approval runs the same call as the person who asked for it.
 * - Every applied write (held-and-approved, or a draft change that did not need review) keeps the
 *   Change_Journal snapshots of every post it touched. Undo writes them back and trashes posts the
 *   call created. If one of those posts changed since, undo says so and needs a second click.
 * - A change made while ACF Custom Database Tables kept provider and location values cannot be
 *   undone once that plugin is turned off (#93); see undo_blocked().
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Review_Queue
{
    const TABLE = 'uamswp_mcp_changes';

    /** Statuses that are live on the site: a change to such a post is held for review. */
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; ReviewQueueFlowTest holds a post that is published and one that is scheduled.
    // @pest-mutate-ignore: RemoveArrayItem
    const LIVE = ['publish', 'future'];

    /**
     * What is held, for MCP clients. The server instructions and describe-site's rules both use
     * these words, so the two places a client reads agree with each other and with live_targets() (#65).
     */
    const HOLD_RULE = 'Changes to published content (edits, links, status changes, trash, reordering), and publishing or scheduling a draft, are not applied right away: the response says held_for_review with a change number, and a site administrator approves or rejects it in Tools > AI Changes.';

    /** @var int Change being applied by an approval (0 when none): skip holding and reuse its row. */
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; ReviewQueueFlowTest holds a call outside an approval and holds none during one.
    // @pest-mutate-ignore: IncrementInteger, DecrementInteger
    private static int $approving = 0;

    public static function table(): string
    {
        $wpdb = Value::db();

        return $wpdb->prefix.self::TABLE;
    }

    public static function install(): void
    {
        $wpdb = Value::db();
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta(
            "CREATE TABLE {$table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				created_at DATETIME NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				ability VARCHAR(120) NOT NULL,
				status VARCHAR(20) NOT NULL,
				target_ids TEXT NULL,
				input LONGTEXT NULL,
				preview LONGTEXT NULL,
				journal LONGTEXT NULL,
				message TEXT NULL,
				reviewed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				reviewed_at DATETIME NULL,
				undone_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				undone_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY created_at (created_at)
			) {$charset};"
        );
    }

    /** The ability's name after uamswp/, or '' for a name in any other namespace. */
    private static function short_name(string $ability): string
    {
        // Callers compare the name with known names, so any default that matches none of them reads the same.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return str_starts_with($ability, 'uamswp/') ? substr($ability, strlen('uamswp/')) : '';
    }

    /** Write tools whose changes can reach live content. */
    private static function holdable(string $ability): bool
    {
        $short = self::short_name($ability);

        return str_starts_with($short, 'update-') || in_array($short, ['set-status', 'trash-content', 'link-content', 'reorder-people'], true);
    }

    /**
     * Write tools that take relationship fields. A mirrored field (Clinical_Types::mirrored()) writes
     * the other side of each link into the linked record on save, whatever the status of the
     * record being saved, so creating or updating a draft can change a published record.
     */
    private static function links(string $ability): bool
    {
        $short = self::short_name($ability);

        return str_starts_with($short, 'create-') || str_starts_with($short, 'update-');
    }

    /**
     * The live posts this call would change, or none.
     *
     * @param  array<mixed>  $input
     * @return int[]
     */
    public static function live_targets(string $ability, array $input): array
    {
        if (self::$approving || ! empty($input['dry_run']) || (! self::holdable($ability) && ! self::links($ability))) {
            return [];
        }

        $short = self::short_name($ability);
        $ids = [];
        if (self::holdable($ability) && ! empty($input['post_id'])) {
            $ids[] = Value::int($input['post_id']);
        }

        if (self::links($ability)) {
            $ids = array_merge($ids, self::mirrored_targets($short, $input));
        }

        if ($short === 'reorder-people') {
            $ids = array_merge($ids, array_map(Value::int(...), (array) ($input['ordered_ids'] ?? [])));
        }

        if ($short === 'link-content') {
            $r = new Reference_Resolver;
            foreach (['from', 'to'] as $side) {
                $id = $r->post([Value::str($input[$side.'_type'] ?? '')], $input[$side] ?? '');
                if (! is_wp_error($id)) {
                    // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
                    // @pest-mutate-ignore: RemoveIntegerCast
                    $ids[] = (int) $id;
                }
            }
        }

        $live = array_values(
            array_filter(
                array_unique($ids),
                static fn ($id): bool => in_array(get_post_status($id), self::LIVE, true)
            )
        );
        // Publishing (or scheduling) a draft makes it live too.
        if (! $live && $short === 'set-status' && in_array($input['status'] ?? null, self::LIVE, true) && ! empty($input['post_id'])) {
            $live[] = Value::int($input['post_id']);
        }

        return $live;
    }

    /**
     * The records the mirrored relationship fields of a clinical create or update would write:
     * every record a field names, and on an update every record it names now, since dropping a
     * link rewrites that side too. References are resolved as Acf_Writer resolves them; one that
     * does not resolve is left to the writer to report.
     *
     * Without ACF loaded there are no field definitions, and Find-a-Doc's two synced fields are
     * known to Clinical_Types::mirrored() by name alone; their linked types come from the edge table.
     *
     * @param  array<mixed>  $input
     * @return int[]
     */
    private static function mirrored_targets(string $short, array $input): array
    {
        $type = self::clinical_type($short);
        $fields = (array) ($input['fields'] ?? []);
        if ($type === null || $fields === []) {
            return [];
        }

        $defs = Acf_Schema::fields_for(['post_type' => $type]);
        $edges = Clinical_Types::edge_fields()[$type] ?? [];
        $post_id = Value::int($input['post_id'] ?? 0);
        $resolver = new Reference_Resolver;
        $ids = [];
        foreach ($fields as $name => $value) {
            // Array keys are strings or integers, and an integer never names a field, so the cast reads the same.
            // @pest-mutate-ignore: RemoveStringCast
            $name = (string) $name;
            $def = $defs[$name] ?? ['name' => $name];
            if (! Clinical_Types::mirrored($def)) {
                continue;
            }

            // The names in the edge table are strings, so a loose match finds the same keys as a strict one.
            // @pest-mutate-ignore: TrueToFalse
            $types = (array) ($def['post_type'] ?? array_keys($edges, $name, true));
            foreach ((array) $value as $ref) {
                if (! is_int($ref) && (! is_string($ref) || $ref === '')) {
                    continue;
                }

                $id = $resolver->post(Value::strings($types), $ref);
                if (! is_wp_error($id)) {
                    // The resolver is declared to return an int or a WP_Error, so the cast changes nothing at run time.
                    // @pest-mutate-ignore: RemoveIntegerCast
                    $ids[] = (int) $id;
                }
            }

            if ($post_id) {
                $current = isset($def['key']) && function_exists('get_field') ? get_field($def['key'], $post_id, false) : get_post_meta($post_id, $name, true);
                $ids = array_merge($ids, array_map(Value::int(...), (array) $current));
            }
        }

        return $ids;
    }

    /** The clinical post type a create-* or update-* tool writes, or null for any other tool. */
    private static function clinical_type(string $short): ?string
    {
        // The pattern is valid, so preg_replace() never returns null and the cast changes nothing.
        // @pest-mutate-ignore: RemoveStringCast
        $target = (string) preg_replace('/^(create|update)-/', '', $short);
        foreach (array_keys(Clinical_Types::types()) as $type) {
            if ($type === $target) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Store a call for review instead of applying it.
     *
     * @param  array<mixed>  $input
     * @param  int[]  $targets
     * @param  mixed  $preview  The dry-run result.
     * @return array<mixed>
     */
    public static function hold(string $ability, array $input, array $targets, $preview): array
    {
        $wpdb = Value::db();
        $wpdb->insert( // phpcs:ignore WordPress.DB
            self::table(),
            [
                'created_at' => current_time('mysql', true),
                'user_id' => get_current_user_id(),
                'ability' => $ability,
                'status' => 'held',
                'target_ids' => implode(',', $targets),
                'input' => wp_json_encode($input),
                'preview' => wp_json_encode($preview),
            ]
        );
        $id = (int) $wpdb->insert_id;
        $titles = array_map(
            static fn (int $t): string => '#'.$t.' '.get_the_title($t),
            $targets
        );

        return [
            'held_for_review' => true,
            'change_id' => $id,
            'targets' => $targets,
            'message' => 'Not applied yet: this changes live content ('.implode('; ', $titles).'), so an administrator must approve it in Tools > AI Changes. Change #'.$id.'.',
            'preview' => $preview,
        ];
    }

    /**
     * Record an applied call and its journal. Returns the change ID, or 0 when nothing changed.
     *
     * @param  array<mixed>  $input
     * @param  array{before: array<int, array<mixed>>, created: int[], after?: array<int, string>, custom_tables?: bool}  $journal  As Change_Journal::finish() returns it.
     */
    public static function record_applied(string $ability, array $input, array $journal): int
    {
        $wpdb = Value::db();
        if (! $journal['before'] && ! $journal['created']) {
            return 0;
        }

        $targets = array_merge(array_keys($journal['before']), $journal['created']);
        if (self::$approving) {
            $wpdb->update( // phpcs:ignore WordPress.DB
                self::table(),
                [
                    'status' => 'applied',
                    'journal' => maybe_serialize($journal),
                ],
                ['id' => self::$approving]
            );

            return self::$approving;
        }

        $wpdb->insert( // phpcs:ignore WordPress.DB
            self::table(),
            [
                'created_at' => current_time('mysql', true),
                'user_id' => get_current_user_id(),
                'ability' => $ability,
                'status' => 'applied',
                'target_ids' => implode(',', $targets),
                'input' => wp_json_encode($input),
                'journal' => maybe_serialize($journal),
            ]
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * @return array<mixed>|null
     */
    public static function get(int $id): ?array
    {
        $wpdb = Value::db();
        $row = $wpdb->get_row(Value::prepare('SELECT * FROM '.self::table().' WHERE id = %d', $id), ARRAY_A); // phpcs:ignore WordPress.DB

        return $row ?: null;
    }

    /**
     * What a caller may learn about a change: its state and the posts it names, never its input,
     * preview or snapshots (#70). Null when there is no such change.
     *
     * @return array{change_id: int, ability: string, status: string, targets: int[], submitted_by: int, submitted_at_utc: string, reviewed_by: int, reviewed_at_utc: string, undone_by: int, undone_at_utc: string, review_note: string}|null
     */
    public static function summary(int $id): ?array
    {
        $row = self::get($id);
        if (! $row) {
            return null;
        }

        return [
            'change_id' => Value::int($row['id']),
            'ability' => Value::str($row['ability']),
            'status' => Value::str($row['status']),
            'targets' => array_values(array_filter(array_map(intval(...), explode(',', Value::str($row['target_ids']))))),
            'submitted_by' => Value::int($row['user_id']),
            'submitted_at_utc' => Value::str($row['created_at']),
            'reviewed_by' => Value::int($row['reviewed_by']),
            'reviewed_at_utc' => Value::str($row['reviewed_at']),
            'undone_by' => Value::int($row['undone_by']),
            'undone_at_utc' => Value::str($row['undone_at']),
            // Set only by reject() (the reviewer's reason) and a failed approve() (the tool's error).
            'review_note' => Value::str($row['message']),
        ];
    }

    /**
     * Whether the current user may read change $id: their own, or any for an administrator. A
     * missing change reads as someone else's, so its absence is not revealed either.
     */
    public static function may_read(int $id): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }

        $row = self::get($id);

        return $row !== null && Value::int($row['user_id']) === get_current_user_id();
    }

    /**
     * @return array<mixed>[]
     */
    public static function list(string $status, int $limit = 50): array
    {
        $wpdb = Value::db();

        return (array) $wpdb->get_results(Value::prepare('SELECT id, created_at, user_id, ability, status, target_ids, input, preview, message, reviewed_by, reviewed_at, undone_by, undone_at FROM '.self::table().' WHERE status = %s ORDER BY id DESC LIMIT %d', $status, $limit), ARRAY_A); // phpcs:ignore WordPress.DB
    }

    public static function count(string $status): int
    {
        $wpdb = Value::db();

        return (int) $wpdb->get_var(Value::prepare('SELECT COUNT(*) FROM '.self::table().' WHERE status = %s', $status)); // phpcs:ignore WordPress.DB
    }

    /**
     * Apply a held change, as the person who asked for it.
     *
     * @return mixed The tool's result, or a WP_Error.
     */
    public static function approve(int $id)
    {
        $wpdb = Value::db();
        $row = self::get($id);
        if (! $row || $row['status'] !== 'held') {
            return self::audit('approve-change', $id, new WP_Error('uamswp_change', "Change #{$id} is not waiting for review."));
        }

        $ability = function_exists('wp_get_ability') ? wp_get_ability(Value::str($row['ability'])) : null;
        if (! $ability instanceof \WP_Ability) {
            $tool = Value::str($row['ability']);

            return self::audit('approve-change', $id, new WP_Error('uamswp_change', "The tool {$tool} is not available."));
        }

        $reviewer = get_current_user_id();
        $input = (array) json_decode(Value::str($row['input']), true);
        self::$approving = $id;
        wp_set_current_user(Value::int($row['user_id']));
        try {
            $result = Value::call($ability, 'execute', $input);
        } finally {
            wp_set_current_user($reviewer);
            self::$approving = 0;
        }

        $fields = [
            'reviewed_by' => $reviewer,
            'reviewed_at' => current_time('mysql', true),
        ];
        if (is_wp_error($result)) {
            $fields['message'] = $result->get_error_message();
        }

        // record_applied() has already marked a change that saved anything as applied, with its
        // journal, even when a later step failed. It stays applied, so it can be undone. A row
        // still held saved nothing: it failed, or it changed nothing the journal saw.
        $current = self::get($id);
        if ($current && $current['status'] === 'held') {
            $fields['status'] = is_wp_error($result) ? 'failed' : 'applied';
        }

        $wpdb->update(self::table(), $fields, ['id' => $id]); // phpcs:ignore WordPress.DB
        self::audit('approve-change', $id, $result);

        return $result;
    }

    public static function reject(int $id, string $note = ''): bool
    {
        $wpdb = Value::db();
        $row = self::get($id);
        if (! $row || $row['status'] !== 'held') {
            self::audit('reject-change', $id, new WP_Error('uamswp_change', "Change #{$id} is not waiting for review."));

            return false;
        }

        $wpdb->update( // phpcs:ignore WordPress.DB
            self::table(),
            [
                'status' => 'rejected',
                'message' => $note,
                'reviewed_by' => get_current_user_id(),
                'reviewed_at' => current_time('mysql', true),
            ],
            ['id' => $id]
        );
        // The result only decides whether the call is logged as an error, and true or false are both not one.
        // @pest-mutate-ignore: TrueToFalse
        self::audit('reject-change', $id, true);

        return true;
    }

    /**
     * Record a review action in the audit log, refusals included, with the change number in its
     * message; an undo that went ahead despite later edits is marked in its fields and message
     * (#69). Returns $result, so a refusal can be recorded and returned in one step.
     *
     * @template T
     *
     * @param  T  $result  A WP_Error, or anything else for success.
     * @return T
     */
    private static function audit(string $action, int $id, $result, bool $forced = false)
    {
        $input = ['change_id' => $id] + ($forced ? ['even_if_changed' => true] : []);
        if (is_wp_error($result)) {
            $message = $result->get_error_message();
            $prefix = "Change #{$id}";
            $logged = str_starts_with($message, $prefix.' ') ? $result : new WP_Error($result->get_error_code(), $prefix.': '.$message);
            Audit_Log::record('uamswp/'.$action, $input, $logged, 0.0);
        } else {
            Audit_Log::record('uamswp/'.$action, $input, ['change_id' => $id], 0.0, "Change #{$id}".($forced ? ', undone anyway' : '').'.');
        }

        return $result;
    }

    /**
     * Posts this change touched that have changed again since it was applied.
     *
     * @return int[]
     */
    public static function changed_since(int $id): array
    {
        $row = self::get($id);
        if (! $row || $row['status'] !== 'applied') {
            return [];
        }

        $journal = Value::lookup(Value::unserialized($row['journal']));
        $changed = [];
        foreach (Value::each($journal['after'] ?? []) as $post_id => $hash) {
            if (! Change_Journal::unchanged(Value::int($post_id), Value::str($hash))) {
                $changed[] = Value::int($post_id);
            }
        }

        return $changed;
    }

    /**
     * Why an applied change cannot be undone at all, even "anyway", or null when it can (#93).
     *
     * While ACF Custom Database Tables is active, Find-a-Doc keeps a provider's or location's mapped
     * values only in the plugin's tables; the post meta copy is older. A snapshot holds that older
     * post meta. Once the plugin is turned off (the migration to post meta), the site reads post
     * meta, so writing the snapshot back would show the older values. Blocked when the change was
     * applied while the plugin wrote its tables, the plugin no longer does, and a record the change
     * touched had a table row. A change journaled before 0.5.6 has no record of the plugin's state;
     * one that saved table rows counts as applied while the plugin wrote them.
     */
    public static function undo_blocked(int $id): ?string
    {
        if (Provider_Gate::custom_tables_write()) {
            return null;
        }

        $row = self::get($id);
        if (! $row || $row['status'] !== 'applied') {
            return null;
        }

        $journal = Value::lookup(Value::unserialized($row['journal']));
        if (! ($journal['custom_tables'] ?? true)) {
            return null;
        }

        foreach (Value::each($journal['before'] ?? []) as $snap) {
            foreach (Value::each(Value::lookup($snap)['tables'] ?? []) as $table_row) {
                if (is_array($table_row)) {
                    return 'It was made while ACF Custom Database Tables kept provider and location values, and that plugin has since been turned off. Undoing it would put back out-of-date values. Edit the records by hand instead.';
                }
            }
        }

        return null;
    }

    /**
     * Put every touched post back as it was, and trash posts the change created.
     *
     * @return array{restored: list<int>, trashed: list<int>}|WP_Error what was restored
     */
    public static function undo(int $id, bool $even_if_changed = false): WP_Error|array
    {
        $wpdb = Value::db();
        $row = self::get($id);
        if (! $row || $row['status'] !== 'applied') {
            return self::audit('undo-change', $id, new WP_Error('uamswp_change', "Change #{$id} is not an applied change."), $even_if_changed);
        }

        $blocked = self::undo_blocked($id);
        if ($blocked !== null) {
            return self::audit('undo-change', $id, new WP_Error('uamswp_custom_tables_off', $blocked), $even_if_changed);
        }

        $changed = self::changed_since($id);
        if ($changed && ! $even_if_changed) {
            return self::audit('undo-change', $id, new WP_Error('uamswp_changed_since', 'These records changed after the AI change: '.implode(', ', $changed).'. Undo would also remove those later edits.', ['changed' => $changed]));
        }

        $journal = Value::lookup(Value::unserialized($row['journal']));
        $trashed = [];
        foreach (Value::each($journal['created'] ?? []) as $post_id) {
            if (get_post(Value::int($post_id)) && get_post_status(Value::int($post_id)) !== 'trash') {
                wp_trash_post(Value::int($post_id));
                $trashed[] = Value::int($post_id);
            }
        }

        // Restore after trashing: trashing can run save hooks that touch the linked records again.
        $restored = [];
        foreach (Value::each($journal['before'] ?? []) as $post_id => $snap) {
            Change_Journal::restore(Value::int($post_id), Value::lookup($snap));
            $restored[] = Value::int($post_id);
        }

        $wpdb->update( // phpcs:ignore WordPress.DB
            self::table(),
            [
                'status' => 'undone',
                'undone_by' => get_current_user_id(),
                'undone_at' => current_time('mysql', true),
            ],
            ['id' => $id]
        );
        // The result only decides whether the call is logged as an error, and true or false are both not one.
        // @pest-mutate-ignore: TrueToFalse
        self::audit('undo-change', $id, true, $even_if_changed);

        return [
            'restored' => $restored,
            'trashed' => $trashed,
        ];
    }
}
