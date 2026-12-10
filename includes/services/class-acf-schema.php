<?php

declare(strict_types=1);
/**
 * Reads ACF field groups for a post type or taxonomy and produces:
 *   - a JSON Schema for LLM-facing input (field names, never keys),
 *   - a name => field definition map for the writer.
 */

namespace UAMSWP\MCP\Services;

defined('ABSPATH') || exit;

final class Acf_Schema
{
    /** Field types that carry no data and are never accepted as input. */
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; WriterSchemaLayoutTypesTest pins the list and that each type is left out.
    // @pest-mutate-ignore: RemoveArrayItem
    const LAYOUT_TYPES = ['tab', 'accordion', 'message', 'acfe_dynamic_message', 'acfe_button', 'acfe_hidden'];

    /**
     * enclosing_tab()'s cache: parent => field key => the tab the field sits under.
     *
     * @var array<string, array<int|string, array<mixed>|null>>
     */
    private static array $tabs = [];

    /**
     * All top-level fields for a location, flattened across groups, keyed by name.
     *
     * @param  array<mixed>  $location  e.g. ['post_type' => 'provider'] or ['taxonomy' => 'building'].
     * @return array<array<mixed>>
     */
    public static function fields_for(array $location): array
    {
        if (! function_exists('acf_get_field_groups')) {
            return [];
        }

        $fields = [];
        foreach (Value::each(acf_get_field_groups($location)) as $group) {
            foreach (Value::each(acf_get_fields($group)) as $field) {
                $field = Value::row($field);
                if (in_array($field['type'], self::LAYOUT_TYPES, true)) {
                    continue;
                }

                $fields[Value::key($field['name'])] = $field;
            }
        }

        return $fields;
    }

    /**
     * The tab a top-level field sits under, or null. ACF applies a tab's conditional logic
     * to every field under it, so a field under a hidden tab is hidden in the form too.
     *
     * @param  array<mixed>  $field
     * @return array<mixed>|null
     */
    public static function enclosing_tab(array $field): ?array
    {
        $parent = Value::str($field['parent'] ?? '');
        if ($parent === '' || ! function_exists('acf_get_fields')) {
            return null;
        }

        if (! isset(self::$tabs[$parent])) {
            self::$tabs[$parent] = [];
            $tab = null;
            foreach ((array) acf_get_fields($parent) as $f) {
                $f = Value::row($f);
                if ($f['type'] === 'tab') {
                    $tab = empty($f['endpoint']) ? $f : null;

                    continue;
                }

                self::$tabs[$parent][Value::key($f['key'])] = $tab;
            }
        }

        return self::$tabs[$parent][Value::key($field['key'])] ?? null;
    }

    /**
     * Fields marked as deprecated by their tab: ACF has no flag, so we look at the tab
     * label that precedes the field in group order.
     *
     * @param  array<mixed>  $location
     * @return string[] field names under a tab whose label contains "Deprecated".
     */
    public static function deprecated_names(array $location): array
    {
        if (! function_exists('acf_get_field_groups')) {
            return [];
        }

        $names = [];
        foreach (Value::each(acf_get_field_groups($location)) as $group) {
            $in_deprecated = false;
            foreach (Value::each(acf_get_fields($group)) as $field) {
                $field = Value::row($field);
                if ($field['type'] === 'tab') {
                    $in_deprecated = stripos(Value::expect_string($field['label']), 'deprecated') !== false;

                    continue;
                }

                if ($in_deprecated && ! in_array(Value::str($field['type']), self::LAYOUT_TYPES, true)) {
                    $names[] = Value::str($field['name']);
                }
            }
        }

        return $names;
    }

    /**
     * JSON Schema (object) for the writable fields of a location.
     *
     * @param  array<mixed>  $location  ACF location query.
     * @param  string[]  $exclude  field names to omit (derived or deprecated).
     * @return array<mixed>
     */
    public static function json_schema(array $location, array $exclude = []): array
    {
        $props = [];
        $required = [];
        foreach (self::fields_for($location) as $name => $field) {
            if (in_array($name, $exclude, true)) {
                continue;
            }

            $props[$name] = self::field_schema($field);
            if (! empty($field['required']) && ! self::is_conditional($field)) {
                $required[] = $name;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $props,
            'additionalProperties' => false,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @param  array<mixed>  $field
     */
    private static function is_conditional(array $field): bool
    {
        return ! empty($field['conditional_logic']) && is_array($field['conditional_logic']);
    }

    /**
     * Map one ACF field definition to a JSON Schema fragment.
     *
     * @param  array<mixed>  $field
     * @return array<mixed>
     */
    public static function field_schema(array $field): array
    {
        // wp_strip_all_tags() trims its result, so no trim() is needed around it.
        $desc = wp_strip_all_tags(Value::str($field['label'] ?? ''));
        if (! empty($field['instructions'])) {
            $desc .= '. '.wp_strip_all_tags(Value::str($field['instructions']));
        }

        if (self::is_conditional($field)) {
            $desc .= ! empty($field['required'])
                ? ' (Conditionally required; see conditional_logic in get-schema.)'
                : ' (Optional; shown only when its conditional_logic in get-schema is met.)';
        }

        switch ($field['type']) {
            case 'text':
            case 'textarea':
            case 'wysiwyg':
            case 'email':
            case 'url':
            case 'password':
            case 'maskfield':
            case 'color_picker':
                $s = ['type' => 'string'];
                if (! empty($field['maxlength'])) {
                    $s['maxLength'] = Value::int($field['maxlength']);
                }

                break;

            case 'number':
            case 'range':
                $s = ['type' => 'number'];
                break;

            case 'true_false':
                $s = ['type' => 'boolean'];
                break;

            case 'select':
            case 'radio':
            case 'button_group':
            case 'checkbox':
                $choices = array_keys(Value::lookup($field['choices'] ?? null));
                $choices = array_values(
                    array_filter(
                        $choices,
                        static fn (int|string $c): bool => $c !== ''
                    )
                );
                $one = ['type' => ['string', 'integer']];
                if ($choices !== []) {
                    $one = ['enum' => array_map(strval(...), $choices)];
                }

                $multi = ($field['type'] === 'checkbox') || ! empty($field['multiple']);
                $s = $multi ? [
                    'type' => 'array',
                    'items' => $one,
                ] : $one;
                $labels = [];
                foreach (Value::each($field['choices'] ?? []) as $val => $label) {
                    $labels[] = Value::str($val).' = '.wp_strip_all_tags(Value::str($label));
                }

                if ($labels !== []) {
                    $desc .= ' Choices: '.implode('; ', array_slice($labels, 0, 60)).'.';
                }

                break;

            case 'taxonomy':
                $one = [
                    'type' => ['string', 'integer'],
                    'description' => 'Term name, slug, or ID in taxonomy '.Value::str($field['taxonomy'] ?? ''),
                ];
                $multi = in_array($field['field_type'] ?? 'select', ['multi_select', 'checkbox'], true);
                $s = $multi ? [
                    'type' => 'array',
                    'items' => $one,
                ] : $one;
                $desc .= ' Taxonomy: '.Value::str($field['taxonomy'] ?? '').'.';
                break;

            case 'post_object':
            case 'relationship':
                $types = (array) ($field['post_type'] ?? ['any']);
                $one = [
                    'type' => ['string', 'integer'],
                    'description' => 'Post title, slug, or ID of type '.implode('|', Value::strings($types)),
                ];
                $multi = ($field['type'] === 'relationship') || ! empty($field['multiple']);
                $s = $multi ? [
                    'type' => 'array',
                    'items' => $one,
                ] : $one;
                break;

            case 'image':
            case 'file':
                $s = [
                    'type' => ['integer', 'string'],
                    'description' => 'Attachment ID, or a URL to sideload via media-from-url first.',
                ];
                break;

            case 'gallery':
                $s = [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                ];
                break;

            case 'link':
                $s = [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'target' => [
                            'type' => 'string',
                            'enum' => ['', '_blank'],
                        ],
                    ],
                    'required' => ['url'],
                ];
                break;

            case 'date_picker':
                $s = [
                    'type' => 'string',
                    'description' => 'Date as Ymd (e.g. 20260926)',
                ];
                break;

            case 'date_time_picker':
                $s = [
                    'type' => 'string',
                    'description' => 'Y-m-d H:i:s',
                ];
                break;

            case 'time_picker':
                $s = [
                    'type' => 'string',
                    'description' => 'Time as H:i:s (e.g. 08:00:00)',
                ];
                break;

            case 'google_map':
                $s = [
                    'type' => 'object',
                    'properties' => [
                        'address' => ['type' => 'string'],
                        'lat' => ['type' => 'number'],
                        'lng' => ['type' => 'number'],
                    ],
                ];
                break;

            case 'group':
                $s = [
                    'type' => 'object',
                    'properties' => [],
                    'additionalProperties' => false,
                ];
                foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
                    $sub = Value::expect_array($sub);
                    if (in_array($sub['type'], self::LAYOUT_TYPES, true)) {
                        continue;
                    }

                    $s['properties'][Value::key($sub['name'])] = self::field_schema($sub);
                }

                break;

            case 'repeater':
                $row = [
                    'type' => 'object',
                    'properties' => [],
                    'additionalProperties' => false,
                ];
                $req = [];
                foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
                    $sub = Value::expect_array($sub);
                    if (in_array($sub['type'], self::LAYOUT_TYPES, true)) {
                        continue;
                    }

                    $row['properties'][Value::key($sub['name'])] = self::field_schema($sub);
                    if (! empty($sub['required']) && ! self::is_conditional($sub)) {
                        $req[] = $sub['name'];
                    }
                }

                if ($req !== []) {
                    $row['required'] = $req;
                }

                $s = [
                    'type' => 'array',
                    'items' => $row,
                ];
                if (! empty($field['min'])) {
                    $s['minItems'] = Value::int($field['min']);
                }

                if (! empty($field['max'])) {
                    $s['maxItems'] = Value::int($field['max']);
                }

                break;

            case 'flexible_content':
                $s = [
                    'type' => 'array',
                    'description' => 'Flexible content rows; each row is {"layout": name, ...subfields}. Not supported by the writer in this version.',
                    'items' => ['type' => 'object'],
                ];
                break;

            case 'clone':
                // Clones expand into their source fields at runtime; ACF resolves them in acf_get_fields().
                $s = [
                    'type' => 'object',
                    'properties' => [],
                ];
                foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
                    $sub = Value::expect_array($sub);
                    $s['properties'][Value::key($sub['name'])] = self::field_schema($sub);
                }

                break;

            case 'user':
                $s = [
                    'type' => ['integer', 'string'],
                    'description' => 'User ID or login',
                ];
                break;

            default:
                $s = ['type' => ['string', 'number', 'boolean', 'array', 'object', 'null']];
        }

        $s['description'] = trim(($s['description'] ?? '').' '.$desc);
        if (isset($field['default_value']) && $field['default_value'] !== '' && is_scalar($field['default_value'])) {
            $s['default'] = $field['default_value'];
        }

        $s['x-acf-type'] = $field['type'];

        return $s;
    }

    /**
     * Does an image chosen for this field meet its size limits (min_width, min_height,
     * max_width, max_height)? The editor's media picker checks these when an image is picked;
     * ACF does not check them again on save, so the plugin must.
     *
     * @param  array<mixed>  $field  ACF image or gallery field.
     * @param  mixed  $value  Attachment ID. Anything else is left to other checks.
     * @return string|null Problem message, or null when the image fits or cannot be measured.
     */
    public static function image_size_problem(array $field, $value): ?string
    {
        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        $meta = wp_get_attachment_metadata((int) $value);
        if (! is_array($meta) || empty($meta['width']) || empty($meta['height'])) {
            return null;
        }

        $w = Value::int($meta['width']);
        $h = Value::int($meta['height']);
        $min_w = Value::int($field['min_width'] ?? 0);
        $min_h = Value::int($field['min_height'] ?? 0);
        $max_w = Value::int($field['max_width'] ?? 0);
        $max_h = Value::int($field['max_height'] ?? 0);
        if (($min_w && $w < $min_w) || ($min_h && $h < $min_h)) {
            return sprintf('Image %d is %dx%d; this field needs at least %s.', Value::int($value), $w, $h, self::size_text($min_w, $min_h));
        }

        if (($max_w && $w > $max_w) || ($max_h && $h > $max_h)) {
            return sprintf('Image %d is %dx%d; this field allows at most %s.', Value::int($value), $w, $h, self::size_text($max_w, $max_h));
        }

        return null;
    }

    private static function size_text(int $w, int $h): string
    {
        if ($w && $h) {
            return "{$w}x{$h}";
        }

        return $w ? "{$w} pixels wide" : "{$h} pixels tall";
    }
}
