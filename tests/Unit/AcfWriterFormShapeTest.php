<?php

/**
 * The Acf_Writer logic that makes a re-save store values unchanged: form_shape() and
 * form_shape_subs() (values shaped like the admin form posts them) and visible_in_form()
 * plus check_required() (fields hidden by their own or their tab's conditions).
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use ReflectionClass;
use ReflectionMethod;
use UAMSWP\MCP\Services\Acf_Writer;
use UamswpMcp\Tests\Support\UnitTestCase;

final class AcfWriterFormShapeTest extends UnitTestCase
{
    /**
     * @var Acf_Writer
     */
    private $writer;

    /**
     * Field lists acf_get_fields() returns, by parent, so Acf_Schema::enclosing_tab() can see tab order.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private $fieldGroups = [];

    /**
     * Keys acf_get_field() reports as missing; every other key exists.
     *
     * @var array<int, string>
     */
    private $missingFields = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('acf_get_fields')->alias(function ($parent) {
            return $this->fieldGroups[$parent] ?? [];
        });
        Functions\when('acf_get_field')->alias(function ($key) {
            return in_array($key, $this->missingFields, true) ? false : ['key' => $key];
        });
        Functions\when('wp_strip_all_tags')->alias(static function ($text) {
            return trim(strip_tags((string) $text));
        });

        $this->writer = (new ReflectionClass(Acf_Writer::class))->newInstanceWithoutConstructor();
    }

    /**
     * @param  string  $method
     * @param  array<int, mixed>  $args
     * @return mixed
     */
    private function call(string $method, array $args)
    {
        $m = new ReflectionMethod(Acf_Writer::class, $method);
        $m->setAccessible(true);

        return $m->invokeArgs($this->writer, $args);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  mixed  $value
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $byKey
     * @return mixed
     */
    private function shape(array $field, $value, array $context = [], array $byKey = [])
    {
        return $this->call('form_shape', [$field, $value, $context, $byKey]);
    }

    /**
     * @param  string  $target
     * @param  string  $value
     * @return array<int, array<int, array<string, string>>>
     */
    private static function when(string $target, string $value): array
    {
        return [[['field' => $target, 'operator' => '==', 'value' => $value]]];
    }

    /* form_shape ------------------------------------------------------- */

    /**
     * @return void
     */
    public function test_empty_taxonomy_is_posted_as_empty_string(): void
    {
        $this->assertSame('', $this->shape(['type' => 'taxonomy'], []));
    }

    /**
     * @return void
     */
    public function test_empty_array_stays_for_other_reference_types(): void
    {
        $this->assertSame([], $this->shape(['type' => 'relationship'], []));
    }

    /**
     * @return void
     */
    public function test_reference_ids_become_strings(): void
    {
        $this->assertSame('12', $this->shape(['type' => 'post_object'], 12));
        $this->assertSame(['12', '13'], $this->shape(['type' => 'relationship'], [12, 13]));
        $this->assertSame(['5'], $this->shape(['type' => 'taxonomy'], [5]));
        $this->assertSame('7', $this->shape(['type' => 'image'], 7));
    }

    /**
     * @return void
     */
    public function test_reference_values_that_are_not_ids_are_left_alone(): void
    {
        $this->assertSame('', $this->shape(['type' => 'image'], ''));
        $this->assertNull($this->shape(['type' => 'user'], null));
        $this->assertSame([['x']], $this->shape(['type' => 'gallery'], [['x']]));
    }

    /**
     * @return void
     */
    public function test_other_types_pass_through(): void
    {
        $this->assertSame(12, $this->shape(['type' => 'number'], 12));
        $this->assertSame([], $this->shape(['type' => 'checkbox'], []));
        $this->assertFalse($this->shape(['type' => 'true_false'], false));
    }

    /**
     * @return void
     */
    public function test_repeater_rows_shape_ids_drop_hidden_subs_and_keep_unknown_keys(): void
    {
        $field = [
            'type' => 'repeater',
            'sub_fields' => [
                ['key' => 'field_kind', 'type' => 'select'],
                ['key' => 'field_page', 'type' => 'post_object', 'conditional_logic' => self::when('field_kind', 'page')],
                ['key' => 'field_url', 'type' => 'url', 'conditional_logic' => self::when('field_kind', 'url')],
            ],
        ];
        $rows = [
            ['field_kind' => 'page', 'field_page' => 42, 'field_url' => 'https://old.example', 'field_legacy' => 'keep'],
            ['field_kind' => 'url', 'field_page' => 42, 'field_url' => 'https://new.example'],
        ];
        $this->assertSame(
            [
                ['field_kind' => 'page', 'field_page' => '42', 'field_legacy' => 'keep'],
                ['field_kind' => 'url', 'field_url' => 'https://new.example'],
            ],
            $this->shape($field, $rows)
        );
    }

    /**
     * @return void
     */
    public function test_a_known_sub_field_after_an_unknown_key_is_kept(): void
    {
        $field = ['type' => 'repeater', 'sub_fields' => [['key' => 'field_kind', 'type' => 'select']]];

        $this->assertSame([['field_legacy' => 'keep', 'field_kind' => 'page']], $this->shape($field, [['field_legacy' => 'keep', 'field_kind' => 'page']]));
    }

    /**
     * @return void
     */
    public function test_a_sub_condition_uses_a_sibling_sub_fields_default(): void
    {
        $field = [
            'type' => 'repeater',
            'sub_fields' => [
                ['key' => 'field_kind', 'type' => 'select', 'default_value' => 'page'],
                ['key' => 'field_page', 'type' => 'post_object', 'conditional_logic' => self::when('field_kind', 'page')],
            ],
        ];

        $this->assertSame([['field_page' => '42']], $this->shape($field, [['field_page' => 42]]));
    }

    /**
     * @return void
     */
    public function test_group_sub_condition_can_read_a_top_level_value(): void
    {
        $field = [
            'type' => 'group',
            'sub_fields' => [
                ['key' => 'field_note', 'type' => 'text', 'conditional_logic' => self::when('field_show', '1')],
            ],
        ];
        $value = ['field_note' => 'hello'];
        $this->assertSame($value, $this->shape($field, $value, ['field_show' => '1']));
        $this->assertSame([], $this->shape($field, $value, ['field_show' => '0']));
    }

    /**
     * @return void
     */
    public function test_non_array_repeater_value_passes_through(): void
    {
        $this->assertSame('', $this->shape(['type' => 'repeater', 'sub_fields' => []], ''));
    }

    /* to_key_value: checkbox ------------------------------------------- */

    /**
     * @param  array<string, mixed>  $field
     * @param  mixed  $value
     * @return mixed
     */
    private function convert(array $field, $value)
    {
        $errors = [];

        return $this->call('to_key_value', [$field, $value, &$errors, 'x']);
    }

    /**
     * @return void
     */
    public function test_empty_checkbox_is_stored_like_the_form(): void
    {
        $f = ['key' => 'field_c', 'name' => 'c', 'type' => 'checkbox'];
        $this->assertSame('', $this->convert($f, ''));
        $this->assertSame('', $this->convert($f, []));
        $this->assertSame('', $this->convert($f, ['']));
        $this->assertSame(['a', 'b'], $this->convert($f, ['a', '', 'b']));
        $this->assertSame(['a'], $this->convert($f, 'a'));
        $this->assertSame(['1', '2'], $this->convert($f, [1, 2]), 'numbers posted as text');
    }

    /**
     * @return void
     */
    public function test_checkbox_choice_that_is_an_array_is_stored_as_the_word_array_with_a_user_level_warning(): void
    {
        $f = ['key' => 'field_c', 'name' => 'c', 'type' => 'checkbox'];
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });

        try {
            $stored = $this->convert($f, ['a', ['b']]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['a', 'Array'], $stored);
        $this->assertSame([[E_USER_WARNING, 'Array to string conversion']], $warnings);
    }

    /**
     * @return void
     */
    public function test_checkbox_choice_that_is_an_object_is_refused_by_type(): void
    {
        $f = ['key' => 'field_c', 'name' => 'c', 'type' => 'checkbox'];

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Value of type stdClass could not be converted to string');

        $this->convert($f, ['a', new \stdClass]);
    }

    /**
     * @return void
     */
    public function test_rule_value_that_is_an_array_reads_as_the_word_array_with_a_user_level_warning(): void
    {
        $field = ['key' => 'field_x', 'type' => 'text', 'conditional_logic' => [[['field' => 'field_q', 'operator' => '==', 'value' => ['1']]]]];
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });

        try {
            $met = Acf_Writer::conditions_met($field, ['field_q' => 'Array'], []);
        } finally {
            restore_error_handler();
        }

        $this->assertTrue($met);
        $this->assertSame([[E_USER_WARNING, 'Array to string conversion']], $warnings);
    }

    /* conditions_met: rules on fields that do not exist ------------------ */

    /**
     * @return void
     */
    public function test_rule_on_missing_field_is_ignored_like_the_form(): void
    {
        $this->missingFields = ['field_gone'];
        $only = ['key' => 'field_x', 'type' => 'text', 'conditional_logic' => self::when('field_gone', 'false')];
        $this->assertTrue(Acf_Writer::conditions_met($only, [], []));
        // Other rules in the same group still apply.
        $both = ['key' => 'field_x', 'type' => 'text', 'conditional_logic' => [[['field' => 'field_gone', 'operator' => '==', 'value' => 'false'], ['field' => 'field_q', 'operator' => '==', 'value' => '1']]]];
        $this->assertTrue(Acf_Writer::conditions_met($both, ['field_q' => '1'], []));
        $this->assertFalse(Acf_Writer::conditions_met($both, ['field_q' => '0'], []));
        // A rule on a sibling the writer was given applies even when ACF cannot look it up.
        $this->missingFields = ['field_q'];
        $sibling = ['key' => 'field_x', 'type' => 'text', 'conditional_logic' => self::when('field_q', '1')];
        $this->assertFalse(Acf_Writer::conditions_met($sibling, ['field_q' => '0'], ['field_q' => ['key' => 'field_q']]));
    }

    /**
     * @return void
     */
    public function test_rule_on_existing_field_without_value_still_hides(): void
    {
        // A rule on a field that exists but has no value (a tab, as the site uses to hide fields) keeps the field hidden.
        $f = ['key' => 'field_x', 'type' => 'text', 'conditional_logic' => self::when('field_some_tab', 'false')];
        $this->assertFalse(Acf_Writer::conditions_met($f, [], []));
    }

    /* visible_in_form and check_required ------------------------------- */

    /**
     * Registers a field group with a conditional tab, a field under it, an endpoint tab and a field after it.
     *
     * @param  string  $parent
     * @return array<string, array<string, mixed>>
     */
    private function group(string $parent): array
    {
        $fields = [
            ['key' => 'field_mode', 'name' => 'mode', 'type' => 'select', 'parent' => $parent],
            ['key' => 'field_tab_a', 'name' => '', 'type' => 'tab', 'parent' => $parent, 'conditional_logic' => self::when('field_mode', 'a')],
            ['key' => 'field_in_a', 'name' => 'in_a', 'type' => 'text', 'required' => 1, 'parent' => $parent],
            ['key' => 'field_end', 'name' => '', 'type' => 'tab', 'parent' => $parent, 'endpoint' => 1],
            ['key' => 'field_after', 'name' => 'after', 'type' => 'text', 'required' => 1, 'parent' => $parent],
        ];
        $this->fieldGroups[$parent] = $fields;
        $byName = [];
        foreach ($fields as $f) {
            if ($f['type'] !== 'tab') {
                $byName[$f['name']] = $f;
            }
        }

        return $byName;
    }

    /**
     * @param  array<string, array<string, mixed>>  $defs
     * @return array<string, array<string, mixed>>
     */
    private static function byKey(array $defs): array
    {
        return array_column($defs, null, 'key');
    }

    /**
     * @return void
     */
    public function test_field_under_a_hidden_tab_is_not_visible(): void
    {
        $defs = $this->group('group_visible_1');
        $this->assertFalse(Acf_Writer::visible_in_form($defs['in_a'], ['field_mode' => 'b'], self::byKey($defs)));
        $this->assertTrue(Acf_Writer::visible_in_form($defs['in_a'], ['field_mode' => 'a'], self::byKey($defs)));
    }

    /**
     * @return void
     */
    public function test_endpoint_tab_ends_the_hidden_tab(): void
    {
        $defs = $this->group('group_visible_2');
        $this->assertTrue(Acf_Writer::visible_in_form($defs['after'], ['field_mode' => 'b'], self::byKey($defs)));
    }

    /**
     * @return void
     */
    public function test_field_without_parent_uses_only_its_own_logic(): void
    {
        $f = ['key' => 'field_solo', 'type' => 'text', 'conditional_logic' => self::when('field_q', '1')];
        $this->assertTrue(Acf_Writer::visible_in_form($f, ['field_q' => '1'], []));
        $this->assertFalse(Acf_Writer::visible_in_form($f, ['field_q' => '0'], []));
    }

    /**
     * @return void
     */
    public function test_required_field_under_hidden_tab_is_not_reported(): void
    {
        $defs = $this->group('group_required_1');
        $errors = [];
        $this->call('check_required', [$defs, ['field_mode' => 'b', 'field_after' => 'x'], &$errors]);
        $this->assertSame([], $errors);
    }

    /**
     * @return void
     */
    public function test_required_field_under_shown_tab_is_reported_when_empty(): void
    {
        $defs = $this->group('group_required_2');
        $errors = [];
        $this->call('check_required', [$defs, ['field_mode' => 'a', 'field_in_a' => '', 'field_after' => 'x'], &$errors]);
        $this->assertSame([['field' => 'in_a', 'message' => 'Required.']], $errors);
    }

    /**
     * @return void
     */
    public function test_a_hidden_required_field_does_not_end_the_check(): void
    {
        $defs = $this->group('group_required_4');
        $errors = [];
        $this->call('check_required', [$defs, ['field_mode' => 'b'], &$errors]);
        $this->assertSame([['field' => 'after', 'message' => 'Required.']], $errors);
    }

    /**
     * @return void
     */
    public function test_a_tab_shown_by_a_default_value_makes_its_fields_required(): void
    {
        $defs = $this->group('group_required_5');
        $defs['mode']['default_value'] = 'a';
        $errors = [];
        $this->call('check_required', [$defs, ['field_after' => 'x'], &$errors]);
        $this->assertSame([['field' => 'in_a', 'message' => 'Required.']], $errors);
    }

    /**
     * @return void
     */
    public function test_skip_list_suppresses_required(): void
    {
        $defs = $this->group('group_required_3');
        $errors = [];
        $this->call('check_required', [$defs, ['field_mode' => 'b'], &$errors, ['after']]);
        $this->assertSame([], $errors);
    }
}
