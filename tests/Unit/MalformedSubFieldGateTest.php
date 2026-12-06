<?php

/**
 * A sub-field definition that is not an array. ACF never returns one. Code that read one used to
 * carry on after "array offset on null" warnings; it now stops with a TypeError.
 *
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use UAMSWP\MCP\Services\Provider_Gate;

/**
 * Call a private method on an instance whose constructor has not run.
 *
 * @param  class-string  $service
 * @param  array<int, mixed>  $args  By-reference parameters must be passed as references.
 */
function malformed_gate_test_call(string $service, string $method, array $args): mixed
{
    $class = new ReflectionClass($service);
    $reflected = $class->getMethod($method);

    return $reflected->invokeArgs($reflected->isStatic() ? null : $class->newInstanceWithoutConstructor(), $args);
}

it('stops with a TypeError', function (string $service, string $method, Closure $args): void {
    expect(static fn () => malformed_gate_test_call($service, $method, $args()))
        ->toThrow(TypeError::class, 'Expected an array, null given');
})->with([
    'copying a group for the gate' => [Provider_Gate::class, 'raw_to_names', static fn (): array => [['type' => 'group', 'sub_fields' => [null]], []]],
    'copying a repeater for the gate' => [Provider_Gate::class, 'raw_to_names', static fn (): array => [['type' => 'repeater', 'sub_fields' => [null]], [[]]]],
    'checking visibility for the gate' => [Provider_Gate::class, 'sub_visible', static fn (): array => [[], [], [null]]],
]);
