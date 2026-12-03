<?php

/**
 * Acf_Writer::conditions_met() and is_empty_value(): ACF conditional logic as the admin form evaluates it.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Writer;
use UamswpMcp\Tests\Support\UnitTestCase;

final class AcfWriterConditionsTest extends UnitTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // ACF's acf_get_field(): every key exists, so a rule on a field outside the targets still applies.
        Functions\when('acf_get_field')->alias(static function ($key) {
            return ['key' => $key];
        });
    }

    /**
     * Rule targets as siblings, so the writer evaluates them (a rule on an unknown field is dropped, as in ACF's form).
     *
     * @param  string  ...$keys
     * @return array<string, array<string, string>>
     */
    private static function targets(string ...$keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = ['key' => $k, 'type' => 'text'];
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $logic
     * @return array<string, mixed>
     */
    private function field(array $logic): array
    {
        return ['key' => 'field_x', 'name' => 'x', 'type' => 'text', 'required' => 1, 'conditional_logic' => $logic];
    }

    /**
     * @return void
     */
    public function test_no_logic_is_always_met(): void
    {
        $this->assertTrue(Acf_Writer::conditions_met(['key' => 'f', 'name' => 'f', 'type' => 'text'], [], []));
    }

    /**
     * @return void
     */
    public function test_equals_rule(): void
    {
        $f = $this->field([[['field' => 'field_q', 'operator' => '==', 'value' => '1']]]);
        $this->assertTrue(Acf_Writer::conditions_met($f, ['field_q' => '1'], self::targets('field_q')));
        $this->assertFalse(Acf_Writer::conditions_met($f, ['field_q' => '0'], self::targets('field_q')));
    }

    /**
     * @return void
     */
    public function test_or_groups_and_and_rules(): void
    {
        $f = $this->field(
            [
                [['field' => 'field_a', 'operator' => '==', 'value' => '1'], ['field' => 'field_b', 'operator' => '!=empty']],
                [['field' => 'field_c', 'operator' => '==', 'value' => 'custom']],
            ]
        );
        $t = self::targets('field_a', 'field_b', 'field_c');
        $this->assertTrue(Acf_Writer::conditions_met($f, ['field_a' => '1', 'field_b' => 'x'], $t));
        $this->assertFalse(Acf_Writer::conditions_met($f, ['field_a' => '1', 'field_b' => ''], $t));
        $this->assertTrue(Acf_Writer::conditions_met($f, ['field_c' => 'custom'], $t));
    }

    /**
     * Rules registered in PHP may hold numbers, and choice values may come back as numbers.
     *
     * @return void
     */
    public function test_numbers_and_text_compare_alike(): void
    {
        $t = self::targets('field_q');
        $this->assertTrue(Acf_Writer::conditions_met($this->field([[['field' => 'field_q', 'operator' => '==', 'value' => 1]]]), ['field_q' => '1'], $t));
        $this->assertTrue(Acf_Writer::conditions_met($this->field([[['field' => 'field_q', 'operator' => '==', 'value' => '2']]]), ['field_q' => [1, 2]], $t));
        $this->assertFalse(Acf_Writer::conditions_met($this->field([[['field' => 'field_q', 'operator' => '!=', 'value' => '2']]]), ['field_q' => [1, 2]], $t));
        $this->assertTrue(Acf_Writer::conditions_met($this->field([[['field' => 'field_q', 'operator' => '!=', 'value' => '3']]]), ['field_q' => [1, 2]], $t));
    }

    /**
     * @return void
     */
    public function test_a_rule_without_a_value_compares_with_blank(): void
    {
        $f = $this->field([[['field' => 'field_q', 'operator' => '==']]]);
        $this->assertTrue(Acf_Writer::conditions_met($f, ['field_q' => ''], self::targets('field_q')));
        $this->assertFalse(Acf_Writer::conditions_met($f, ['field_q' => 'x'], self::targets('field_q')));
    }

    /**
     * @return void
     */
    public function test_default_value_of_target_is_used_when_omitted(): void
    {
        $f = $this->field([[['field' => 'field_q', 'operator' => '==', 'value' => '1']]]);
        $byKey = ['field_q' => ['key' => 'field_q', 'default_value' => '1']];
        $this->assertTrue(Acf_Writer::conditions_met($f, [], $byKey));
    }

    /**
     * @return void
     */
    public function test_is_empty_value(): void
    {
        $this->assertTrue(Acf_Writer::is_empty_value(''));
        $this->assertTrue(Acf_Writer::is_empty_value([]));
        $this->assertTrue(Acf_Writer::is_empty_value(['url' => '', 'title' => '', 'target' => '']));
        $this->assertFalse(Acf_Writer::is_empty_value('0'));
        $this->assertFalse(Acf_Writer::is_empty_value(['12']));
        $this->assertTrue(Acf_Writer::is_empty_value(null));
        $this->assertTrue(Acf_Writer::is_empty_value(false));
        $this->assertFalse(Acf_Writer::is_empty_value(['url' => '', 'title' => 'Read']), 'a link with a title but no URL is not empty');
        $this->assertFalse(Acf_Writer::is_empty_value(['url' => '', 'parts' => ['x']]), 'nor one with a filled list');
        $this->assertTrue(Acf_Writer::is_empty_value(['url' => '', 'parts' => []]));
        $this->assertTrue(Acf_Writer::is_empty_value(['address' => '', 'lat' => '', 'lng' => '']), 'a map with no address');
        $this->assertFalse(Acf_Writer::is_empty_value(['address' => '', 'lat' => 34.7]), 'a map with a point but no address');
        $this->assertFalse(Acf_Writer::is_empty_value(['address' => '', 'parts' => ['x']]));
        $this->assertTrue(Acf_Writer::is_empty_value(['address' => '', 'parts' => []]));
        $this->assertFalse(Acf_Writer::is_empty_value(['address' => 'Little Rock']));
        $this->assertTrue(Acf_Writer::is_empty_value(['url' => null, 'title' => null]), 'a link stored with nulls');
        $this->assertTrue(Acf_Writer::is_empty_value(['address' => null, 'lat' => null]), 'a map stored with nulls');
    }
}
