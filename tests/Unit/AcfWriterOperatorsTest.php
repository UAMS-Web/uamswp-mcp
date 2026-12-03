<?php

/**
 * Acf_Writer::conditions_met(): every ACF conditional-logic operator, one rule at a time.
 *
 * Pinned before #29 turned the operator switch into a match, including
 * the unknown operator, which the form treats as met.
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Writer;

/**
 * Whether a field shown by one rule on field_q is shown for the given value of field_q.
 */
function uamswp_mcp_tests_rule_met(string $operator, string $value, mixed $have): bool
{
    Functions\when('acf_get_field')->alias(static fn ($key): array => ['key' => $key]);

    $field = [
        'key' => 'field_x',
        'name' => 'x',
        'type' => 'text',
        'conditional_logic' => [[['field' => 'field_q', 'operator' => $operator, 'value' => $value]]],
    ];

    return Acf_Writer::conditions_met($field, ['field_q' => $have], ['field_q' => ['key' => 'field_q', 'type' => 'text']]);
}

it('applies each operator to a scalar value', function (string $operator, string $value, mixed $have, bool $met): void {
    expect(uamswp_mcp_tests_rule_met($operator, $value, $have))->toBe($met);
})->with([
    '== match' => ['==', 'a', 'a', true],
    '== miss' => ['==', 'a', 'b', false],
    '== compares as strings' => ['==', '1', 1, true],
    '!= match' => ['!=', 'a', 'b', true],
    '!= miss' => ['!=', 'a', 'a', false],
    '==empty on empty' => ['==empty', '', '', true],
    '==empty on value' => ['==empty', '', 'x', false],
    '!=empty on value' => ['!=empty', '', 'x', true],
    '!=empty on empty' => ['!=empty', '', '', false],
    '==contains match' => ['==contains', 'ell', 'hello', true],
    '==contains miss' => ['==contains', 'xyz', 'hello', false],
    '==pattern match' => ['==pattern', '^h.l', 'hello', true],
    '==pattern miss' => ['==pattern', '^x', 'hello', false],
    '==pattern escapes a slash' => ['==pattern', 'a/b', 'a/b', true],
    'unknown operator is met' => ['>', '5', '1', true],
]);

it('applies each operator to a multiple-choice value', function (string $operator, string $value, array $have, bool $met): void {
    expect(uamswp_mcp_tests_rule_met($operator, $value, $have))->toBe($met);
})->with([
    '== in list' => ['==', '2', ['1', 2], true],
    '== not in list' => ['==', '3', ['1', '2'], false],
    '!= not in list' => ['!=', '3', ['1', '2'], true],
    '!= in list' => ['!=', '2', ['1', '2'], false],
    '==contains never matches a list' => ['==contains', '1', ['1'], false],
    '==pattern never matches a list' => ['==pattern', '1', ['1'], false],
]);
