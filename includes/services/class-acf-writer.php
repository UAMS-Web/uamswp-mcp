<?php

declare(strict_types=1);
/**
 * Writes ACF-backed content the way the admin form does.
 *
 * Why this exists: Find-a-Doc hangs every derivation (provider full name, region, portal,
 * bidirectional relationship sync, excerpt, FacetWP index, spotlight title) on acf/save_post
 * handlers that read $_POST['acf'] keyed by FIELD KEY. Calling update_field() directly skips
 * all of them. acf_save_post( $post_id, $values ) sets $_POST['acf'] = $values and fires the
 * full acf/save_post chain, which is what this class drives.
 *
 * Callers speak FIELD NAMES. This class maps names to keys, resolves human references
 * (term names, post titles, image URLs) to IDs, validates required fields including
 * conditional logic, and returns the canonical record after save.
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Acf_Writer
{
    private Reference_Resolver $resolver;

    /** @var string[] collected non-fatal notes for the caller */
    private array $warnings = [];

    public function __construct(?Reference_Resolver $resolver = null)
    {
        $this->resolver = $resolver ?: new Reference_Resolver;
    }

    /**
     * Create or update a post with ACF values.
     *
     * @param  array{post_type: string, post_id?: mixed, post?: mixed, fields?: mixed, reject?: mixed, dry_run?: mixed, always_post?: mixed, after_save?: mixed}  $args  {
     *
     * @type string $post_type   Required.
     * @type int $post_id     0 to create.
     * @type array $post        wp_insert_post fields (post_title, post_status, post_parent, post_name, post_content, post_excerpt, menu_order).
     * @type array $fields      name => value, nested by name for groups/repeaters.
     * @type string[] $reject      field names that may not be set (derived fields).
     * @type bool $dry_run     Validate only.
     * @type callable $after_save  Optional callback( int $post_id ) after acf_save_post.
     *                }
     *
     * @return array<mixed>|WP_Error {post_id, status, edit_url, preview_url, warnings, derived, dry_run, would_write}
     */
    public function write(array $args)
    {
        // Keep ACF Custom Database Tables from serving stale post meta for fields read more than
        // once in this request (see fresh_custom_table_reads()). Removed again when the write ends.
        $guard = self::fresh_custom_table_reads();
        try {
            return $this->do_write($args);
        } finally {
            if ($guard) {
                remove_filter('acf/pre_load_value', $guard, 9);
            }
        }
    }

    /**
     * ACF Custom Database Tables 1.1.0-beta3 keeps field handlers for only the field read last
     * (ACFGetFieldIntercept::map_field_handlers_to_keys() replaces the whole map) but remembers
     * every field it has handled. When a request reads field A, then B, then A again after a save
     * cleared ACF's value cache, A is "handled" with no handler and ACF falls back to the post meta
     * copy, which is stale for many providers and locations. Find-a-Doc's save handlers and
     * Relevanssi indexing re-read fields inside the save chain, so a location excerpt was rebuilt
     * from stale text. Clearing the intercept (its public reset()) before each read makes every
     * read load from the custom table again.
     *
     * @return callable|null the filter added, to remove later; null when the plugin is not active.
     */
    private static function fresh_custom_table_reads(): ?callable
    {
        global $wp_filter;
        $hook = Value::lookup($wp_filter)['acf/pre_load_value'] ?? null;
        if (empty($hook)) {
            return null;
        }

        $intercept = null;
        foreach (Value::each(Value::property($hook, 'callbacks')) as $callbacks) {
            foreach (Value::each($callbacks) as $cb) {
                $fn = Value::row($cb)['function'];
                if (is_array($fn) && is_object($fn[0]) && method_exists($fn[0], 'reset')
                    && str_contains($fn[0]::class, 'ACFCustomDatabaseTables')) {
                    $intercept = $fn[0];
                }
            }
        }

        if (! $intercept) {
            return null;
        }

        // Only before a top-level field (parent is a field group). Sub-field reads inside a
        // repeater or group rely on the handlers their parent's read just mapped.
        $guard = static function ($value, $post_id = null, $field = []) use ($intercept) {
            // Any default that does not start with group_ reads the same, so replacing '' changes nothing.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if (is_array($field) && str_starts_with(Value::str($field['parent'] ?? ''), 'group_')) {
                $intercept->reset();
            }

            return $value;
        };
        add_filter('acf/pre_load_value', $guard, 9, 3);

        return $guard;
    }

    /**
     * @see write()
     *
     * @param  array{post_type: string, post_id?: mixed, post?: mixed, fields?: mixed, reject?: mixed, dry_run?: mixed, always_post?: mixed, after_save?: mixed}  $args
     * @return array<mixed>|WP_Error
     */
    private function do_write(array $args)
    {
        $this->warnings = [];
        $post_type = $args['post_type'];
        $post_id = Value::int($args['post_id'] ?? 0);
        $post_fields = Value::lookup($args['post'] ?? null);
        $values_by_name = (array) ($args['fields'] ?? []);
        $reject = (array) ($args['reject'] ?? []);
        $dry_run = ! empty($args['dry_run']);

        if (! function_exists('acf_save_post')) {
            if ($values_by_name !== []) {
                return new WP_Error('uamswp_no_acf', 'ACF PRO is not active; ACF fields cannot be written.');
            }

            return $this->write_without_acf($post_type, $post_id, $post_fields, $dry_run, $args['after_save'] ?? null);
        }

        if (! post_type_exists($post_type)) {
            return new WP_Error('uamswp_bad_type', "Unknown post type: {$post_type}");
        }

        if ($post_id && get_post_type($post_id) !== $post_type) {
            return new WP_Error('uamswp_type_mismatch', "Post {$post_id} is not a {$post_type}.");
        }

        $definitions = Acf_Schema::fields_for(['post_type' => $post_type]);
        $errors = [];

        // 1. Reject unknown and derived names.
        foreach (array_keys($values_by_name) as $name) {
            if (in_array($name, $reject, true)) {
                $errors[] = [
                    'field' => $name,
                    'message' => 'This field is derived on save and cannot be set directly.',
                ];
            } elseif (! isset($definitions[$name])) {
                $errors[] = [
                    'field' => $name,
                    'message' => 'Unknown field for post type '.$post_type.'. Call get-schema.',
                ];
            }
        }

        if ($errors !== []) {
            return new WP_Error('uamswp_validation', 'Validation failed.', ['errors' => $errors]);
        }

        // 2. Convert names to keys, resolving references.
        $incoming = [];
        foreach ($values_by_name as $name => $value) {
            $converted = $this->to_key_value($definitions[$name], $value, $errors, $name);
            if ($converted !== null) {
                $incoming[Value::key($definitions[$name]['key'])] = $converted;
            }
        }

        if ($errors !== []) {
            return new WP_Error('uamswp_validation', 'Validation failed.', ['errors' => $errors]);
        }

        // 3. Merge with existing values on update so priority-5 handlers see the whole record.
        // Like the admin form, leave out fields hidden by conditional logic (their own or their
        // tab's): the form does not submit them, so ACF neither validates nor overwrites them.
        $merged = $incoming;
        if ($post_id) {
            $existing = [];
            foreach ($definitions as $field) {
                if (array_key_exists(Value::key($field['key']), $merged)) {
                    continue;
                }

                $v = get_field($field['key'], $post_id, false);
                if ($v !== null && $v !== false) {
                    $existing[Value::key($field['key'])] = $v;
                }
            }

            $all = $merged + $existing;
            $by_key = [];
            foreach ($definitions as $field) {
                $by_key[Value::key($field['key'])] = $field;
            }

            foreach ($existing as $key => $v) {
                if (self::visible_in_form($by_key[$key], $all, $by_key)) {
                    $merged[$key] = $this->form_shape($by_key[$key], $v, $all, $by_key);
                }
            }
        }

        // 3b. Fields a save handler reads straight from $_POST['acf'] (Find-a-Doc's provider save reads
        // nine). The admin form always posts a field it shows, blank when empty, so post those too;
        // a field the form hides is left out, as the form leaves it out.
        $always = (array) ($args['always_post'] ?? []);
        if ($always !== []) {
            $defs_by_key = [];
            foreach ($definitions as $field) {
                $defs_by_key[Value::key($field['key'])] = $field;
            }

            foreach ($always as $name) {
                $name = Value::key($name);
                if (! isset($definitions[$name]) || array_key_exists(Value::key($definitions[$name]['key']), $merged)) {
                    continue;
                }

                if (self::visible_in_form($definitions[$name], $merged, $defs_by_key)) {
                    $merged[Value::key($definitions[$name]['key'])] = '';
                }
            }
        }

        // 4. Required-field check (ACF's validator only inspects supplied values).
        $this->check_required($definitions, $merged, $errors, $reject);

        // 5. ACF's own per-field validation (min/max, image ratio hooks, spotlight rules).
        if (function_exists('acf_reset_validation_errors')) {
            acf_reset_validation_errors();
        }

        // Validate as the admin form does: its validation request carries the whole submission in
        // $_POST['acf'], and some validators read it there (Find-a-Doc's spotlight image check).
        $saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
        $_POST = ['acf' => $merged];
        try {
            acf_validate_values($merged, 'acf');
        } finally {
            $_POST = $saved_post;
        }

        // ACF returns false, not an empty array, when there are no errors.
        $acf_errors = acf_get_validation_errors();
        foreach (is_array($acf_errors) ? $acf_errors : [] as $err) {
            $err = Value::lookup($err);
            $errors[] = [
                'field' => $this->input_to_name(Value::str($err['input'] ?? '')),
                'message' => wp_strip_all_tags(Value::str($err['message'] ?? 'Invalid value')),
            ];
        }

        if (function_exists('acf_reset_validation_errors')) {
            acf_reset_validation_errors();
        }

        // 5b. Image sizes of images sent in this call (an image already on the record is left
        // alone). The admin form's media picker checks these; ACF does not re-check on save.
        foreach (array_keys($values_by_name) as $name) {
            $def = $definitions[$name] ?? null;
            if (! $def || ! in_array($def['type'], ['image', 'gallery'], true) || ! array_key_exists(Value::key($def['key']), $merged)) {
                continue;
            }

            $sent = $merged[Value::key($def['key'])];
            // A gallery value is always a list by here: the conversion turns a single image into one.
            // @pest-mutate-ignore: RemoveArrayCast
            foreach ($def['type'] === 'gallery' ? (array) $sent : [$sent] as $image) {
                $problem = Acf_Schema::image_size_problem($def, $image);
                if ($problem) {
                    $errors[] = [
                        'field' => $name,
                        'message' => $problem,
                    ];
                }
            }
        }

        if ($errors !== []) {
            return new WP_Error('uamswp_validation', 'Validation failed.', ['errors' => $errors]);
        }

        $would_write = $this->keys_to_names($merged, $definitions);

        if ($dry_run) {
            return [
                'dry_run' => true,
                'post_id' => $post_id,
                'post' => $post_fields,
                'would_write' => $would_write,
                'warnings' => $this->warnings,
            ];
        }

        // 6. Insert or update the post row.
        $post_fields['post_type'] = $post_type;
        if ($post_id) {
            $post_fields['ID'] = $post_id;
            /** @var array{ID?: int, post_type?: string, post_status?: string, post_title?: string, post_name?: string, post_content?: string, post_excerpt?: string, post_parent?: int, menu_order?: int, page_template?: string} $slashed */
            $slashed = wp_slash($post_fields);
            $result = wp_update_post($slashed, true);
        } else {
            if (empty($post_fields['post_status'])) {
                $post_fields['post_status'] = 'draft';
            }

            /** @var array{ID?: int, post_type?: string, post_status?: string, post_title?: string, post_name?: string, post_content?: string, post_excerpt?: string, post_parent?: int, menu_order?: int, page_template?: string} $slashed */
            $slashed = wp_slash($post_fields);
            $result = wp_insert_post($slashed, true);
        }

        if (is_wp_error($result)) {
            return $result;
        }

        $post_id = (int) $result;

        // 7. Fire the full ACF save chain exactly as the admin form would.
        $this->run_save_chain($post_id, $merged);

        if (! empty($args['after_save']) && is_callable($args['after_save'])) {
            call_user_func($args['after_save'], $post_id);
        }

        return $this->result($post_id, $definitions, array_keys($values_by_name));
    }

    /**
     * Plain post write for installs without ACF (post fields only).
     *
     * @param  array<mixed>  $post_fields
     * @param  mixed  $after_save  Called when it is callable.
     * @return array<mixed>|WP_Error
     */
    private function write_without_acf(string $post_type, int $post_id, array $post_fields, bool $dry_run, $after_save)
    {
        if ($dry_run) {
            return [
                'dry_run' => true,
                'post_id' => $post_id,
                'post' => $post_fields,
                'would_write' => [],
                'warnings' => [],
            ];
        }

        $post_fields['post_type'] = $post_type;
        if ($post_id) {
            $post_fields['ID'] = $post_id;
            /** @var array{ID?: int, post_type?: string, post_status?: string, post_title?: string, post_name?: string, post_content?: string, post_excerpt?: string, post_parent?: int, menu_order?: int, page_template?: string} $slashed */
            $slashed = wp_slash($post_fields);
            $result = wp_update_post($slashed, true);
        } else {
            $post_fields['post_status'] ??= 'draft';
            /** @var array{ID?: int, post_type?: string, post_status?: string, post_title?: string, post_name?: string, post_content?: string, post_excerpt?: string, post_parent?: int, menu_order?: int, page_template?: string} $slashed */
            $slashed = wp_slash($post_fields);
            $result = wp_insert_post($slashed, true);
        }

        if (is_wp_error($result)) {
            return $result;
        }

        if (is_callable($after_save)) {
            call_user_func($after_save, (int) $result);
        }

        return $this->result((int) $result, [], []);
    }

    /**
     * Isolate the save: no stray request data, and $_POST['acf'] is cleared afterwards.
     * The global $post is set to the saved post, as on the admin edit screen, because some
     * Find-a-Doc handlers (the excerpt builder) read it instead of the $post_id argument.
     *
     * @param  array<mixed>  $values
     */
    private function run_save_chain(int $post_id, array $values): void
    {
        global $post;
        $saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
        $saved_global = $post;
        $_POST = [];
        $post = get_post($post_id); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
        try {
            acf_save_post($post_id, $values);
        } finally {
            $_POST = $saved_post;
            unset($_POST['acf']);
            $post = $saved_global; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
        }

        clean_post_cache($post_id);
    }

    /**
     * @param  array<array<mixed>>  $definitions
     * @param  array<mixed>  $written_names
     * @return array<mixed>|WP_Error
     */
    private function result(int $post_id, array $definitions, array $written_names): array|WP_Error
    {
        $post = get_post($post_id);
        if (! $post) {
            return new WP_Error('uamswp_no_post', "Post {$post_id} could not be read back after saving.", ['post_id' => $post_id]);
        }

        $derived = [];
        foreach ($definitions as $name => $field) {
            if (in_array($name, $written_names, true)) {
                continue;
            }

            // Report scalar values that the save chain produced, so the caller can confirm them.
            $v = get_field($field['key'], $post_id, false);
            if (is_scalar($v) && $v !== '' && in_array($field['type'], ['text', 'textarea', 'select', 'taxonomy', 'number'], true)) {
                $derived[$name] = $v;
            }
        }

        return [
            'post_id' => $post_id,
            'post_type' => $post->post_type,
            'status' => $post->post_status,
            'title' => $post->post_title,
            'slug' => $post->post_name,
            'excerpt' => $post->post_excerpt,
            'parent' => (int) $post->post_parent,
            'edit_url' => get_edit_post_link($post_id, 'raw'),
            'preview_url' => get_preview_post_link($post_id),
            'permalink' => get_permalink($post_id),
            'derived' => $derived,
            'warnings' => $this->warnings,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Name to key conversion and reference resolution */
    /* ------------------------------------------------------------------ */

    /**
     * @param  array<mixed>  $field
     * @param  mixed  $value
     * @param  array<mixed>  $errors
     * @return mixed|null value in $_POST['acf'] shape, or null if an error was recorded.
     */
    private function to_key_value(array $field, $value, array &$errors, string $path)
    {
        $type = $field['type'];

        switch ($type) {
            case 'group':
            case 'clone':
                if (! is_array($value)) {
                    $errors[] = [
                        'field' => $path,
                        'message' => 'Expected an object.',
                    ];

                    return null;
                }

                return $this->convert_sub_fields(Value::lookup($field['sub_fields'] ?? null), $value, $errors, $path);

            case 'repeater':
                if (! is_array($value)) {
                    $errors[] = [
                        'field' => $path,
                        'message' => 'Expected an array of rows.',
                    ];

                    return null;
                }

                $rows = [];
                $i = 0;
                foreach ($value as $row) {
                    if (! is_array($row)) {
                        $errors[] = [
                            'field' => "{$path}[{$i}]",
                            'message' => 'Each row must be an object.',
                        ];

                        return null;
                    }

                    $rows['row-'.$i] = $this->convert_sub_fields(Value::lookup($field['sub_fields'] ?? null), $row, $errors, "{$path}[{$i}]");
                    $i++;
                }

                return $rows;

            case 'flexible_content':
                $errors[] = [
                    'field' => $path,
                    'message' => 'Flexible content is not supported by the writer in this version.',
                ];

                return null;

            case 'taxonomy':
                $taxonomy = $field['taxonomy'];

                // ACF PRO 6.8.13 ignores a Save Terms value the user may not assign and reports the
                // save as done, so refuse it here, on every ACF PRO version (#147).
                $saved_to = empty($field['save_terms']) ? false : get_taxonomy(Value::expect_string($taxonomy));
                if ($saved_to && ! current_user_can(Value::str($saved_to->cap->assign_terms))) {
                    $errors[] = [
                        'field' => $path,
                        'message' => 'Your account may not assign '.$saved_to->name.' terms, so this field cannot be set. Leave it out, or ask someone who may.',
                    ];

                    return null;
                }

                $multi = in_array($field['field_type'] ?? 'select', ['multi_select', 'checkbox'], true);
                $items = $multi ? (array) $value : [$value];
                $ids = [];
                foreach ($items as $item) {
                    if (in_array($item, ['', null, false], true)) {
                        continue;
                    }

                    $r = $this->resolver->term(Value::expect_string($taxonomy), $item);
                    if (is_wp_error($r)) {
                        $errors[] = [
                            'field' => $path,
                            'message' => $r->get_error_message(),
                            'candidates' => $r->get_error_data(),
                        ];

                        return null;
                    }

                    $ids[] = (string) $r;
                }

                return $multi ? $ids : ($ids[0] ?? '');

            case 'post_object':
            case 'relationship':
                $types = (array) ($field['post_type'] ?? []);
                $multi = ($type === 'relationship') || ! empty($field['multiple']);
                $items = $multi ? (array) $value : [$value];
                $ids = [];
                foreach ($items as $item) {
                    if (in_array($item, ['', null, false], true)) {
                        continue;
                    }

                    $r = $this->resolver->post(Value::strings($types), $item);
                    if (is_wp_error($r)) {
                        $errors[] = [
                            'field' => $path,
                            'message' => $r->get_error_message(),
                            'candidates' => $r->get_error_data(),
                        ];

                        return null;
                    }

                    $ids[] = (string) $r;
                }

                return $multi ? $ids : ($ids[0] ?? '');

            case 'image':
            case 'file':
                if ($value === '' || $value === null) {
                    return '';
                }

                $r = $this->resolver->attachment($value);
                if (is_wp_error($r)) {
                    $errors[] = [
                        'field' => $path,
                        'message' => $r->get_error_message(),
                    ];

                    return null;
                }

                return (string) $r;

            case 'gallery':
                $ids = [];
                foreach ((array) $value as $item) {
                    $r = $this->resolver->attachment($item);
                    if (is_wp_error($r)) {
                        $errors[] = [
                            'field' => $path,
                            'message' => $r->get_error_message(),
                        ];

                        return null;
                    }

                    $ids[] = (string) $r;
                }

                return $ids;

            case 'user':
                $r = $this->resolver->user($value);
                if (is_wp_error($r)) {
                    $errors[] = [
                        'field' => $path,
                        'message' => $r->get_error_message(),
                    ];

                    return null;
                }

                return (string) $r;

            case 'true_false':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';

            case 'link':
                if (is_string($value)) {
                    $value = ['url' => $value];
                }

                $value = Value::lookup($value);

                return [
                    'title' => Value::str($value['title'] ?? ''),
                    'url' => esc_url_raw(Value::str($value['url'] ?? '')),
                    'target' => Value::str($value['target'] ?? ''),
                ];

            case 'checkbox':
                // Nothing checked: the admin form posts its hidden "" input, and ACF stores "".
                $checked = array_values(
                    array_filter(
                        Value::strings((array) $value),
                        static fn (string $v): bool => $v !== ''
                    )
                );

                return $checked !== [] ? $checked : '';

            case 'select':
                if (! empty($field['multiple'])) {
                    return Value::strings((array) $value);
                }

                return is_scalar($value) ? (string) $value : '';

            case 'google_map':
                return is_array($value) ? $value : ['address' => Value::str($value)];

            case 'wysiwyg':
                return wp_kses_post(Value::str($value));

            default:
                if (is_array($value)) {
                    return $value;
                }

                return Value::str($value);
        }
    }

    /**
     * @param  array<mixed>  $sub_fields
     * @param  array<mixed>  $values
     * @param  array<mixed>  $errors
     * @return array<mixed>
     */
    private function convert_sub_fields(array $sub_fields, array $values, array &$errors, string $path): array
    {
        $by_name = [];
        foreach ($sub_fields as $sub) {
            $sub = Value::expect_array($sub);
            if (in_array($sub['type'], Acf_Schema::LAYOUT_TYPES, true)) {
                continue;
            }

            $by_name[Value::key($sub['name'])] = $sub;
        }

        $out = [];
        foreach ($values as $name => $value) {
            if (! isset($by_name[$name])) {
                $errors[] = [
                    'field' => "{$path}.{$name}",
                    'message' => 'Unknown sub-field.',
                ];

                continue;
            }

            $conv = $this->to_key_value($by_name[$name], $value, $errors, "{$path}.{$name}");
            if ($conv !== null) {
                $out[Value::key($by_name[$name]['key'])] = $conv;
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Required and conditional-logic checks */
    /* ------------------------------------------------------------------ */

    /**
     * @param  array<array<mixed>>  $definitions
     * @param  array<mixed>  $values_by_key
     * @param  array<mixed>  $errors
     * @param  array<mixed>  $skip
     */
    private function check_required(array $definitions, array $values_by_key, array &$errors, array $skip = []): void
    {
        $by_key = [];
        foreach ($definitions as $f) {
            $by_key[Value::key($f['key'])] = $f;
        }

        foreach ($definitions as $name => $field) {
            // Derived fields are filled by the save chain; deprecated tabs are hidden in the UI.
            if (empty($field['required']) || in_array($name, $skip, true)) {
                continue;
            }

            // Hidden in the form (own or tab conditional logic) means not submitted, so not required.
            if (! self::visible_in_form($field, $values_by_key, $by_key)) {
                continue;
            }

            $v = $values_by_key[Value::key($field['key'])] ?? null;
            if (self::is_empty_value($v)) {
                $errors[] = [
                    'field' => $name,
                    'message' => 'Required.',
                ];
            }
        }
    }

    /**
     * Turn a raw stored value back into what the admin form would post for it, so an update
     * that re-sends existing values stores them unchanged: reference IDs as strings (get_field
     * raw returns integers for some), and repeater or group sub-fields hidden by their own
     * conditional logic left out (the form does not submit them).
     *
     * @param  array<mixed>  $field
     * @param  mixed  $value
     * @param  array<mixed>  $context  Top-level values by field key, for sub-field conditions.
     * @param  array<mixed>  $by_key  Top-level definitions by field key.
     * @return mixed
     */
    private function form_shape(array $field, $value, array $context, array $by_key)
    {
        switch ($field['type']) {
            case 'repeater':
                if (! is_array($value)) {
                    return $value;
                }

                $rows = [];
                foreach ($value as $i => $row) {
                    $rows[$i] = is_array($row) ? $this->form_shape_subs($field, $row, $context, $by_key) : $row;
                }

                return $rows;

            case 'group':
            case 'clone':
                return is_array($value) ? $this->form_shape_subs($field, $value, $context, $by_key) : $value;

            case 'taxonomy':
            case 'post_object':
            case 'relationship':
            case 'user':
            case 'image':
            case 'file':
            case 'gallery':
                // Nothing selected: the form posts "" and ACF stores "", not an empty array
                // (seen on a location's location_service_line after an admin-form save).
                if ($value === [] && $field['type'] === 'taxonomy') {
                    return '';
                }

                if (is_array($value)) {
                    return array_map(
                        static fn ($v): mixed => is_scalar($v) ? (string) $v : $v,
                        $value
                    );
                }

                return is_int($value) ? (string) $value : $value;

            default:
                return $value;
        }
    }

    /**
     * Sub-fields of one repeater row or group, shaped, with hidden sub-fields left out.
     *
     * @param  array<mixed>  $field
     * @param  array<mixed>  $values
     * @param  array<mixed>  $context
     * @param  array<mixed>  $by_key
     * @return array<mixed>
     */
    private function form_shape_subs(array $field, array $values, array $context, array $by_key): array
    {
        $sub_by_key = $by_key;
        foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
            $sub = Value::expect_array($sub);
            $sub_by_key[Value::key($sub['key'])] = $sub;
        }

        $siblings = array_merge($context, $values);
        $subs = [];
        foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
            $sub = Value::expect_array($sub);
            $subs[Value::key($sub['key'])] = $sub;
        }

        $out = [];
        foreach ($values as $key => $v) {
            if (! isset($subs[$key])) {
                $out[$key] = $v; // Unknown key: pass through untouched rather than lose data.

                continue;
            }

            if (! self::conditions_met($subs[$key], $siblings, $sub_by_key)) {
                continue;
            }

            $out[$key] = $this->form_shape($subs[$key], $v, $siblings, $sub_by_key);
        }

        return $out;
    }

    /**
     * Would the admin form show (and so submit) this top-level field? Its own conditional
     * logic and its enclosing tab's must both be met.
     *
     * @param  array<mixed>  $field
     * @param  array<mixed>  $values
     * @param  array<mixed>  $by_key
     */
    public static function visible_in_form(array $field, array $values, array $by_key): bool
    {
        if (! self::conditions_met($field, $values, $by_key)) {
            return false;
        }

        $tab = Acf_Schema::enclosing_tab($field);

        return ! $tab || self::conditions_met($tab, $values, $by_key);
    }

    /**
     * Evaluate ACF conditional logic (groups are OR, rules within a group are AND).
     *
     * @param  array<mixed>  $field  Field with optional conditional_logic.
     * @param  array<mixed>  $values  Sibling values keyed by field key.
     * @param  array<mixed>  $by_key  Sibling definitions keyed by key.
     */
    public static function conditions_met(array $field, array $values, array $by_key): bool
    {
        $logic = $field['conditional_logic'] ?? null;
        if (empty($logic) || ! is_array($logic)) {
            return true;
        }

        foreach ($logic as $group) {
            $all = true;
            foreach ((array) $group as $rule) {
                $rule = Value::lookup($rule);
                $target = $rule['field'] ?? '';
                $at = Value::key($target);
                // ACF's form drops a rule whose target field does not exist; a group left empty passes.
                if (! isset($by_key[$at]) && function_exists('acf_get_field') && ! acf_get_field($target)) {
                    continue;
                }

                $op = $rule['operator'] ?? '==';
                $want = Value::str($rule['value'] ?? '');
                $have = $values[$at] ?? null;
                // Fall back to the target field's default when the caller omitted it.
                $definition = Value::lookup($by_key[$at] ?? null);
                if ($have === null && isset($definition['default_value'])) {
                    $have = $definition['default_value'];
                }

                $have_s = is_array($have) ? $have : Value::str($have);
                $ok = match ($op) {
                    '==' => is_array($have_s) ? in_array($want, Value::strings($have_s), true) : ($have_s === $want),
                    '!=' => is_array($have_s) ? ! in_array($want, Value::strings($have_s), true) : ($have_s !== $want),
                    '==empty' => self::is_empty_value($have),
                    '!=empty' => ! self::is_empty_value($have),
                    '==contains' => is_string($have_s) && str_contains($have_s, $want),
                    '==pattern' => is_string($have_s) && preg_match('/'.str_replace('/', '\/', $want).'/', $have_s),
                    default => true,
                };

                if (! $ok) {
                    $all = false;
                    break;
                }
            }

            if ($all) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $v
     */
    public static function is_empty_value($v): bool
    {
        if (in_array($v, [null, '', false], true)) {
            return true;
        }

        if (is_array($v)) {
            if ($v === []) {
                return true;
            }

            // A link or map with an empty url/address counts as empty.
            if (array_key_exists('url', $v) && Value::str($v['url']) === '' && empty(
                array_filter(
                    $v,
                    static fn ($x): bool => is_array($x) ? $x !== [] : Value::str($x) !== ''
                )
            )) {
                return true;
            }

            if (array_key_exists('address', $v) && Value::str($v['address']) === '' && empty(
                array_filter(
                    $v,
                    static fn ($x): bool => is_array($x) ? $x !== [] : Value::str($x) !== ''
                )
            )) {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------ */
    /* Helpers */
    /* ------------------------------------------------------------------ */

    /**
     * @param  array<mixed>  $values_by_key
     * @param  array<array<mixed>>  $definitions
     * @return array<mixed>
     */
    private function keys_to_names(array $values_by_key, array $definitions): array
    {
        $names = [];
        foreach ($definitions as $name => $field) {
            if (array_key_exists(Value::key($field['key']), $values_by_key)) {
                $names[$name] = $values_by_key[Value::key($field['key'])];
            }
        }

        return $names;
    }

    /** acf[field_xxx][row-0][field_yyy] to a readable path. */
    private function input_to_name(string $input): string
    {
        preg_match_all('/\[([^\]]+)\]/', $input, $m);
        $parts = [];
        foreach ($m[1] as $seg) {
            if (str_starts_with($seg, 'field_')) {
                $f = function_exists('acf_get_field') ? acf_get_field($seg) : null;
                $parts[] = $f ? Value::str(Value::row($f)['name']) : $seg;
            } elseif (str_starts_with($seg, 'row-')) {
                $parts[] = '['.substr($seg, 4).']';
            }
        }

        return $parts !== [] ? implode('.', $parts) : $input;
    }

    /**
     * @return array<mixed>
     */
    // Nothing appends to the list yet, so a fixed empty array reads the same.
    // @pest-mutate-ignore: AlwaysReturnEmptyArray
    public function warnings(): array
    {
        return $this->warnings;
    }
}
