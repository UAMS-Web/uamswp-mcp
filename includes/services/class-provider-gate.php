<?php

declare(strict_types=1);
/**
 * Phase 0 gate: rebuild a provider created through the admin form as writer input, save it as a
 * draft "twin" through Acf_Writer, and compare the twin with the reference. Shared by the
 * `wp uamswp-mcp diff-provider` command and the Tools > UAMSWP MCP Gate screen.
 *
 * The compare must run in a later request than the write: ACF Custom Database Tables keeps
 * per-request state, so values read back in the request that saved them can be stale.
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Provider_Gate
{
    /** Title suffix that marks a twin. */
    const TWIN_SUFFIX = ' (MCP twin)';

    /**
     * @var array<mixed> Reference raw values by field key, for sub-field conditional logic.
     */
    private array $raw = [];

    /**
     * @var array<mixed> Field definitions by key, for sub-field conditional logic.
     */
    private array $by_key = [];

    /**
     * Rebuild the reference record as writer input (names, not keys).
     *
     * @return array{input: array<mixed>, skipped: string[]}
     */
    public function build_input(int $ref): array
    {
        $defs = Acf_Schema::fields_for(['post_type' => 'provider']);
        $reject = Clinical_Types::rejected_fields('provider');
        $input = [];
        $skipped = [];
        $raw = [];
        $by_key = [];
        foreach ($defs as $f) {
            $raw[Value::key($f['key'])] = get_field($f['key'], $ref, false);
            $by_key[Value::key($f['key'])] = $f;
        }

        $this->raw = $raw;
        $this->by_key = $by_key;
        foreach ($defs as $name => $f) {
            if (in_array($name, $reject, true)) {
                continue;
            }

            // The form does not submit a field hidden by conditional logic (its own or its tab's), so neither does the twin.
            if (! Acf_Writer::visible_in_form($f, $raw, $by_key)) {
                continue;
            }

            // The admin form cannot save a taxonomy field whose taxonomy is not registered, so neither does the twin.
            if ($f['type'] === 'taxonomy' && ! taxonomy_exists(Value::str($f['taxonomy']))) {
                $skipped[] = $name.' (taxonomy '.Value::str($f['taxonomy']).' is not registered)';

                continue;
            }

            $v = get_field($f['key'], $ref, false);
            // The admin form drops links to posts that no longer exist; so does the twin.
            if (self::is_post_ref($f)) {
                $kept = self::drop_missing($v);
                if ($kept !== $v) {
                    $skipped[] = $name.' link(s) to deleted post(s) '.implode(', ', array_diff(array_map(Value::int(...), (array) $v), array_map(Value::int(...), (array) $kept)));
                }

                $v = $kept;
            }

            if (Acf_Writer::is_empty_value($v)) {
                continue;
            }

            $conv = $this->raw_to_names($f, $v);
            // A group or clone whose sub-fields are all empty is not sent, as with a conditionally hidden field in the form.
            if ($conv === []) {
                continue;
            }

            $input[$name] = $conv;
        }

        return [
            'input' => $input,
            'skipped' => $skipped,
        ];
    }

    /**
     * Save the twin as a draft through the writer, as the current user.
     *
     * @param  array<mixed>  $input
     * @return int|WP_Error Twin post ID.
     */
    public function write_twin(int $ref, array $input)
    {
        $post = get_post($ref);
        if (! $post) {
            return new WP_Error('uamswp_no_post', "No provider {$ref}.");
        }

        $row = [
            'post_title' => $post->post_title.self::TWIN_SUFFIX,
            'post_status' => 'draft',
        ];
        // Copy the featured image only when there is one: 0 would store "0" where the form stores nothing.
        $thumb = (int) get_post_thumbnail_id($ref);
        if ($thumb) {
            $row['meta_input'] = ['_thumbnail_id' => $thumb];
        }

        $result = (new Acf_Writer)->write(
            [
                'post_type' => 'provider',
                'post_id' => 0,
                'post' => $row,
                'fields' => $input,
                'reject' => Clinical_Types::rejected_fields('provider'),
                'always_post' => Clinical_Types::types()['provider']['form_posts'] ?? [],
            ]
        );
        if (is_wp_error($result)) {
            return $result;
        }

        return Value::int($result['post_id']);
    }

    /** Is this post a twin the gate wrote (a provider, never published, with the twin title)? */
    public static function is_twin(int $id): bool
    {
        $p = get_post($id);

        return $p
            && $p->post_type === 'provider'
            && in_array($p->post_status, ['draft', 'trash'], true)
            && str_ends_with($p->post_title, self::TWIN_SUFFIX);
    }

    /**
     * Delete a twin and every trace of it. Saving the twin linked it from the other side of its
     * two-way fields (conditions, treatments, clinical resources, areas of expertise, locations)
     * and ACF Custom Database Tables gave it a row; trashing it left all of that behind, and an
     * emptied trash would turn the links into dead links.
     *
     * @return array{lists: int, rows: int}|WP_Error Lists the twin was removed from, table rows deleted.
     */
    public static function remove_twin(int $twin): WP_Error|array
    {
        $wpdb = Value::db();
        if (! self::is_twin($twin)) {
            return new WP_Error('uamswp_gate', 'Post #'.$twin.' is not a gate twin; nothing removed.');
        }

        $lists = 0;
        // Post meta lists on other posts: ACF stores IDs as quoted strings ("123"), some code as integers.
        $query = Value::prepare(
            "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE post_id <> %d AND ( meta_value LIKE %s OR meta_value LIKE %s )",
            $twin,
            '%'.$wpdb->esc_like('"'.$twin.'"').'%',
            '%'.$wpdb->esc_like('i:'.$twin.';').'%'
        );
        $rows = $wpdb->get_results($query); // phpcs:ignore WordPress.DB
        foreach (Value::each($rows) as $r) {
            $new = self::without_id(Value::str(Value::property($r, 'meta_value')), $twin);
            if ($new !== null) {
                $wpdb->update($wpdb->postmeta, ['meta_value' => $new], ['meta_id' => Value::int(Value::property($r, 'meta_id'))]); // phpcs:ignore WordPress.DB
                clean_post_cache(Value::int(Value::property($r, 'post_id')));
                $lists++;
            }
        }

        // The custom-table copies of the same lists, and the twin's own row.
        $rows_deleted = 0;
        foreach (['uamswp_physicians', 'uamswp_locations'] as $name) {
            $table = $wpdb->prefix.$name;
            if (! $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) { // phpcs:ignore WordPress.DB
                continue;
            }

            foreach ($wpdb->get_col("SHOW COLUMNS FROM {$table}") as $col) { // phpcs:ignore WordPress.DB
                if ($col === 'post_id' || $col === 'id') {
                    continue;
                }

                $col = Value::str($col);
                $cells = $wpdb->get_results(Value::prepare("SELECT post_id, `{$col}` AS v FROM {$table} WHERE post_id <> %d AND `{$col}` LIKE %s", $twin, '%'.$twin.'%')); // phpcs:ignore WordPress.DB
                foreach (Value::each($cells) as $c) {
                    $new = self::without_id(Value::str(Value::property($c, 'v')), $twin);
                    if ($new !== null) {
                        $wpdb->update($table, [$col => $new], ['post_id' => Value::int(Value::property($c, 'post_id'))]); // phpcs:ignore WordPress.DB
                        $lists++;
                    }
                }
            }

            // Adding coerces a numeric string, and false, to a number the same way the cast does.
            // @pest-mutate-ignore: RemoveIntegerCast
            $rows_deleted += (int) $wpdb->delete($table, ['post_id' => $twin]); // phpcs:ignore WordPress.DB
        }

        wp_delete_post($twin, true);

        return [
            'lists' => $lists,
            'rows' => $rows_deleted,
        ];
    }

    /**
     * A stored list (serialized PHP, JSON list, or JSON object) with one ID taken out, or null
     * when the ID is not in it. A list left empty is stored as empty, as the admin form does.
     */
    public static function without_id(string $stored, int $id): ?string
    {
        $trim = ltrim($stored);
        $json = $trim !== '' && in_array($trim[0], ['[', '{'], true);
        $list = $json ? json_decode($stored, true) : maybe_unserialize($stored);
        if (! is_array($list)) {
            return null;
        }

        $keep = [];
        foreach ($list as $v) {
            if (! is_scalar($v) || (string) $v !== (string) $id) {
                $keep[] = $v;
            }
        }

        if (count($keep) === count($list)) {
            return null;
        }

        if ($keep === []) {
            return '';
        }

        // A list decoded from JSON encodes again, so the cast only satisfies the return type.
        // @pest-mutate-ignore: RemoveStringCast
        return $json ? (string) wp_json_encode($keep) : serialize($keep); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
    }

    /**
     * Compare every ACF value (raw, including derived ones), the post row, terms, the custom
     * table row, and FacetWP index rows. Deprecated fields are rejected as writer input by
     * contract, so a new twin cannot carry them; they are listed, not compared.
     *
     * @return array{diffs: array<int, array{what: string, reference: string, twin: string}>, notes: string[]}
     */
    public function compare(int $ref, int $twin): array
    {
        $post = get_post($ref);
        $defs = Acf_Schema::fields_for(['post_type' => 'provider']);
        $reject = Clinical_Types::rejected_fields('provider');
        $notes = [];
        $derived = Clinical_Types::types()['provider']['derived'] ?? [];
        $deprecated = array_diff($reject, $derived);
        if ($deprecated !== []) {
            $notes[] = 'Not compared (deprecated, not writable): '.implode(', ', $deprecated).'.';
        }

        $diffs = [];
        foreach ($defs as $name => $f) {
            if (in_array($name, $deprecated, true)) {
                continue;
            }

            $a = get_field($f['key'], $ref, false);
            $b = get_field($f['key'], $twin, false);
            if (self::is_post_ref($f)) {
                $a = self::drop_missing($a);
                $b = self::drop_missing($b);
            }

            if ($this->normalize($a) !== $this->normalize($b)) {
                $diffs[] = [
                    'what' => 'acf:'.$name,
                    'reference' => $this->short($a),
                    'twin' => $this->short($b),
                ];
            }
        }

        // Post row.
        $tp = get_post($twin);
        if (! $post || ! $tp) {
            // A post that is gone was not compared, so the gate must not pass.
            $diffs[] = [
                'what' => 'post',
                'reference' => $post ? 'read' : 'MISSING',
                'twin' => $tp ? 'read' : 'MISSING',
            ];
        } else {
            foreach (['post_excerpt', 'post_parent', 'menu_order'] as $col) {
                if ((string) $post->$col !== (string) $tp->$col) {
                    $diffs[] = [
                        'what' => 'post:'.$col,
                        'reference' => $this->short($post->$col),
                        'twin' => $this->short($tp->$col),
                    ];
                }
            }
        }

        // Terms.
        foreach (get_object_taxonomies('provider') as $tax) {
            $a = wp_get_object_terms($ref, $tax, ['fields' => 'ids']);
            $b = wp_get_object_terms($twin, $tax, ['fields' => 'ids']);
            if (is_wp_error($a) || is_wp_error($b)) {
                // Terms that cannot be read were not compared, so the gate must not pass.
                $diffs[] = [
                    'what' => 'terms:'.$tax,
                    'reference' => is_wp_error($a) ? 'UNREADABLE' : 'read',
                    'twin' => is_wp_error($b) ? 'UNREADABLE' : 'read',
                ];

                continue;
            }

            sort($a);
            sort($b);
            if ($a !== $b) {
                $diffs[] = [
                    'what' => 'terms:'.$tax,
                    'reference' => implode(',', $a),
                    'twin' => implode(',', $b),
                ];
            }
        }

        // Custom table row presence (ACF Custom Database Tables). Only while that plugin writes the
        // table: once it is turned off (values moved to post meta), the table stays for a while but
        // no save adds a row, so a new twin never has one.
        $wpdb = Value::db();
        $table = $wpdb->prefix.'uamswp_physicians';
        $has_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)); // phpcs:ignore WordPress.DB
        if ($has_table && ! self::custom_tables_write()) {
            $notes[] = 'Not compared: the uamswp_physicians table. ACF Custom Database Tables is not active, so saves no longer write it.';
        } elseif ($has_table) {
            $row_a = $wpdb->get_row(Value::prepare("SELECT * FROM {$table} WHERE post_id = %d", $ref), ARRAY_A); // phpcs:ignore WordPress.DB
            $row_b = $wpdb->get_row(Value::prepare("SELECT * FROM {$table} WHERE post_id = %d", $twin), ARRAY_A); // phpcs:ignore WordPress.DB
            if (! $row_b) {
                $diffs[] = [
                    'what' => 'table:uamswp_physicians',
                    'reference' => 'row present',
                    'twin' => 'MISSING',
                ];
            } elseif ($row_a) {
                $mapped = self::mapped_columns('uamswp_physicians');
                $stale = $mapped !== [] ? array_diff(array_keys($row_a), $mapped) : [];
                if ($stale !== []) {
                    $notes[] = 'Not compared (table columns ACF Custom Database Tables no longer writes): '.implode(', ', $stale).'.';
                }

                foreach ($row_a as $col => $val) {
                    if (in_array($col, ['id', 'post_id'], true) || in_array($col, $deprecated, true) || in_array($col, $stale, true)) {
                        continue;
                    }

                    $other = $row_b[$col] ?? null;
                    if (isset($defs[$col]) && self::is_post_ref($defs[$col])) {
                        $val = self::drop_missing(self::decode_list($val));
                        $other = self::drop_missing(self::decode_list($other));
                    }

                    if ($this->normalize($val) !== $this->normalize($other)) {
                        $diffs[] = [
                            'what' => 'column:'.$col,
                            'reference' => $this->short($val),
                            'twin' => $this->short($other),
                        ];
                    }
                }
            }
        }

        // FacetWP index rows.
        $idx = $wpdb->prefix.'facetwp_index';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $idx))) { // phpcs:ignore WordPress.DB
            // A numeric string compares and prints as the number does, so the cast on the reference count is not observable.
            // @pest-mutate-ignore: RemoveIntegerCast
            $ca = (int) $wpdb->get_var(Value::prepare("SELECT COUNT(*) FROM {$idx} WHERE post_id = %d", $ref)); // phpcs:ignore WordPress.DB
            $cb = (int) $wpdb->get_var(Value::prepare("SELECT COUNT(*) FROM {$idx} WHERE post_id = %d", $twin)); // phpcs:ignore WordPress.DB
            if (get_post_status($twin) !== 'publish') {
                $notes[] = 'FacetWP index not compared: the twin is a draft and FacetWP indexes published posts only (reference has '.$ca.' rows).';
            } elseif ($cb === 0 && $ca > 0) {
                $diffs[] = [
                    'what' => 'facetwp_index',
                    'reference' => $ca.' rows',
                    'twin' => '0 rows',
                ];
            }
        }

        return [
            'diffs' => $diffs,
            'notes' => $notes,
        ];
    }

    /* ------------------------------------------------------------------ */

    /**
     * Do saves write ACF Custom Database Tables' tables? True while that plugin's save intercept is
     * hooked to acf/pre_update_value, as it is whenever the plugin is active.
     */
    public static function custom_tables_write(): bool
    {
        global $wp_filter;
        $hook = Value::lookup($wp_filter)['acf/pre_update_value'] ?? null;
        if (! $hook instanceof \WP_Hook) {
            return false;
        }

        foreach ($hook->callbacks as $callbacks) {
            foreach (Value::each($callbacks) as $cb) {
                $fn = Value::row($cb)['function'];
                if (is_array($fn) && is_object($fn[0]) && str_starts_with($fn[0]::class, 'ACFCustomDatabaseTables\\')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Column names in the custom table's current definition file. A column the database still has
     * but the definition no longer lists is left over from an older definition: saves never write it,
     * so old records keep old values and new ones stay NULL.
     *
     * @return string[] Empty when the definition cannot be read (then every column is compared).
     */
    public static function mapped_columns(string $table): array
    {
        if (! defined('ACFCDT_JSON_DIR')) {
            return [];
        }

        $file = trailingslashit(Value::str(ACFCDT_JSON_DIR)).'table_'.$table.'.json';
        // is_readable() guards the read, so file_get_contents() does not return false here and the cast changes nothing.
        // @pest-mutate-ignore: RemoveStringCast
        $def = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
        if (! is_array($def) || empty($def['columns'])) {
            return [];
        }

        $names = [];
        foreach ((array) $def['columns'] as $c) {
            if (is_array($c) && ! empty($c['name'])) {
                $names[] = Value::str($c['name']);
            }
        }

        return $names;
    }

    /**
     * Custom-table columns hold lists as JSON (or serialized PHP); decode them for comparing.
     *
     * @param  mixed  $v
     * @return mixed
     */
    private static function decode_list($v)
    {
        if (is_string($v) && str_starts_with($v, '[')) {
            $j = json_decode($v, true);

            return is_array($j) ? $j : $v;
        }

        return Value::unserialized($v);
    }

    /**
     * A field whose value is post IDs (relationship or post object).
     *
     * @param  array<mixed>  $field
     */
    private static function is_post_ref(array $field): bool
    {
        return in_array($field['type'], ['relationship', 'post_object'], true);
    }

    /**
     * Remove IDs of posts that no longer exist from a relationship or post-object value.
     *
     * @param  mixed  $v
     * @return mixed The value unchanged when nothing is missing.
     */
    private static function drop_missing($v)
    {
        if (is_array($v)) {
            $kept = array_values(
                array_filter(
                    $v,
                    static fn ($id): bool => ! is_numeric($id) || get_post_type((int) $id) !== false
                )
            );

            return count($kept) === count($v) ? $v : $kept;
        }

        if (is_numeric($v) && (int) $v && ! get_post_type((int) $v)) {
            return '';
        }

        return $v;
    }

    /**
     * Convert a raw (key-keyed) ACF value back to the name-keyed writer input shape.
     *
     * @param  array<mixed>  $field
     * @param  mixed  $v
     * @return mixed
     */
    private function raw_to_names(array $field, $v)
    {
        switch ($field['type']) {
            case 'repeater':
                $rows = [];
                $subs = Value::lookup($field['sub_fields'] ?? null);
                foreach ((array) $v as $row) {
                    $r = [];
                    $cells = Value::lookup($row);
                    foreach ($subs as $sub) {
                        $sub = Value::expect_array($sub);
                        $key = Value::key($sub['key']);
                        if (isset($cells[$key]) && $this->usable_raw($sub, $cells[$key]) && $this->sub_visible($sub, $cells, $subs)) {
                            $conv = $this->raw_to_names($sub, $cells[$key]);
                            if ($conv !== []) {
                                $r[Value::key($sub['name'])] = $conv;
                            }
                        }
                    }

                    $rows[] = $r;
                }

                return $rows;
            case 'group':
            case 'clone':
                $g = [];
                $subs = Value::lookup($field['sub_fields'] ?? null);
                $cells = Value::lookup($v);
                foreach ($subs as $sub) {
                    $sub = Value::expect_array($sub);
                    $key = Value::key($sub['key']);
                    if (isset($cells[$key]) && $this->usable_raw($sub, $cells[$key]) && $this->sub_visible($sub, $cells, $subs)) {
                        $conv = $this->raw_to_names($sub, $cells[$key]);
                        if ($conv !== []) {
                            $g[Value::key($sub['name'])] = $conv;
                        }
                    }
                }

                return $g;
            case 'true_false':
                return (bool) $v;
            default:
                return $v;
        }
    }

    /**
     * Is a sub-field shown in the form, given its siblings? Hidden sub-fields are not submitted.
     *
     * @param  array<mixed>  $sub
     * @param  array<mixed>  $siblings
     * @param  array<mixed>  $sub_fields
     */
    private function sub_visible(array $sub, array $siblings, array $sub_fields): bool
    {
        $by_key = $this->by_key;
        foreach ($sub_fields as $s) {
            $s = Value::expect_array($s);
            $by_key[Value::key($s['key'])] = $s;
        }

        return Acf_Writer::conditions_met($sub, array_merge($this->raw, $siblings), $by_key);
    }

    /**
     * A raw sub-field value worth sending to the writer: not empty, and not bound to a missing taxonomy.
     *
     * @param  array<mixed>  $field
     * @param  mixed  $v
     */
    private function usable_raw(array $field, $v): bool
    {
        if ($field['type'] === 'taxonomy' && ! taxonomy_exists(Value::str($field['taxonomy']))) {
            return false;
        }

        if ($v === null || $v === false) {
            return false;
        }

        // A blank reference cannot be resolved; blank text is a real value the form sends.
        if (in_array($field['type'], ['taxonomy', 'post_object', 'relationship', 'image', 'file', 'gallery', 'user'], true)) {
            return ! Acf_Writer::is_empty_value($v);
        }

        return true;
    }

    /**
     * @param  mixed  $v
     * @return mixed
     */
    private function normalize($v)
    {
        // ACF returns false for "no value stored", and an empty multi-value field may be stored as ""
        // or read back as its [] default. All of these mean "no value": false and null read as an empty
        // string below, and an empty list is the case that needs its own answer.
        if ($v === []) {
            return '';
        }

        if (is_array($v)) {
            return wp_json_encode(array_map([$this, 'normalize'], $v));
        }

        return trim(Value::str($v));
    }

    /**
     * @param  mixed  $v
     */
    private function short($v): string
    {
        $s = is_array($v) ? wp_json_encode($v) : Value::str($v);
        if ($s === false) {
            return 'UNENCODABLE';
        }

        return mb_strlen($s) > 60 ? mb_substr($s, 0, 57).'...' : $s;
    }
}
