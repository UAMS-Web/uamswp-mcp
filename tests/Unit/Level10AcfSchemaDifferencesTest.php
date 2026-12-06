<?php

/**
 * Runtime differences the level 10 change to the ACF schema introduced (#61), for input ACF
 * would not return: what each one now does that it did not do before.
 *
 * @see includes/services/class-acf-schema.php
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;

/**
 * Run $call, collecting the warnings it raises.
 *
 * @return array{0: mixed, 1: list<array{0: int, 1: string}>} The result and each [level, message].
 */
function level10_schema_warnings(callable $call): array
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
function level10_schema_fields(mixed $fields): void
{
    Functions\when('acf_get_field_groups')->justReturn([['key' => 'group_level10_schema']]);
    Functions\when('acf_get_fields')->justReturn($fields);
}

it('stops with a TypeError that names the type for a field definition that is a string', function (): void {
    level10_schema_fields(['abc']);

    expect(static fn () => Acf_Schema::fields_for(['post_type' => 'page']))
        ->toThrow(TypeError::class, 'Expected an array, string given');
});

it('refuses a field definition that is an ArrayAccess object, which it once read as an array', function (): void {
    level10_schema_fields([new ArrayObject(['type' => 'text', 'name' => 'a'])]);

    expect(static fn () => Acf_Schema::fields_for(['post_type' => 'page']))
        ->toThrow(Error::class, 'Cannot use object of type ArrayObject as array');
});

it('lists a deprecated field with no name as an empty string', function (): void {
    level10_schema_fields([
        ['type' => 'tab', 'label' => 'Deprecated', 'name' => ''],
        ['type' => 'text', 'name' => null],
    ]);

    expect(Acf_Schema::deprecated_names(['post_type' => 'page']))->toBe(['']);
});

it('warns at user level and finds no fields when the field group list cannot be walked', function (): void {
    Functions\when('acf_get_field_groups')->justReturn('not a list');

    expect(level10_schema_warnings(static fn () => Acf_Schema::fields_for(['post_type' => 'page'])))
        ->toBe([[], [[E_USER_WARNING, 'foreach() argument must be of type array|object, string given']]]);
});
