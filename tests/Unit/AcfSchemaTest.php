<?php

/**
 * Acf_Schema: the JSON Schema the AI client reads for each field (get-schema),
 * the field lists the writer works from, deprecated fields, and the image size
 * check.
 *
 * A function Brain Monkey defines lasts for the process, so the tests that
 * need acf_get_field_groups() absent come first and are skipped if it is
 * already defined. enclosing_tab() caches by field group, so each test that
 * reads tabs uses a field group of its own.
 *
 * Pest mutation (October 9, 2026, PHP 8.4): 327 of 342 mutants fail a test.
 * The 15 left remove casts or a trim() that cannot change a result:
 * - trim() around wp_strip_all_tags(), and (string) before it: WordPress's
 *   wp_strip_all_tags() trims, turns null into "" and takes any scalar;
 * - (array) before ACF's choices and sub_fields, and (string) on a field's
 *   parent: ACF supplies arrays, and a parent is only compared with "";
 * - (string) on a choice key: only a string key can be "";
 * - (int) on the stored width and height, and on the ID printed with %d:
 *   they are compared and printed as numbers either way.
 *
 * @see includes/services/class-acf-schema.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UamswpMcp\Tests\Support\UnitTestCase;

final class AcfSchemaTest extends UnitTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('wp_strip_all_tags')->alias(static fn ($text): string => trim(strip_tags((string) $text)));
    }

    /**
     * @param  string  $type
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function field(string $type, array $more = []): array
    {
        return array_merge(['key' => 'field_f', 'name' => 'f', 'label' => 'F', 'type' => $type], $more);
    }

    /**
     * ACF field groups for one location: group key => fields.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $groups
     * @return void
     */
    private static function fieldGroups(array $groups): void
    {
        Functions\when('acf_get_field_groups')->justReturn(array_map(static fn (string $key): array => ['key' => $key], array_keys($groups)));
        Functions\when('acf_get_fields')->alias(static fn ($group) => $groups[is_array($group) ? $group['key'] : $group] ?? []);
    }

    /* Without ACF (absent first) ----------------------------------------- */

    /**
     * @return void
     */
    public function test_without_acf_there_are_no_fields_and_nothing_deprecated(): void
    {
        if (function_exists('acf_get_field_groups')) {
            $this->markTestSkipped('acf_get_field_groups() was defined by an earlier test.');
        }

        $this->assertSame([], Acf_Schema::fields_for(['post_type' => 'page']));
        $this->assertSame([], Acf_Schema::deprecated_names(['post_type' => 'page']));
        $this->assertSame(['type' => 'object', 'properties' => [], 'additionalProperties' => false], Acf_Schema::json_schema(['post_type' => 'page']));
    }

    /* fields_for(), deprecated_names(), json_schema() --------------------- */

    /**
     * @return void
     */
    public function test_fields_are_read_across_groups_by_name_without_layout_fields(): void
    {
        $asked = [];
        Functions\when('acf_get_field_groups')->alias(static function (array $location) use (&$asked): array {
            $asked[] = $location;

            return [['key' => 'group_a'], ['key' => 'group_b']];
        });
        $fields = [
            'group_a' => [self::field('tab', ['key' => 'field_t', 'name' => '']), self::field('text', ['key' => 'field_a', 'name' => 'a'])],
            'group_b' => [self::field('message', ['key' => 'field_m', 'name' => '']), self::field('number', ['key' => 'field_b', 'name' => 'b']), self::field('accordion', ['key' => 'field_acc', 'name' => 'acc'])],
        ];
        Functions\when('acf_get_fields')->alias(static fn (array $group) => $fields[$group['key']]);

        $this->assertSame(['a', 'b'], array_keys(Acf_Schema::fields_for(['post_type' => 'zz'])));
        $this->assertSame('field_b', Acf_Schema::fields_for(['post_type' => 'zz'])['b']['key']);
        $this->assertSame([['post_type' => 'zz'], ['post_type' => 'zz']], $asked);
    }

    /**
     * @return void
     */
    public function test_fields_under_a_deprecated_tab_are_listed_until_the_next_tab(): void
    {
        self::fieldGroups([
            'group_a' => [
                self::field('text', ['key' => 'field_a', 'name' => 'live']),
                self::field('tab', ['key' => 'field_t1', 'name' => '', 'label' => 'Old (DEPRECATED)']),
                self::field('text', ['key' => 'field_b', 'name' => 'old_one']),
                self::field('message', ['key' => 'field_m', 'name' => 'old_note']),
                self::field('text', ['key' => 'field_c', 'name' => 'old_two']),
                self::field('tab', ['key' => 'field_t2', 'name' => '', 'label' => 'Current']),
                self::field('text', ['key' => 'field_d', 'name' => 'current']),
            ],
            'group_b' => [
                self::field('text', ['key' => 'field_e', 'name' => 'next_group']),
            ],
        ]);

        $this->assertSame(['old_one', 'old_two'], Acf_Schema::deprecated_names(['post_type' => 'zz']), 'not the message field; a new group starts outside the tab');
    }

    /**
     * @return void
     */
    public function test_the_schema_requires_required_fields_unless_conditional_and_leaves_out_excluded_ones(): void
    {
        self::fieldGroups([
            'group_a' => [
                self::field('text', ['key' => 'field_a', 'name' => 'needed', 'required' => 1]),
                self::field('text', ['key' => 'field_b', 'name' => 'sometimes', 'required' => 1, 'conditional_logic' => [[['field' => 'field_a', 'operator' => '!=empty']]]]),
                self::field('text', ['key' => 'field_c', 'name' => 'optional']),
                self::field('text', ['key' => 'field_d', 'name' => 'derived', 'required' => 1]),
                self::field('text', ['key' => 'field_e', 'name' => 'flagged', 'required' => 1, 'conditional_logic' => 1]),
            ],
        ]);

        $schema = Acf_Schema::json_schema(['post_type' => 'zz'], ['derived']);

        $this->assertSame(['needed', 'sometimes', 'optional', 'flagged'], array_keys($schema['properties']));
        $this->assertSame(['needed', 'flagged'], $schema['required'], 'logic that is not a list of rules does not make a field conditional');
        $this->assertSame('object', $schema['type']);
        $this->assertFalse($schema['additionalProperties']);
    }

    /**
     * @return void
     */
    public function test_a_schema_with_nothing_required_has_no_required_list(): void
    {
        self::fieldGroups(['group_a' => [self::field('text', ['key' => 'field_a', 'name' => 'a'])]]);

        $this->assertArrayNotHasKey('required', Acf_Schema::json_schema(['post_type' => 'zz']));
    }

    /* enclosing_tab() ---------------------------------------------------- */

    /**
     * @return void
     */
    public function test_a_field_belongs_to_the_tab_before_it_until_an_endpoint(): void
    {
        $tab = self::field('tab', ['key' => 'field_tab', 'name' => '']);
        self::fieldGroups([
            'group_tabs_1' => [
                self::field('text', ['key' => 'field_before', 'parent' => 'group_tabs_1']),
                $tab,
                self::field('text', ['key' => 'field_in', 'parent' => 'group_tabs_1']),
                self::field('tab', ['key' => 'field_end', 'name' => '', 'endpoint' => 1]),
                self::field('text', ['key' => 'field_after', 'parent' => 'group_tabs_1']),
            ],
        ]);

        $this->assertNull(Acf_Schema::enclosing_tab(['key' => 'field_before', 'parent' => 'group_tabs_1']));
        $this->assertSame($tab, Acf_Schema::enclosing_tab(['key' => 'field_in', 'parent' => 'group_tabs_1']));
        $this->assertNull(Acf_Schema::enclosing_tab(['key' => 'field_after', 'parent' => 'group_tabs_1']));
        $this->assertNull(Acf_Schema::enclosing_tab(['key' => 'field_unknown', 'parent' => 'group_tabs_1']));
    }

    /**
     * @return void
     */
    public function test_a_field_with_no_group_or_an_unreadable_group_has_no_tab(): void
    {
        $asked = [];
        Functions\when('acf_get_fields')->alias(static function ($parent) use (&$asked) {
            $asked[] = $parent;

            return $parent === 'group_tabs_3' ? null : [self::field('tab', ['key' => 'field_tab']), self::field('text', ['key' => 'field_in'])];
        });

        $this->assertNull(Acf_Schema::enclosing_tab(['key' => 'field_in']));
        $this->assertNull(Acf_Schema::enclosing_tab(['key' => 'field_in', 'parent' => '']));
        $this->assertSame([], $asked, 'no group is looked up');
        $this->assertNull(Acf_Schema::enclosing_tab(['key' => 'field_in', 'parent' => 'group_tabs_3']));
    }

    /**
     * @return void
     */
    public function test_a_group_is_read_once(): void
    {
        $reads = 0;
        Functions\when('acf_get_fields')->alias(static function () use (&$reads): array {
            $reads++;

            return [self::field('text', ['key' => 'field_x'])];
        });

        Acf_Schema::enclosing_tab(['key' => 'field_x', 'parent' => 'group_tabs_2']);
        Acf_Schema::enclosing_tab(['key' => 'field_y', 'parent' => 'group_tabs_2']);

        $this->assertSame(1, $reads);
    }

    /* field_schema(): descriptions and defaults --------------------------- */

    /**
     * @return void
     */
    public function test_the_description_joins_label_instructions_and_condition_notes(): void
    {
        $this->assertSame('Phone. Main line only.', Acf_Schema::field_schema(self::field('text', ['label' => ' <b>Phone</b> ', 'instructions' => ' <i>Main line only.</i> ']))['description']);
        $this->assertSame(
            'Phone (Conditionally required; see conditional_logic in get-schema.)',
            Acf_Schema::field_schema(self::field('text', ['label' => 'Phone', 'required' => 1, 'conditional_logic' => [[['field' => 'field_x']]]]))['description']
        );
        $this->assertSame(
            'Phone (Optional; shown only when its conditional_logic in get-schema is met.)',
            Acf_Schema::field_schema(self::field('text', ['label' => 'Phone', 'conditional_logic' => [[['field' => 'field_x']]]]))['description']
        );
        $this->assertSame('', Acf_Schema::field_schema(['type' => 'text'])['description'], 'no label');
    }

    /**
     * @return void
     */
    public function test_a_scalar_default_is_offered_and_every_fragment_names_its_acf_type(): void
    {
        $this->assertSame(['type' => 'string', 'description' => 'F', 'default' => 'x', 'x-acf-type' => 'text'], Acf_Schema::field_schema(self::field('text', ['default_value' => 'x'])));
        $this->assertSame(0, Acf_Schema::field_schema(self::field('number', ['default_value' => 0]))['default']);
        $this->assertArrayNotHasKey('default', Acf_Schema::field_schema(self::field('text', ['default_value' => ''])));
        $this->assertArrayNotHasKey('default', Acf_Schema::field_schema(self::field('checkbox', ['default_value' => ['a']])));
    }

    /* field_schema(): each type ------------------------------------------- */

    /**
     * @return void
     */
    public function test_text_like_types_are_strings_with_their_length_limit(): void
    {
        foreach (['text', 'textarea', 'wysiwyg', 'email', 'url', 'password', 'maskfield', 'color_picker'] as $type) {
            $this->assertSame('string', Acf_Schema::field_schema(self::field($type))['type'], $type);
            $this->assertArrayNotHasKey('maxLength', Acf_Schema::field_schema(self::field($type)), $type);
        }
        $this->assertSame(40, Acf_Schema::field_schema(self::field('text', ['maxlength' => '40']))['maxLength']);
    }

    /**
     * @return void
     */
    public function test_numbers_and_yes_no(): void
    {
        $this->assertSame('number', Acf_Schema::field_schema(self::field('number'))['type']);
        $this->assertSame('number', Acf_Schema::field_schema(self::field('range'))['type']);
        $this->assertSame('boolean', Acf_Schema::field_schema(self::field('true_false'))['type']);
    }

    /**
     * @return void
     */
    public function test_choices_are_listed_as_values_and_labels(): void
    {
        $choices = ['a' => '<b>Apple</b>', 2 => 'Two', '' => 'None'];

        $one = Acf_Schema::field_schema(self::field('select', ['choices' => $choices]));
        $this->assertSame(['a', '2'], $one['enum'], 'the blank choice is not offered');
        $this->assertSame('F Choices: a = Apple; 2 = Two;  = None.', $one['description']);

        foreach (['radio', 'button_group'] as $type) {
            $this->assertSame(['a', '2'], Acf_Schema::field_schema(self::field($type, ['choices' => $choices]))['enum'], $type);
        }

        $this->assertSame(['type' => 'array', 'items' => ['enum' => ['a', '2']]], array_intersect_key(Acf_Schema::field_schema(self::field('checkbox', ['choices' => $choices])), ['type' => 1, 'items' => 1]));
        $this->assertSame('array', Acf_Schema::field_schema(self::field('select', ['choices' => $choices, 'multiple' => 1]))['type']);
    }

    /**
     * @return void
     */
    public function test_choices_without_options_take_any_value_and_long_lists_are_cut(): void
    {
        $none = Acf_Schema::field_schema(self::field('select'));
        $this->assertSame(['string', 'integer'], $none['type']);
        $this->assertSame('F', $none['description']);
        $this->assertSame(['string', 'integer'], Acf_Schema::field_schema(self::field('select', ['choices' => ['' => 'None']]))['type']);
        $this->assertSame([0 => 'a'], Acf_Schema::field_schema(self::field('select', ['choices' => ['' => 'None', 'a' => 'A']]))['enum'], 'a list, so JSON shows an array');

        $many = Acf_Schema::field_schema(self::field('select', ['choices' => array_combine(range(1, 61), range(1, 61))]));
        $this->assertCount(61, $many['enum'], 'every value is allowed');
        $this->assertStringEndsWith('59 = 59; 60 = 60.', $many['description'], 'the first 60 are described');
    }

    /**
     * @return void
     */
    public function test_terms_by_name_slug_or_id(): void
    {
        $one = Acf_Schema::field_schema(self::field('taxonomy', ['taxonomy' => 'region']));
        $this->assertSame(['string', 'integer'], $one['type']);
        $this->assertSame('Term name, slug, or ID in taxonomy region F Taxonomy: region.', $one['description']);

        foreach (['multi_select', 'checkbox'] as $kind) {
            $many = Acf_Schema::field_schema(self::field('taxonomy', ['taxonomy' => 'region', 'field_type' => $kind]));
            $this->assertSame('array', $many['type'], $kind);
            $this->assertSame(['type' => ['string', 'integer'], 'description' => 'Term name, slug, or ID in taxonomy region'], $many['items'], $kind);
        }
        $this->assertSame(['string', 'integer'], Acf_Schema::field_schema(self::field('taxonomy', ['taxonomy' => 'region', 'field_type' => 'radio']))['type']);
        $this->assertSame('Term name, slug, or ID in taxonomy  F Taxonomy: .', Acf_Schema::field_schema(self::field('taxonomy'))['description'], 'no taxonomy named');
    }

    /**
     * @return void
     */
    public function test_posts_by_title_slug_or_id(): void
    {
        $one = Acf_Schema::field_schema(self::field('post_object', ['post_type' => ['provider', 'location']]));
        $this->assertSame(['string', 'integer'], $one['type']);
        $this->assertSame('Post title, slug, or ID of type provider|location F', $one['description']);
        $this->assertSame('Post title, slug, or ID of type any F', Acf_Schema::field_schema(self::field('post_object'))['description']);

        $many = Acf_Schema::field_schema(self::field('relationship', ['post_type' => 'page']));
        $this->assertSame('array', $many['type']);
        $this->assertSame(['type' => ['string', 'integer'], 'description' => 'Post title, slug, or ID of type page'], $many['items']);
        $this->assertSame('array', Acf_Schema::field_schema(self::field('post_object', ['multiple' => 1]))['type']);
    }

    /**
     * @return void
     */
    public function test_media_users_links_dates_and_maps(): void
    {
        $this->assertSame(
            ['type' => ['integer', 'string'], 'description' => 'Attachment ID, or a URL to sideload via media-from-url first. F', 'x-acf-type' => 'image'],
            Acf_Schema::field_schema(self::field('image'))
        );
        $this->assertSame(['integer', 'string'], Acf_Schema::field_schema(self::field('file'))['type']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'F', 'x-acf-type' => 'gallery'], Acf_Schema::field_schema(self::field('gallery')));
        $this->assertSame(['type' => ['integer', 'string'], 'description' => 'User ID or login F', 'x-acf-type' => 'user'], Acf_Schema::field_schema(self::field('user')));
        $this->assertSame(
            [
                'type' => 'object',
                'properties' => ['url' => ['type' => 'string'], 'title' => ['type' => 'string'], 'target' => ['type' => 'string', 'enum' => ['', '_blank']]],
                'required' => ['url'],
                'description' => 'F',
                'x-acf-type' => 'link',
            ],
            Acf_Schema::field_schema(self::field('link'))
        );
        $this->assertSame(['type' => 'string', 'description' => 'Date as Ymd (e.g. 20260926) F', 'x-acf-type' => 'date_picker'], Acf_Schema::field_schema(self::field('date_picker')));
        $this->assertSame(['type' => 'string', 'description' => 'Y-m-d H:i:s F', 'x-acf-type' => 'date_time_picker'], Acf_Schema::field_schema(self::field('date_time_picker')));
        $this->assertSame(['type' => 'string', 'description' => 'Time as H:i:s (e.g. 08:00:00) F', 'x-acf-type' => 'time_picker'], Acf_Schema::field_schema(self::field('time_picker')));
        $this->assertSame(
            ['type' => 'object', 'properties' => ['address' => ['type' => 'string'], 'lat' => ['type' => 'number'], 'lng' => ['type' => 'number']], 'description' => 'F', 'x-acf-type' => 'google_map'],
            Acf_Schema::field_schema(self::field('google_map'))
        );
    }

    /**
     * @return void
     */
    public function test_a_group_lists_its_sub_fields_and_no_others(): void
    {
        $s = Acf_Schema::field_schema(self::field('group', ['sub_fields' => [
            self::field('message', ['name' => 'note']),
            self::field('text', ['name' => 'phone', 'label' => 'Phone']),
        ]]));

        $this->assertSame('object', $s['type']);
        $this->assertFalse($s['additionalProperties']);
        $this->assertSame(['phone' => ['type' => 'string', 'description' => 'Phone', 'x-acf-type' => 'text']], $s['properties']);
        $this->assertSame([], Acf_Schema::field_schema(self::field('group'))['properties']);
    }

    /**
     * @return void
     */
    public function test_a_repeater_describes_one_row_and_its_limits(): void
    {
        $s = Acf_Schema::field_schema(self::field('repeater', [
            'min' => '1',
            'max' => '5',
            'sub_fields' => [
                self::field('tab', ['name' => 'tab']),
                self::field('text', ['name' => 'need', 'required' => 1]),
                self::field('text', ['name' => 'maybe', 'required' => 1, 'conditional_logic' => [[['field' => 'field_x']]]]),
                self::field('text', ['name' => 'extra']),
            ],
        ]));

        $this->assertSame('array', $s['type']);
        $this->assertSame(1, $s['minItems']);
        $this->assertSame(5, $s['maxItems']);
        $this->assertSame('object', $s['items']['type']);
        $this->assertFalse($s['items']['additionalProperties']);
        $this->assertSame(['need', 'maybe', 'extra'], array_keys($s['items']['properties']));
        $this->assertSame(['need'], $s['items']['required']);

        $plain = Acf_Schema::field_schema(self::field('repeater', ['sub_fields' => [self::field('text', ['name' => 'extra'])]]));
        $this->assertArrayNotHasKey('required', $plain['items']);
        $this->assertArrayNotHasKey('minItems', $plain);
        $this->assertArrayNotHasKey('maxItems', $plain);
        $this->assertSame([], Acf_Schema::field_schema(self::field('repeater'))['items']['properties']);
    }

    /**
     * @return void
     */
    public function test_flexible_content_clones_and_unknown_types(): void
    {
        $this->assertSame(
            [
                'type' => 'array',
                'description' => 'Flexible content rows; each row is {"layout": name, ...subfields}. Not supported by the writer in this version. F',
                'items' => ['type' => 'object'],
                'x-acf-type' => 'flexible_content',
            ],
            Acf_Schema::field_schema(self::field('flexible_content'))
        );

        $clone = Acf_Schema::field_schema(self::field('clone', ['sub_fields' => [self::field('text', ['name' => 'a', 'label' => 'A'])]]));
        $this->assertSame(['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => 'A', 'x-acf-type' => 'text']], 'description' => 'F', 'x-acf-type' => 'clone'], $clone);
        $this->assertSame([], Acf_Schema::field_schema(self::field('clone'))['properties']);

        $this->assertSame(['string', 'number', 'boolean', 'array', 'object', 'null'], Acf_Schema::field_schema(self::field('acfe_something'))['type']);
    }

    /* image_size_problem() ------------------------------------------------ */

    /**
     * @return void
     */
    public function test_image_sizes_are_checked_against_each_limit(): void
    {
        Functions\when('wp_get_attachment_metadata')->alias(static fn (int $id) => match ($id) {
            1, 5 => ['width' => 300, 'height' => 200],
            6 => ['width' => 300],
            7 => 'not metadata',
            default => false,
        });

        $this->assertNull(Acf_Schema::image_size_problem(['min_width' => 300, 'min_height' => 200, 'max_width' => 300, 'max_height' => 200], 5), 'exactly at every limit');
        $this->assertSame('Image 5 is 300x200; this field needs at least 301 pixels wide.', Acf_Schema::image_size_problem(['min_width' => '301'], 5));
        $this->assertSame('Image 5 is 300x200; this field needs at least 201 pixels tall.', Acf_Schema::image_size_problem(['min_height' => '201'], 5));
        $this->assertSame('Image 5 is 300x200; this field needs at least 400x300.', Acf_Schema::image_size_problem(['min_width' => 400, 'min_height' => 300], 5));
        $this->assertSame('Image 5 is 300x200; this field allows at most 299 pixels wide.', Acf_Schema::image_size_problem(['max_width' => 299], 5));
        $this->assertSame('Image 5 is 300x200; this field allows at most 199 pixels tall.', Acf_Schema::image_size_problem(['max_height' => 199], 5));
        $this->assertSame('Image 5 is 300x200; this field allows at most 250x150.', Acf_Schema::image_size_problem(['max_width' => '250', 'max_height' => '150'], '5'));
        $this->assertNull(Acf_Schema::image_size_problem([], 5), 'no limits');
        $this->assertSame('Image 1 is 300x200; this field allows at most 1 pixels wide.', Acf_Schema::image_size_problem(['max_width' => 1], 1), 'attachment 1 is checked like any other');
    }

    /**
     * @return void
     */
    public function test_values_that_are_not_measurable_images_are_left_to_other_checks(): void
    {
        $asked = [];
        Functions\when('wp_get_attachment_metadata')->alias(static function ($id) use (&$asked) {
            $asked[] = $id;

            return match ($id) {
                6 => ['width' => 300],
                7 => 'not metadata',
                8 => ['width' => 300, 'height' => 0],
                10 => ['width' => 0, 'height' => 300],
                default => false,
            };
        });
        $tiny = ['min_width' => 10000];

        $this->assertNull(Acf_Schema::image_size_problem($tiny, 'https://example.org/a.jpg'));
        $this->assertNull(Acf_Schema::image_size_problem($tiny, 0));
        $this->assertNull(Acf_Schema::image_size_problem($tiny, -3));
        $this->assertNull(Acf_Schema::image_size_problem($tiny, 6), 'no height');
        $this->assertNull(Acf_Schema::image_size_problem($tiny, 7));
        $this->assertNull(Acf_Schema::image_size_problem($tiny, 8), 'zero height');
        $this->assertNull(Acf_Schema::image_size_problem($tiny, '9'), 'no metadata');
        $this->assertNull(Acf_Schema::image_size_problem($tiny, 10), 'zero width');
        $this->assertNull(Acf_Schema::image_size_problem($tiny, '0.5'));
        $this->assertSame([6, 7, 8, 9, 10], $asked, 'only whole positive numbers are looked up, as numbers');
    }
}
