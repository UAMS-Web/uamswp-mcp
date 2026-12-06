<?php

/**
 * Services\Value: how values nothing has typed are narrowed. The casts must do what PHP's own
 * casts do, and the rest must fail wherever the parameter they feed would have failed.
 *
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Value;

/**
 * Run $call, collecting the warnings it raises.
 *
 * @return array{0: mixed, 1: list<array{0: int, 1: string}>} The result and each [level, message].
 */
function value_test_warnings(callable $call): array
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

final class ValueTestStringable
{
    public function __toString(): string
    {
        return 'as text';
    }
}

describe('str', function (): void {
    it('casts scalars, null and stringable objects as (string) does', function (mixed $in, string $out): void {
        expect(value_test_warnings(static fn () => Value::str($in)))->toBe([$out, []]);
    })->with([
        'string' => ['a', 'a'],
        'zero string' => ['0', '0'],
        'int' => [7, '7'],
        'float' => [1.5, '1.5'],
        'true' => [true, '1'],
        'false' => [false, ''],
        'null' => [null, ''],
        'stringable' => [new ValueTestStringable, 'as text'],
    ]);

    it('gives "Array" for an array, with a warning', function (): void {
        expect(value_test_warnings(static fn () => Value::str(['a'])))
            ->toBe(['Array', [[E_USER_WARNING, 'Array to string conversion']]]);
    });

    it('throws for an object that has no text', function (): void {
        expect(static fn () => Value::str(new stdClass))->toThrow(Error::class, 'Value of type stdClass could not be converted to string');
    });

    it('converts every element and keeps the keys', function (): void {
        expect(Value::strings(['a' => 1, 5 => null]))->toBe(['a' => '1', 5 => '']);
    });
});

describe('int and float', function (): void {
    it('casts scalars, null and arrays as PHP does, without a warning', function (mixed $in): void {
        expect(value_test_warnings(static fn () => Value::int($in)))->toBe([(int) $in, []])
            ->and(value_test_warnings(static fn () => Value::float($in)))->toBe([(float) $in, []]);
    })->with([
        'numeric string' => ['12'],
        'leading number' => ['12abc'],
        'words' => ['abc'],
        'empty string' => [''],
        'float string' => ['1.9'],
        'int' => [-3],
        'float' => [2.7],
        'bool' => [true],
        'null' => [null],
        'empty array' => [[]],
        'filled array' => [[0]],
    ]);

    it('gives 1 for an object, with a warning', function (): void {
        expect(value_test_warnings(static fn () => Value::int(new stdClass)))
            ->toBe([1, [[E_USER_WARNING, 'Value of type stdClass could not be converted to int']]])
            ->and(value_test_warnings(static fn () => Value::float(new stdClass)))
            ->toBe([1.0, [[E_USER_WARNING, 'Value of type stdClass could not be converted to float']]]);
    });
});

describe('text and scalar', function (): void {
    it('both give a scalar as text', function (mixed $in, string $out): void {
        expect(Value::text($in))->toBe($out)
            ->and(Value::scalar($in))->toBe($out);
    })->with([
        'string' => ['a', 'a'],
        'int' => [0, '0'],
        'bool' => [true, '1'],
        'null' => [null, ''],
    ]);

    it('differ on arrays and objects: text() is empty, scalar() throws', function (mixed $in): void {
        expect(Value::text($in))->toBe('')
            ->and(static fn () => Value::scalar($in))->toThrow(TypeError::class, 'Expected a scalar');
    })->with([
        'array' => [['a']],
        'object' => [new stdClass],
    ]);
});

describe('strict narrowing', function (): void {
    it('passes what the parameter takes through unchanged', function (): void {
        expect(Value::expect_string('0'))->toBe('0')
            ->and(Value::expect_array(['a' => null]))->toBe(['a' => null]);
    });

    it('throws a TypeError for anything else', function (Closure $call): void {
        expect($call)->toThrow(TypeError::class);
    })->with([
        'string from int' => [static fn () => Value::expect_string(1)],
        'string from null' => [static fn () => Value::expect_string(null)],
        'array from null' => [static fn () => Value::expect_array(null)],
        'array from string' => [static fn () => Value::expect_array('a')],
        'key from array' => [static fn () => Value::key([])],
        'key from object' => [static fn () => Value::key(new stdClass)],
    ]);

    it('converts an array offset as PHP does', function (mixed $in, int|string $out): void {
        expect(Value::key($in))->toBe($out);
    })->with([
        'int' => [4, 4],
        'string' => ['field_a', 'field_a'],
        'null' => [null, ''],
        'bool' => [true, 1],
        'whole float' => [3.0, 3],
    ]);
});

describe('lookup, unserialized and property', function (): void {
    it('reads an array as itself and any other non-object as empty', function (mixed $in, array $out): void {
        expect(Value::lookup($in))->toBe($out);
    })->with([
        'array' => [['a' => 1], ['a' => 1]],
        'null' => [null, []],
        'false' => [false, []],
        'number' => [5, []],
        'string' => ['abc', []],
    ]);

    it('throws for an object read as an array', function (): void {
        expect(static fn () => Value::lookup(new stdClass))->toThrow(Error::class, 'Cannot use object of type stdClass as array');
    });

    it('reads a row as lookup() does, but not a string', function (): void {
        expect(Value::row(['a' => 1]))->toBe(['a' => 1])
            ->and(Value::row(null))->toBe([])
            ->and(static fn () => Value::row('abc'))->toThrow(TypeError::class, 'Expected an array, string given')
            ->and(static fn () => Value::row(new stdClass))->toThrow(Error::class);
    });

    it('unserializes only strings', function (): void {
        Functions\expect('maybe_unserialize')->once()->with('a:0:{}')->andReturn([]);

        expect(Value::unserialized('a:0:{}'))->toBe([])
            ->and(Value::unserialized(['kept']))->toBe(['kept'])
            ->and(Value::unserialized(null))->toBeNull();
    });

    it('reads a property, and warns where there is no object', function (): void {
        expect(value_test_warnings(static fn () => Value::property((object) ['a' => 2], 'a')))->toBe([2, []])
            ->and(value_test_warnings(static fn () => Value::property(null, 'a')))
            ->toBe([null, [[E_USER_WARNING, 'Attempt to read property "a" on null']]]);
    });
});
