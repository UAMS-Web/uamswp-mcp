<?php

/**
 * A sub-field definition that is not an array. ACF never returns one. Code that read one used to
 * carry on after "array offset on null" warnings; it now stops with a TypeError.
 *
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use UAMSWP\MCP\Services\Acf_Writer;

/**
 * Call a private method on an instance whose constructor has not run.
 *
 * @param  class-string  $service
 * @param  array<int, mixed>  $args  By-reference parameters must be passed as references.
 */
function malformed_writer_test_call(string $service, string $method, array $args): mixed
{
    $class = new ReflectionClass($service);
    $reflected = $class->getMethod($method);

    return $reflected->invokeArgs($reflected->isStatic() ? null : $class->newInstanceWithoutConstructor(), $args);
}

it('stops with a TypeError', function (string $service, string $method, Closure $args): void {
    expect(static fn () => malformed_writer_test_call($service, $method, $args()))
        ->toThrow(TypeError::class, 'Expected an array, null given');
})->with([
    'converting written sub-fields' => [Acf_Writer::class, 'convert_sub_fields', static function (): array {
        $errors = [];

        return [[null], [], &$errors, 'path'];
    }],
    'shaping sub-fields as the form does' => [Acf_Writer::class, 'form_shape_subs', static fn (): array => [['sub_fields' => [null]], [], [], []]],
]);
