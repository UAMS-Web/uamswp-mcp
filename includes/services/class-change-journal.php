<?php

declare(strict_types=1);
/**
 * Change journal: records the state of every post a tool call changes, before the change, so the
 * call can be undone in one step.
 *
 * A save through the writer changes more than the post it names: Find-a-Doc and ACF Extended
 * mirror relationships onto the linked records, and Find-a-Doc derives fields. So instead of
 * guessing, the journal listens while the call runs and snapshots each post the first time
 * anything is about to change it (a post row update, a post meta write, an ACF value write, a
 * trash). Posts created during the call are listed so undo can trash them.
 *
 * A snapshot holds the post row, all its post meta, its terms, and its rows in this site's
 * custom tables (ACF Custom Database Tables keeps providers and locations there). Undo writes the
 * snapshot back directly, without running save hooks, so the result is exactly the earlier state.
 */

namespace UAMSWP\MCP\Services;

defined('ABSPATH') || exit;

final class Change_Journal
{
    // Read when the class compiles, which line coverage does not record, so no test reaches this
    // mutant; ChangeJournalTest pins the default through reflection.
    // @pest-mutate-ignore: FalseToTrue
    private static bool $active = false;

    /**
     * @var array<int,array<mixed>> post ID => snapshot taken before the first change
     */
    private static array $before = [];

    /** @var int[] posts created during the call */
    private static array $created = [];

    /** @var array<int, string[]> blog ID => custom_tables() */
    private static array $table_names = [];

    /**
     * Meta keys left out of "changed since" checks: edit-screen locks, this plugin's own
     * AI-assisted marker (the audit log writes it just after the change), and caches other plugins
     * rewrite on their own, for example when a record's edit screen opens (#66).
     *
     * SEOPress's content-analysis caches, checked in the UAMSWP SEOPress builds 5.5.1 (Pro 5.5)
     * and 7.6.1 (Pro 7.6.1):
     * - _seopress_analysis_data: written when the edit screen renders its analysis (5.5.1 and 7.6.1;
     *   measured on a provider, October 8, 2026), and deleted by 7.6.1's analysis REST call.
     * - _seopress_content_analysis_api: the REST call's copy (written by 5.5.1 and 7.6.1, deleted by
     *   7.6.1 when the edit screen renders).
     * - _seopress_analysis_data_oxygen: 5.5.1's copy for the Oxygen builder.
     *
     * Relevanssi Premium's related-posts cache (2.30.3 on both sites): _relevanssi_related_posts,
     * filled whenever related posts are worked out for a post, including when its edit screen
     * opens (measured on a page, October 8, 2026), and emptied by Relevanssi itself.
     *
     * @return string[]
     */
    private static function volatile_meta(): array
    {
        return [
            '_edit_lock',
            '_edit_last',
            Audit_Log::META,
            '_seopress_analysis_data',
            '_seopress_content_analysis_api',
            '_seopress_analysis_data_oxygen',
            '_relevanssi_related_posts',
        ];
    }

    /**
     * volatile_meta() as 0.5.1 and earlier had it, for fingerprints those versions stored.
     *
     * @return string[]
     */
    private static function legacy_volatile_meta(): array
    {
        return [
            '_edit_lock',
            '_edit_last',
            Audit_Log::META,
        ];
    }

    public static function start(): void
    {
        self::$before = [];
        self::$created = [];
        self::$active = true;
        // Check the hooks themselves, not a flag: hook lists can be reset (the test suite does).
        if (has_action('pre_post_update', [self::class, 'touch'])) {
            return;
        }

        foreach (['add_post_metadata', 'update_post_metadata', 'delete_post_metadata'] as $filter) {
            add_filter($filter, [self::class, 'on_meta'], 1, 2);
        }

        add_action('pre_post_update', [self::class, 'touch'], 1, 1);
        add_filter('pre_trash_post', [self::class, 'on_trash'], 1, 2);
        add_filter('acf/pre_update_value', [self::class, 'on_acf'], 1, 3);
        add_action('wp_insert_post', [self::class, 'on_insert'], 1, 3);
    }

    /**
     * Stop listening and return what was recorded, with whether ACF Custom Database Tables was
     * writing its tables (see Review_Queue::undo_blocked()).
     *
     * @return array{before: array<int,array<mixed>>, created: int[], after: array<int,string>, custom_tables: bool}
     */
    public static function finish(): array
    {
        self::$active = false;
        $after = [];
        foreach (array_merge(array_keys(self::$before), self::$created) as $id) {
            $after[$id] = self::fingerprint($id);
        }

        $out = [
            'before' => self::$before,
            'created' => array_values(array_unique(self::$created)),
            'after' => $after,
            'custom_tables' => Provider_Gate::custom_tables_write(),
        ];
        self::$before = [];
        self::$created = [];

        return $out;
    }

    /* Hooks ------------------------------------------------------------ */

    /**
     * @param  mixed  $check
     * @param  int|string  $object_id
     * @return mixed
     */
    public static function on_meta($check, $object_id)
    {
        self::touch($object_id);

        return $check;
    }

    /**
     * @param  mixed  $trash
     * @param  mixed  $post
     * @return mixed
     */
    public static function on_trash($trash, $post)
    {
        self::touch($post instanceof \WP_Post ? $post->ID : Value::int($post));

        return $trash;
    }

    /**
     * @param  mixed  $check
     * @param  mixed  $value
     * @param  int|string  $post_id
     * @return mixed
     */
    public static function on_acf($check, $value, $post_id)
    {
        if (is_numeric($post_id)) {
            self::touch($post_id);
        }

        return $check;
    }

    /**
     * @param  int|string  $post_id
     * @param  \WP_Post  $post
     * @param  bool  $update
     */
    public static function on_insert($post_id, $post = null, $update = false): void
    {
        $post_id = (int) $post_id;
        // Revisions are WordPress's own history of the change; undo leaves them.
        if (self::$active && ! $update && ! isset(self::$before[$post_id]) && ! in_array(get_post_type($post_id), ['revision', 'customize_changeset'], true)) {
            self::$created[] = $post_id;
        }
    }

    /**
     * @param  int|string  $post_id
     */
    public static function touch($post_id): void
    {
        $post_id = (int) $post_id;
        if (! self::$active || $post_id <= 0 || isset(self::$before[$post_id]) || in_array($post_id, self::$created, true)) {
            return;
        }

        $type = get_post_type($post_id);
        if (! $type || $type === 'revision') {
            return;
        }

        self::$before[$post_id] = self::snapshot($post_id);
    }

    /* Snapshots -------------------------------------------------------- */

    /** @return string[] this site's custom tables that key rows by post_id */
    private static function custom_tables(): array
    {
        $wpdb = Value::db();
        $blog = get_current_blog_id();
        if (! isset(self::$table_names[$blog])) {
            self::$table_names[$blog] = [];
            foreach (['uamswp_physicians', 'uamswp_locations'] as $t) {
                $table = $wpdb->prefix.$t;
                if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) { // phpcs:ignore WordPress.DB
                    self::$table_names[$blog][] = $table;
                }
            }
        }

        return self::$table_names[$blog];
    }

    /**
     * @return array{post: array<mixed>|null, meta: array<mixed>|null, terms: array<mixed>, tables: array<mixed>}
     */
    public static function snapshot(int $post_id): array
    {
        $wpdb = Value::db();
        $post = $wpdb->get_row(Value::prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $post_id), ARRAY_A); // phpcs:ignore WordPress.DB
        $meta = $wpdb->get_results(Value::prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $post_id), ARRAY_A); // phpcs:ignore WordPress.DB
        $terms = [];
        if ($post) {
            foreach (get_object_taxonomies(Value::str($post['post_type'])) as $tax) {
                /** @var list<int|numeric-string>|\WP_Error $ids */
                $ids = wp_get_object_terms(
                    $post_id,
                    $tax,
                    [
                        'fields' => 'ids',
                        'orderby' => 'term_order',
                    ]
                );
                $terms[$tax] = is_wp_error($ids) ? [] : array_map(intval(...), $ids);
            }
        }

        $tables = [];
        foreach (self::custom_tables() as $table) {
            $tables[$table] = $wpdb->get_row(Value::prepare("SELECT * FROM {$table} WHERE post_id = %d", $post_id), ARRAY_A); // phpcs:ignore WordPress.DB
        }

        return [
            'post' => $post,
            'meta' => $meta,
            'terms' => $terms,
            'tables' => $tables,
        ];
    }

    /**
     * A short hash of a post's current state, for "changed since" checks. volatile_meta() is left
     * out, and meta rows are compared as a set, with blank rows left out. Opening an edit screen
     * with SEOPress 5.5.1 deletes _seopress_analysis_target_kw and adds it back: with the same
     * value where it had one, and blank where it had none. Neither is a change.
     */
    public static function fingerprint(int $post_id): string
    {
        return self::hash(self::snapshot($post_id), self::volatile_meta(), true);
    }

    /**
     * Whether a post is still in the state $hash recorded. $hash may come from this version's
     * fingerprint() or, for a change applied before it, from 0.5.1's.
     */
    public static function unchanged(int $post_id, string $hash): bool
    {
        $s = self::snapshot($post_id);

        return self::hash($s, self::volatile_meta(), true) === $hash
            || self::hash($s, self::legacy_volatile_meta(), false) === $hash;
    }

    /**
     * @param  array{post: array<mixed>|null, meta: array<mixed>|null, terms: array<mixed>, tables: array<mixed>}  $s  A snapshot().
     * @param  string[]  $volatile  Meta keys left out.
     * @param  bool  $as_set  Leave out blank meta rows and sort the rest by key and value, so
     *                        neither their order nor a blank row counts.
     */
    private static function hash(array $s, array $volatile, bool $as_set): string
    {
        if ($s['post']) {
            unset($s['post']['post_modified'], $s['post']['post_modified_gmt']);
        }

        $rows = array_map(Value::expect_array(...), Value::expect_array($s['meta']));
        $s['meta'] = array_values(
            array_filter(
                $rows,
                static fn (array $m): bool => ! in_array($m['meta_key'], $volatile, true)
            )
        );
        if ($as_set) {
            // usort() below numbers the rows from 0 again.
            $s['meta'] = array_filter($s['meta'], static fn (array $m): bool => Value::str($m['meta_value']) !== '');
            usort(
                $s['meta'],
                // strcmp, not <=>: <=> compares numeric strings as numbers, which is not a total order on strings.
                static fn (array $a, array $b): int => strcmp(Value::str($a['meta_key']), Value::str($b['meta_key'])) ?: strcmp(Value::str($a['meta_value']), Value::str($b['meta_value']))
            );
        }

        return md5((string) wp_json_encode($s));
    }

    /**
     * Write a snapshot back exactly, without running save hooks.
     *
     * @param  array<mixed>  $snap
     */
    public static function restore(int $post_id, array $snap): void
    {
        $wpdb = Value::db();
        if (empty($snap['post'])) {
            return;
        }

        $row = Value::expect_array($snap['post']);
        unset($row['ID']);
        $wpdb->update($wpdb->posts, $row, ['ID' => $post_id]); // phpcs:ignore WordPress.DB

        $wpdb->delete($wpdb->postmeta, ['post_id' => $post_id]); // phpcs:ignore WordPress.DB
        foreach ((array) $snap['meta'] as $m) {
            $m = Value::row($m);
            $wpdb->insert( // phpcs:ignore WordPress.DB
                $wpdb->postmeta,
                [
                    'post_id' => $post_id,
                    'meta_key' => $m['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery
                    'meta_value' => $m['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery
                ]
            );
        }

        foreach ((array) $snap['terms'] as $tax => $ids) {
            if (taxonomy_exists($tax)) {
                wp_set_object_terms($post_id, array_map(Value::int(...), (array) $ids), $tax);
            }
        }

        foreach ((array) $snap['tables'] as $table => $trow) {
            if (! in_array($table, self::custom_tables(), true)) {
                continue;
            }

            $wpdb->delete($table, ['post_id' => $post_id]); // phpcs:ignore WordPress.DB
            if (is_array($trow)) {
                $wpdb->insert($table, $trow); // phpcs:ignore WordPress.DB
            }
        }

        clean_post_cache($post_id);
        wp_cache_delete($post_id, 'post_meta');
        if (function_exists('acf_flush_value_cache')) {
            acf_flush_value_cache($post_id);
        }

        // Keep search and filter indexes in step, where those plugins are active.
        if (function_exists('relevanssi_index_doc') && function_exists('relevanssi_get_custom_fields')) {
            relevanssi_index_doc($post_id, true, relevanssi_get_custom_fields(), true);
        }

        $facetwp = function_exists('FWP') ? FWP() : null;
        if (is_object($facetwp) && isset($facetwp->indexer)) {
            Value::call($facetwp->indexer, 'index', $post_id);
        }
    }
}
