<?php

declare(strict_types=1);
/**
 * Narrows values nothing has typed: ability input, $_POST, options, post meta, ACF values,
 * and database rows.
 *
 * Each method states what happens to every kind of value. The casts do what PHP's own casts
 * do, warnings and errors included, so a bad value stays as visible as it was. No method
 * swaps a bad value for a quiet default unless the function it feeds already does so.
 *
 * @see tests/Unit/ValueTest.php
 */

namespace UAMSWP\MCP\Services;

defined('ABSPATH') || exit;

final class Value
{
    /**
     * PHP's (string) cast. An array gives "Array" with a warning; an object without
     * __toString() throws.
     */
    public static function str(mixed $v): string
    {
        if ($v === null || is_scalar($v) || $v instanceof \Stringable) {
            return (string) $v;
        }

        if (is_array($v)) {
            trigger_error('Array to string conversion', E_USER_WARNING);

            return 'Array';
        }

        throw new \Error(sprintf('Value of type %s could not be converted to string', get_debug_type($v))); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a type name.
    }

    /**
     * self::str() of every element, keys kept.
     *
     * @param  array<mixed>  $values
     * @return array<string>
     */
    public static function strings(array $values): array
    {
        return array_map(self::str(...), $values);
    }

    /**
     * PHP's (int) cast. An empty array gives 0 and any other array 1; an object gives 1 with
     * a warning.
     */
    public static function int(mixed $v): int
    {
        if ($v === null || is_scalar($v) || is_array($v)) {
            return (int) $v;
        }

        trigger_error(sprintf('Value of type %s could not be converted to int', get_debug_type($v)), E_USER_WARNING); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a type name.

        return 1;
    }

    /** PHP's (float) cast, with the same array and object results as self::int(). */
    public static function float(mixed $v): float
    {
        if ($v === null || is_scalar($v) || is_array($v)) {
            return (float) $v;
        }

        trigger_error(sprintf('Value of type %s could not be converted to float', get_debug_type($v)), E_USER_WARNING); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a type name.

        return 1.0;
    }

    /**
     * Text for sanitize_text_field(), sanitize_textarea_field() and sanitize_key(), which
     * themselves treat anything that is not a scalar as empty.
     */
    public static function text(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * Text for sanitize_title(), esc_url_raw(), sanitize_hex_color() and json_decode(), which
     * fail on an array or object: a scalar or null as text, anything else a TypeError.
     */
    public static function scalar(mixed $v): string
    {
        if ($v === null || is_scalar($v)) {
            return (string) $v;
        }

        throw self::wrong_type('a scalar', $v); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message holds only a type name.
    }

    /** A string, as a strictly typed string parameter takes it; anything else is a TypeError. */
    public static function expect_string(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }

        throw self::wrong_type('a string', $v); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message holds only a type name.
    }

    /**
     * An array, as array functions and array parameters take it, and as a direct offset read
     * needs it; anything else is a TypeError.
     *
     * @return array<mixed>
     */
    public static function expect_array(mixed $v): array
    {
        if (is_array($v)) {
            return $v;
        }

        throw self::wrong_type('an array', $v); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message holds only a type name.
    }

    /** An array offset as PHP converts it: null is "", booleans and floats are integers. */
    public static function key(mixed $v): int|string
    {
        if (is_int($v) || is_string($v)) {
            return $v;
        }

        if ($v === null) {
            return '';
        }

        if (is_bool($v) || is_float($v)) {
            return (int) $v;
        }

        throw self::wrong_type('an array offset', $v); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message holds only a type name.
    }

    /**
     * For a read PHP lets pass on a non-array (??, isset(), empty()): the array, or an empty one
     * for null, a boolean, a number or a string. An object throws, as reading it as an array does.
     *
     * @return array<mixed>
     */
    public static function lookup(mixed $v): array
    {
        if (is_object($v)) {
            throw new \Error(sprintf('Cannot use object of type %s as array', $v::class)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a class name.
        }

        return is_array($v) ? $v : [];
    }

    /**
     * A row whose offsets are read directly. A string is a TypeError, as $row['name'] on one is,
     * and an object throws. Anything else that is not an array reads as empty, so each offset
     * read still warns.
     *
     * @return array<mixed>
     */
    public static function row(mixed $v): array
    {
        return is_string($v) ? self::expect_array($v) : self::lookup($v);
    }

    /**
     * What foreach walks: an array or Traversable as it is, another object's public properties,
     * and for anything else nothing, with foreach's warning.
     *
     * @return iterable<mixed>
     */
    public static function each(mixed $v): iterable
    {
        if (is_iterable($v)) {
            return $v;
        }

        if (is_object($v)) {
            return get_object_vars($v);
        }

        trigger_error(sprintf('foreach() argument must be of type array|object, %s given', get_debug_type($v)), E_USER_WARNING); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a type name.

        return [];
    }

    /**
     * The $wpdb global. WordPress creates it before any plugin loads. No native return type and no
     * instanceof check: a db.php drop-in or a test stand-in need not extend wpdb.
     *
     * @return \wpdb
     */
    public static function db()
    {
        // Read through $GLOBALS: PHPStan reports a `global` variable's type only from level 10.
        return $GLOBALS['wpdb'] ?? null; // @phpstan-ignore return.type (WordPress guarantees the global; code cannot express it without refusing stand-ins that work.)
    }

    /**
     * wpdb::prepare() for a query that names a table or column. The stubs ask for a literal
     * string, which no such query can be: $wpdb's table names are built at run time. Pass only
     * names the code or the database supplies there, and every value as a placeholder argument.
     *
     * @return string|null
     */
    public static function prepare(string $query, mixed ...$args)
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the caller's query, with its placeholders.
        return self::db()->prepare($query, ...$args); // @phpstan-ignore argument.type (Table and column names are runtime strings, never literal-string.)
    }

    /** maybe_unserialize(), which returns anything that is not a string as it is. */
    public static function unserialized(mixed $v): mixed
    {
        return is_string($v) ? maybe_unserialize($v) : $v;
    }

    /** $object->$name as PHP reads it: a non-object gives null with a warning. */
    public static function property(mixed $object, string $name): mixed
    {
        if (is_object($object)) {
            return $object->{$name};
        }

        trigger_error(sprintf('Attempt to read property "%s" on %s', $name, get_debug_type($object)), E_USER_WARNING); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a property and type name.

        return null;
    }

    /** An object, as a strictly typed object parameter takes it; anything else is a TypeError. */
    public static function expect_object(mixed $v): object
    {
        if (is_object($v)) {
            return $v;
        }

        throw self::wrong_type('an object', $v); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message holds only a type name.
    }

    /**
     * $object->$method(...) on an object nothing has typed, such as an ability or a stand-in for
     * one. Anything that is not an object is a TypeError, where PHP's own call would be an Error.
     */
    public static function call(mixed $object, string $method, mixed ...$args): mixed
    {
        return self::expect_object($object)->{$method}(...$args);
    }

    private static function wrong_type(string $wanted, mixed $v): \TypeError
    {
        return new \TypeError(sprintf('Expected %s, %s given', $wanted, get_debug_type($v)));
    }
}
