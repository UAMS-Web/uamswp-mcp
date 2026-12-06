<?php

/**
 * A sub-field definition that is not an array. ACF never returns one. Code that read one used to
 * carry on after "array offset on null" warnings; it now stops with a TypeError.
 *
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Content_Reader;

/**
 * Call a private method on an instance whose constructor has not run.
 *
 * @param  class-string  $service
 * @param  array<int, mixed>  $args  By-reference parameters must be passed as references.
 */
function malformed_read_test_call(string $service, string $method, array $args): mixed
{
    $class = new ReflectionClass($service);
    $reflected = $class->getMethod($method);

    return $reflected->invokeArgs($reflected->isStatic() ? null : $class->newInstanceWithoutConstructor(), $args);
}

it('stops with a TypeError', function (string $service, string $method, Closure $args): void {
    expect(static fn () => malformed_read_test_call($service, $method, $args()))
        ->toThrow(TypeError::class, 'Expected an array, null given');
})->with([
    'reading a group' => [Content_Reader::class, 'format_value', static fn (): array => [['type' => 'group', 'sub_fields' => [null]], [], false]],
    'reading a repeater' => [Content_Reader::class, 'format_value', static fn (): array => [['type' => 'repeater', 'sub_fields' => [null]], [[]], false]],
    'checking a block repeater' => [Block_Compiler::class, 'check_fields', static fn (): array => [['r' => ['key' => 'field_r', 'name' => 'r', 'type' => 'repeater', 'sub_fields' => [null]]], ['r' => [[]]], 'path']],
    'flattening a block repeater' => [Block_Compiler::class, 'flatten_into', static function (): array {
        $data = [];

        return [&$data, ['type' => 'repeater', 'key' => 'field_r', 'sub_fields' => [null]], 'r', [[]], 'path'];
    }],
    'flattening a block group' => [Block_Compiler::class, 'flatten_into', static function (): array {
        $data = [];

        return [&$data, ['type' => 'group', 'key' => 'field_g', 'sub_fields' => [null]], 'g', [], 'path'];
    }],
]);
