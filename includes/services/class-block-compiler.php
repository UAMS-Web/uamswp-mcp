<?php

declare(strict_types=1);
/**
 * Compiles a typed "section spec" into Gutenberg block markup for the UAMS 2020 theme.
 *
 * A section is {"type": "<kind>", ...}. Kinds:
 *   prose        {markdown}                       -> core/heading, core/paragraph, core/list, core/quote
 *   html         {html}                           -> core/html
 *   section      {heading, hide_heading, background_color, sections: [...]} -> acf/uams-section with inner blocks
 *   <acf-block>  {fields: {...by field name}}     -> acf/<block> (cta, call-out, action-bar, link-list, hero,
 *                                                     image-side, text-stacked, text-overlay, uams-gallery,
 *                                                     counter-list, livewhale-calendar, uams-content, uams-news,
 *                                                     fad-providers, fad-locations, fad-recognitions)
 *
 * The compiler reads block field definitions from ACF at runtime, converts names to keys,
 * resolves references, and serialises with WordPress's own serialize_block(), so the output
 * is byte-compatible with what the editor saves.
 */

namespace UAMSWP\MCP\Services;

use WP_Error;

defined('ABSPATH') || exit;

final class Block_Compiler
{
    private Reference_Resolver $resolver;

    /** @var array<array<mixed>|string> */
    private array $errors = [];

    public function __construct(?Reference_Resolver $resolver = null)
    {
        $this->resolver = $resolver ?: new Reference_Resolver;
    }

    /**
     * @param  array<mixed>  $sections  Section spec list.
     * @param  int|null  $post_id  Post the content is for (used for template block whitelists).
     * @param  string|null  $template  Page template the content will be saved with, when it is not
     *                                 yet the post's saved template (a new page, or a template change).
     * @return string|WP_Error serialized block content.
     */
    public function compile(array $sections, ?int $post_id = null, string $post_type = 'page', ?string $template = null): WP_Error|string
    {
        $this->errors = [];
        $allowed = $this->allowed_blocks($post_id, $post_type, $template);
        $blocks = [];
        $from = []; // Section index of each block, for error paths.
        foreach (array_values($sections) as $i => $section) {
            $b = $this->compile_section($section, "sections[{$i}]", $allowed);
            if ($b !== null) {
                $blocks = array_merge($blocks, $b);
                // array_merge() renumbers the keys, so the start index of the filler does not matter.
                // @pest-mutate-ignore: DecrementInteger, IncrementInteger
                $from = array_merge($from, array_fill(0, count($b), $i));
            }
        }

        /** @var list<array{blockName?: string, attrs?: array<string, mixed>, innerBlocks?: array<int, array<string, mixed>>, innerHTML?: string, innerContent?: array<int, string|null>}> $blocks */
        if (! $this->errors) {
            // Render each ACF block once, as a visitor would see it. A block template that throws
            // (one read a missing group as an array) breaks the whole page, and the save itself
            // would fail midway when a search plugin renders the post on save.
            foreach ($blocks as $n => $block) {
                // Every block built here carries its name as a string, so neither the cast nor the default is ever reached.
                // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
                if (! str_starts_with((string) ($block['blockName'] ?? ''), 'acf/')) {
                    continue;
                }

                $problem = self::render_problem($block);
                if ($problem) {
                    $this->errors[] = [
                        'field' => "sections[{$from[$n]}]",
                        'message' => 'This block would break the page when shown: '.$problem.'. A field group or row the block template expects is probably missing; send it, with empty values if need be.',
                    ];
                }
            }
        }

        if ($this->errors) {
            return new WP_Error('uamswp_compile', 'Section spec has errors.', ['errors' => $this->errors]);
        }

        // The editor separates top-level blocks with a blank line; serialize_blocks() does not.
        return implode("\n\n", array_map(serialize_block(...), $blocks));
    }

    /**
     * Names of ACF blocks registered on this site (without the acf/ prefix).
     *
     * @return list<string>
     */
    public static function acf_block_names(): array
    {
        $names = [];
        foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
            if (str_starts_with($name, 'acf/')) {
                $names[] = substr($name, 4);
            }
        }

        sort($names);

        return $names;
    }

    /**
     * true when any block is allowed, else a list of allowed block names (empty when none is).
     *
     * @return true|string[]
     */
    public function allowed_blocks(?int $post_id, string $post_type, ?string $template = null)
    {
        if (! class_exists('WP_Block_Editor_Context')) {
            return true;
        }

        $has_template = $template !== null && $template !== '';
        $post = $post_id ? get_post($post_id) : null;
        if (! $post) {
            // A new post: emulate the object the theme's filter inspects. WordPress skips meta lookups
            // for ID 0, so a stand-in ID no real post can have is used when a template must be answered;
            // 'filter' => 'raw' keeps get_post() from re-reading the stand-in from the database.
            // The Unit stand-in for WP_Post takes an array or an object alike, so the cast cannot be observed there.
            // @pest-mutate-ignore: RemoveObjectCast
            $post = new \WP_Post(
                (object) [
                    'ID' => $has_template ? PHP_INT_MAX : 0,
                    'post_type' => $post_type,
                    'post_status' => 'draft',
                    'filter' => 'raw',
                ]
            );
        }

        // The UAMS 2020 theme picks its whitelist from get_page_template_slug( $post ), which reads the
        // saved _wp_page_template. A new page has none yet, and an update may change it, so answer that
        // read with the requested template while the whitelist is computed.
        $override = null;
        if ($has_template) {
            $id = (int) $post->ID;
            $override = (static fn ($value, $object_id, $meta_key) => (Value::int($object_id) === $id && $meta_key === '_wp_page_template') ? [$template] : $value);
            add_filter('get_post_metadata', $override, 10, 3);
        }

        try {
            $allowed = get_allowed_block_types(new \WP_Block_Editor_Context(['post' => $post]));
        } finally {
            if ($override) {
                remove_filter('get_post_metadata', $override, 10);
            }
        }

        // get_allowed_block_types() answers true (any block), false (none) or a list of names.
        if ($allowed === false) {
            return [];
        }

        return is_array($allowed) ? array_values($allowed) : true;
    }

    /**
     * @phpstan-impure
     *
     * @param  mixed  $section
     * @param  string[]|true  $allowed
     * @return array<mixed>[]|null parsed blocks or null on error.
     */
    private function compile_section($section, string $path, $allowed): ?array
    {
        // "kind" is accepted too: the tool description once called the section types "kinds".
        if (is_array($section) && empty($section['type']) && ! empty($section['kind'])) {
            $section['type'] = $section['kind'];
            unset($section['kind']);
        }

        if (! is_array($section) || empty($section['type'])) {
            $this->errors[] = [
                'field' => $path,
                'message' => 'Each section needs a "type": prose, html, section, or a block name such as cta.',
            ];

            return null;
        }

        $type = Value::str($section['type']);

        switch ($type) {
            case 'prose':
                return $this->prose_blocks(Value::str($section['markdown'] ?? ''), $allowed, $path);

            case 'html':
                if (! $this->block_allowed('core/html', $allowed, $path)) {
                    return null;
                }

                $html = wp_kses_post(Value::str($section['html'] ?? ''));

                return [self::block('core/html', [], $html)];

            case 'section':
                $inner = [];
                foreach (array_values((array) ($section['sections'] ?? [])) as $i => $child) {
                    $b = $this->compile_section($child, "{$path}.sections[{$i}]", $allowed);
                    if ($b !== null) {
                        $inner = array_merge($inner, $b);
                    }
                }

                $fields = [
                    'section_heading' => Value::str($section['heading'] ?? ''),
                    'section_hide_heading' => ! empty($section['hide_heading']),
                    'section_background_color' => Value::str($section['background_color'] ?? 'bg-auto'),
                ];
                $block = $this->acf_block('uams-section', $fields, $allowed, $path);
                if ($block === null) {
                    return null;
                }

                $block['innerBlocks'] = $inner;
                $block['innerContent'] = array_fill(0, count($inner), null);

                return [$block];

            default:
                $fields = (array) ($section['fields'] ?? []);
                $block = $this->acf_block($type, $fields, $allowed, $path);

                return $block ? [$block] : null;
        }
    }

    /**
     * @param  string[]|true  $allowed
     */
    private function block_allowed(string $name, $allowed, string $path): bool
    {
        if ($allowed === true || in_array($name, $allowed, true)) {
            return true;
        }

        $this->errors[] = [
            'field' => $path,
            'message' => $allowed === []
                ? "Block {$name} is not allowed: no blocks are allowed on this template."
                : "Block {$name} is not allowed on this template. Allowed: ".implode(', ', $allowed),
        ];

        return false;
    }

    /**
     * Build a parsed acf/<name> block from field values keyed by field name.
     *
     * @param  array<mixed>  $fields_by_name
     * @param  string[]|true  $allowed
     * @return array<mixed>|null
     */
    private function acf_block(string $short, array $fields_by_name, $allowed, string $path): ?array
    {
        $name = 'acf/'.$short;
        if (! \WP_Block_Type_Registry::get_instance()->is_registered($name)) {
            $this->errors[] = [
                'field' => $path,
                'message' => "Unknown block type \"{$short}\". Registered ACF blocks: ".implode(', ', self::acf_block_names()),
            ];

            return null;
        }

        if (! $this->block_allowed($name, $allowed, $path)) {
            return null;
        }

        $defs = Acf_Schema::fields_for(['block' => $name]);
        if ($defs === []) {
            $this->errors[] = [
                'field' => $path,
                'message' => "No ACF field group is attached to {$name}.",
            ];

            return null;
        }

        $data = [];
        foreach ($fields_by_name as $fname => $value) {
            if (! isset($defs[$fname])) {
                $this->errors[] = [
                    'field' => "{$path}.fields.{$fname}",
                    'message' => "Unknown field for {$name}. Fields: ".implode(', ', array_keys($defs)),
                ];

                continue;
            }

            $this->flatten_into($data, $defs[$fname], $fname, $value, "{$path}.fields.{$fname}");
        }

        $this->check_fields($defs, $fields_by_name, "{$path}.fields");
        // Attribute order matches what the editor saves: name, data, align, mode.
        $attrs = [
            'name' => $name,
            'data' => $data,
            'align' => 'full',
            'mode' => 'auto',
        ];
        if ($short === 'uams-section') {
            $attrs['mode'] = 'preview';
        }

        return self::block($name, $attrs, '');
    }

    /**
     * What the block editor asks of a field it shows (its conditional logic met): a required
     * field needs a value, and text keeps to its character limit. Hidden fields are skipped, as
     * the editor skips them. Groups and repeater rows are checked the same way, one level down.
     *
     * @param  array<array<mixed>>  $defs  Field definitions keyed by name.
     * @param  array<mixed>  $values  Submitted values keyed by name.
     * @param  string  $path  Error path for this level.
     * @param  array<mixed>  $outer_vals  Enclosing levels' values keyed by field key, for conditions.
     * @param  array<mixed>  $outer_defs  Enclosing levels' definitions keyed by field key.
     */
    private function check_fields(array $defs, array $values, string $path, array $outer_vals = [], array $outer_defs = []): void
    {
        $vals = $outer_vals;
        $by_key = $outer_defs;
        foreach ($defs as $name => $def) {
            $by_key[Value::key($def['key'])] = $def;
            if (array_key_exists($name, $values)) {
                $vals[Value::key($def['key'])] = $values[$name];
            }
        }

        foreach ($defs as $name => $def) {
            $shown = $outer_defs !== [] ? Acf_Writer::conditions_met($def, $vals, $by_key) : Acf_Writer::visible_in_form($def, $vals, $by_key);
            if (! $shown) {
                continue;
            }

            // A shown required field must be supplied. An explicit empty value is accepted, as the
            // editor saves blocks with required fields left blank (64 published blocks on
            // uamshealth.com, October 2026). An omitted field counts as its default, which the
            // editor form fills in.
            $given = array_key_exists($name, $values);
            $value = $given ? $values[$name] : ($def['default_value'] ?? null);
            $where = "{$path}.{$name}";
            if (! empty($def['required']) && ! $given && Acf_Writer::is_empty_value($value)) {
                $this->errors[] = [
                    'field' => $where,
                    'message' => 'Required.',
                ];

                continue;
            }

            $max = Value::int($def['maxlength'] ?? 0);
            if ($max && is_string($value) && in_array($def['type'], ['text', 'textarea'], true)) {
                $len = function_exists('acf_strlen') ? Value::int(acf_strlen($value)) : mb_strlen($value);
                if ($len > $max) {
                    $this->errors[] = [
                        'field' => $where,
                        'message' => "{$len} characters; the limit is {$max}.",
                    ];
                }
            }

            if ($given && in_array($def['type'], ['image', 'gallery'], true)) {
                foreach ($def['type'] === 'gallery' ? (array) $value : [$value] as $image) {
                    $problem = Acf_Schema::image_size_problem($def, $image);
                    if ($problem) {
                        $this->errors[] = [
                            'field' => $where,
                            'message' => $problem,
                        ];
                    }
                }
            }

            if ($def['type'] === 'repeater') {
                // The editor starts a repeater with its minimum rows, and the block templates
                // expect that many: an action bar sent with 1 item showed 2 blank buttons.
                $problem = self::row_count_problem($def, is_array($value) ? count($value) : 0);
                if ($problem) {
                    $this->errors[] = [
                        'field' => $where,
                        'message' => $problem,
                    ];
                }
            }

            if (! is_array($value) || empty($def['sub_fields'])) {
                continue;
            }

            $subs = [];
            foreach (Value::each($def['sub_fields']) as $sub) {
                $sub = Value::expect_array($sub);
                $subs[Value::key($sub['name'])] = $sub;
            }

            if ($def['type'] === 'group') {
                $this->unknown_sub_fields($subs, $value, $where);
                $this->check_fields($subs, $value, $where, $vals, $by_key);
            } elseif ($def['type'] === 'repeater') {
                foreach (array_values($value) as $i => $row) {
                    if (is_array($row)) {
                        $this->unknown_sub_fields($subs, $row, "{$where}[{$i}]");
                        $this->check_fields($subs, $row, "{$where}[{$i}]", $vals, $by_key);
                    }
                }
            }
        }
    }

    /**
     * Render a parsed block and report anything it throws, with file and line.
     *
     * @param  array{blockName?: string, attrs?: array<string, mixed>, innerBlocks?: array<int, array<string, mixed>>, innerHTML?: string, innerContent?: array<int, string|null>}  $block
     */
    private static function render_problem(array $block): ?string
    {
        $level = ob_get_level();
        ob_start();
        try {
            render_block($block);
        } catch (\Throwable $throwable) {
            return sprintf('%s (%s:%d)', $throwable->getMessage(), basename($throwable->getFile()), $throwable->getLine());
        } finally {
            // A template that throws can leave its own output buffers open; close them all.
            // Without the ob_end_clean() call the loop never ends, so that mutant can only time out and no test can fail it.
            // The marker sits on the loop, since one on the call itself does not stop a statement-removing mutator.
            // @pest-mutate-ignore: RemoveFunctionCall
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return null;
    }

    /**
     * A repeater's row count against its min and max, or null when it fits.
     *
     * @param  array<mixed>  $def
     */
    private static function row_count_problem(array $def, int $count): ?string
    {
        $min = Value::int($def['min'] ?? 0);
        $max = Value::int($def['max'] ?? 0);
        if ($count >= $min && (! $max || $count <= $max)) {
            return null;
        }

        if ($min && $max) {
            $need = $min === $max ? $min : "{$min} to {$max}";
        } else {
            $need = $min ? "at least {$min}" : "at most {$max}";
        }

        return sprintf('%d %s; this field needs %s.', $count, $count === 1 ? 'row' : 'rows', $need);
    }

    /**
     * Keys inside a group or repeater row that the field does not have. The writer would drop
     * them without a word (side_image_position sent inside side_image was lost that way).
     *
     * @param  array<mixed>  $subs
     * @param  array<mixed>  $value
     */
    private function unknown_sub_fields(array $subs, array $value, string $where): void
    {
        foreach (array_diff(array_keys($value), array_keys($subs)) as $key) {
            $this->errors[] = [
                'field' => "{$where}.{$key}",
                'message' => 'Unknown field here. Fields: '.implode(', ', array_keys($subs)),
            ];
        }
    }

    /**
     * ACF block data uses the post-meta layout: repeater rows flatten to name_{i}_{sub},
     * groups to name_{sub}, and every value is paired with _name => field_key.
     *
     * @param  array<mixed>  $data
     * @param  array<mixed>  $field
     * @param  mixed  $value
     */
    private function flatten_into(array &$data, array $field, string $prefix, $value, string $path): void
    {
        switch ($field['type']) {
            case 'repeater':
                // Matches the editor (ACF 6.8.10): rows first, then the row count as an integer.
                $rows = is_array($value) ? array_values($value) : [];
                foreach ($rows as $i => $row) {
                    foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
                        $sub = Value::expect_array($sub);
                        $name = Value::key($sub['name']);
                        if (array_key_exists($name, (array) $row)) {
                            $this->flatten_into($data, $sub, "{$prefix}_{$i}_{$name}", Value::expect_array($row)[$name], "{$path}[{$i}].{$name}");
                        }
                    }
                }

                $data[$prefix] = count($rows);
                $data['_'.$prefix] = $field['key'];

                return;

            case 'group':
                $data[$prefix] = '';
                $data['_'.$prefix] = $field['key'];
                foreach (Value::each($field['sub_fields'] ?? []) as $sub) {
                    $sub = Value::expect_array($sub);
                    $name = Value::key($sub['name']);
                    if (is_array($value) && array_key_exists($name, $value)) {
                        $this->flatten_into($data, $sub, "{$prefix}_{$name}", $value[$name], "{$path}.{$name}");
                    }
                }

                return;

            case 'taxonomy':
                $multi = in_array($field['field_type'] ?? 'select', ['multi_select', 'checkbox'], true);
                $ids = [];
                foreach ($multi ? (array) $value : [$value] as $ref) {
                    $r = $this->resolver->term(Value::expect_string($field['taxonomy']), $ref);
                    if (is_wp_error($r)) {
                        $this->errors[] = [
                            'field' => $path,
                            'message' => $r->get_error_message(),
                            'candidates' => $r->get_error_data(),
                        ];

                        return;
                    }

                    $ids[] = (string) $r;
                }

                // A single field loops over one value, so the list always holds its id and the default is never read.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $value = $multi ? $ids : ($ids[0] ?? '');
                break;

            case 'post_object':
            case 'relationship':
                $multi = $field['type'] === 'relationship' || ! empty($field['multiple']);
                $ids = [];
                foreach ($multi ? (array) $value : [$value] as $ref) {
                    $r = $this->resolver->post(Value::strings((array) ($field['post_type'] ?? [])), $ref);
                    if (is_wp_error($r)) {
                        $this->errors[] = [
                            'field' => $path,
                            'message' => $r->get_error_message(),
                            'candidates' => $r->get_error_data(),
                        ];

                        return;
                    }

                    $ids[] = (string) $r;
                }

                // A single field loops over one value, so the list always holds its id and the default is never read.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $value = $multi ? $ids : ($ids[0] ?? '');
                break;

            case 'image':
            case 'file':
                $r = $this->resolver->attachment($value);
                if (is_wp_error($r)) {
                    $this->errors[] = [
                        'field' => $path,
                        'message' => $r->get_error_message(),
                    ];

                    return;
                }

                $value = (string) $r;
                break;

            case 'gallery':
                $ids = [];
                foreach ((array) $value as $ref) {
                    $r = $this->resolver->attachment($ref);
                    if (is_wp_error($r)) {
                        $this->errors[] = [
                            'field' => $path,
                            'message' => $r->get_error_message(),
                        ];

                        return;
                    }

                    $ids[] = (string) $r;
                }

                $value = $ids;
                break;

            case 'true_false':
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
                break;

            case 'link':
                if (is_string($value)) {
                    $value = ['url' => $value];
                }

                $value = Value::lookup($value);
                $value = [
                    'title' => Value::str($value['title'] ?? ''),
                    'url' => esc_url_raw(Value::str($value['url'] ?? '')),
                    'target' => Value::str($value['target'] ?? ''),
                ];
                break;

            case 'select':
            case 'radio':
            case 'button_group':
                $choices = array_map(strval(...), array_keys(Value::lookup($field['choices'] ?? null)));
                $vals = ($field['type'] === 'select' && ! empty($field['multiple'])) ? (array) $value : [$value];
                foreach ($vals as $v) {
                    if ($choices && ! in_array(Value::str($v), $choices, true)) {
                        $this->errors[] = [
                            'field' => $path,
                            'message' => '"'.Value::str($v).'" is not a valid choice. Choices: '.implode(', ', $choices),
                        ];

                        return;
                    }
                }

                $value = ($field['type'] === 'select' && ! empty($field['multiple'])) ? Value::strings($vals) : Value::str($value);
                break;

            case 'wysiwyg':
                $value = wp_kses_post(Value::str($value));
                break;

            default:
                $value = is_array($value) ? $value : Value::str($value);
        }

        $data[$prefix] = $value;
        $data['_'.$prefix] = $field['key'];
    }

    /* ------------------------------------------------------------------ */
    /* Prose: a deliberately small Markdown subset */
    /* ------------------------------------------------------------------ */

    /**
     * @param  string[]|true  $allowed
     * @return list<array<mixed>>
     */
    private function prose_blocks(string $markdown, $allowed, string $path): array
    {
        $blocks = [];
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        /** @var list<string> $para */
        $para = [];
        /** @var array{ordered: bool, items: list<string>}|null $list */
        $list = null; // Open list: its ordered flag and items.
        /** @var list<string> $quote */
        $quote = [];

        $flush_para = function () use (&$para, &$blocks, $allowed, $path): void {
            if ($para && $this->block_allowed('core/paragraph', $allowed, $path)) {
                $text = self::inline(implode(' ', $para));
                $blocks[] = self::block('core/paragraph', [], "<p>{$text}</p>");
            }

            $para = [];
        };
        $flush_list = function () use (&$list, &$blocks, $allowed, $path): void {
            if ($list && $this->block_allowed('core/list', $allowed, $path)) {
                $tag = $list['ordered'] ? 'ol' : 'ul';
                $items = [];
                foreach ($list['items'] as $item) {
                    $items[] = self::block('core/list-item', [], '<li>'.self::inline($item).'</li>');
                }

                // The empty content is replaced two lines down, so its value and the filler's start index are not observable.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $b = self::block('core/list', $list['ordered'] ? ['ordered' => true] : [], '');
                $b['innerBlocks'] = $items;
                // array_merge() renumbers the keys, so the start index of the filler does not matter.
                // @pest-mutate-ignore: DecrementInteger, IncrementInteger
                $b['innerContent'] = array_merge(["<{$tag}>"], array_fill(0, count($items), null), ["</{$tag}>"]);
                $b['innerHTML'] = "<{$tag}></{$tag}>";
                $blocks[] = $b;
            }

            $list = null;
        };
        $flush_quote = function () use (&$quote, &$blocks, $allowed, $path): void {
            if ($quote && $this->block_allowed('core/quote', $allowed, $path)) {
                $p = self::block('core/paragraph', [], '<p>'.self::inline(implode(' ', $quote)).'</p>');
                // The empty content is replaced two lines down, so its value is not observable.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $b = self::block('core/quote', [], '');
                $b['innerBlocks'] = [$p];
                $b['innerContent'] = ['<blockquote class="wp-block-quote">', null, '</blockquote>'];
                $b['innerHTML'] = '<blockquote class="wp-block-quote"></blockquote>';
                $blocks[] = $b;
            }

            $quote = [];
        };

        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '') {
                $flush_para();
                $flush_list();
                $flush_quote();

                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+)$/', $trim, $m)) {
                $flush_para();
                $flush_list();
                $flush_quote();
                $level = max(2, strlen($m[1])); // h1 is the page title; never emit one in content.
                if ($this->block_allowed('core/heading', $allowed, $path)) {
                    $blocks[] = self::block('core/heading', ['level' => $level], "<h{$level} class=\"wp-block-heading\">".self::inline($m[2])."</h{$level}>");
                }

                continue;
            }

            if (preg_match('/^([-*+]|\d+[.)])\s+(.+)$/', $trim, $m)) {
                $flush_para();
                $flush_quote();
                // Both forms start with the same character, so the whole match reads like group one; and the flag is only compared and tested for truth, so an int does the work of a bool.
                // @pest-mutate-ignore: RemoveBooleanCast, DecrementInteger
                $ordered = (bool) preg_match('/^\d/', $m[1]);
                if (! $list || $list['ordered'] !== $ordered) {
                    $flush_list();
                    $list = [
                        'ordered' => $ordered,
                        'items' => [$m[2]],
                    ];
                } else {
                    $list['items'][] = $m[2];
                }

                continue;
            }

            if (preg_match('/^>\s?(.*)$/', $trim, $m)) {
                $flush_para();
                $flush_list();
                $quote[] = $m[1];

                continue;
            }

            $flush_list();
            $flush_quote();
            $para[] = $trim;
        }

        $flush_para();
        $flush_list();
        $flush_quote();

        return $blocks;
    }

    /** Inline Markdown: escape, then links, bold, italic, code. */
    public static function inline(string $text): string
    {
        // Applied in this order, each to the result of the one before.
        $html = preg_replace(
            [
                '/\[([^\]]+)\]\(([^)\s]+)\)/',
                '/\*\*(.+?)\*\*/',
                '/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/',
                '/`([^`]+)`/',
            ],
            ['<a href="$2">$1</a>', '<strong>$1</strong>', '<em>$1</em>', '<code>$1</code>'],
            esc_html($text)
        );
        if ($html === null) {
            throw new \RuntimeException('Inline Markdown could not be converted: '.preg_last_error_msg()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- PHP's own error text, not output.
        }

        return $html;
    }

    /**
     * @param  array<mixed>  $attrs
     * @return array<mixed>
     */
    public static function block(string $name, array $attrs, string $html): array
    {
        return [
            'blockName' => $name,
            'attrs' => $attrs,
            'innerBlocks' => [],
            'innerHTML' => $html,
            'innerContent' => $html === '' ? [] : [$html],
        ];
    }
}
