<?php

/**
 * Narrowing in the ACF services: what changes for a definition or list ACF would never return.
 *
 * @see includes/services/class-acf-schema.php
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Value;

/**
 * Run $call, collecting the warnings it raises.
 *
 * @return array{0: mixed, 1: list<array{0: int, 1: string}>} The result and each [level, message].
 */
function typed_group_a_warnings(callable $call): array
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = [$level, $message];

        return true;
    });

    try {
        return [$call(), $warnings];
    } finally {
        restore_error_handler();
    }
}

/** One ACF field group whose field list is $fields. */
function typed_group_a_fields(mixed $fields): void
{
    Functions\when('acf_get_field_groups')->justReturn([['key' => 'group_typed_a']]);
    Functions\when('acf_get_fields')->justReturn($fields);
}

it('walks what foreach walks, without a warning', function (): void {
    $object = new class
    {
        public int $shown = 1;

        protected int $hidden = 2;
    };

    expect(typed_group_a_warnings(static fn () => Value::each(['a' => 1])))->toBe([['a' => 1], []])
        ->and(typed_group_a_warnings(static fn () => Value::each($object)))->toBe([['shown' => 1], []]);
});

it('walks nothing, with a warning, for what foreach cannot walk', function (): void {
    expect(typed_group_a_warnings(static fn () => Value::each(null)))
        ->toBe([[], [[E_USER_WARNING, 'foreach() argument must be of type array|object, null given']]]);
});

it('warns and finds no fields when ACF returns no field list', function (): void {
    typed_group_a_fields(false);

    expect(typed_group_a_warnings(static fn () => Acf_Schema::fields_for(['post_type' => 'page'])))
        ->toBe([[], [[E_USER_WARNING, 'foreach() argument must be of type array|object, bool given']]]);
});

it('keeps a field definition that is not an array as an empty one', function (): void {
    typed_group_a_fields([null]);

    [$fields] = typed_group_a_warnings(static fn () => Acf_Schema::fields_for(['post_type' => 'page']));

    expect($fields)->toBe(['' => []]);
});

it('lists a deprecated field name as a string', function (): void {
    typed_group_a_fields([
        ['type' => 'tab', 'label' => 'Deprecated', 'name' => ''],
        ['type' => 'text', 'name' => 5],
    ]);

    expect(Acf_Schema::deprecated_names(['post_type' => 'page']))->toBe(['5']);
});
