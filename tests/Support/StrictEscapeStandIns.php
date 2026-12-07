<?php

/**
 * esc_attr(), esc_html() and wp_strip_all_tags() as the Unit suite's admin page tests use them.
 *
 * WordPress documents each as taking a string. Brain Monkey's own stand-ins accept anything, and a
 * closure behind `Functions\when()` is called through a loosely typed generated function, so a
 * `string` parameter type does not stop an int: it is coerced. These check the type themselves, so a
 * page that drops a `(string)` cast fails with a TypeError, as the page would under a stricter
 * WordPress, instead of passing on a coerced value.
 */

declare(strict_types=1);

use Brain\Monkey\Functions;

/**
 * Replace the three functions with ones that refuse anything but a string.
 *
 * Call after `Functions\stubEscapeFunctions()` and before the page runs.
 */
function strict_string_stand_ins(): void
{
    $escape = static function (string $name): callable {
        return static function (mixed $text) use ($name): string {
            if (! is_string($text)) {
                throw new TypeError($name.'() expects a string, '.get_debug_type($text).' given');
            }

            return htmlspecialchars($text, ENT_QUOTES);
        };
    };
    Functions\when('esc_attr')->alias($escape('esc_attr'));
    Functions\when('esc_html')->alias($escape('esc_html'));
    Functions\when('wp_strip_all_tags')->alias(static function (mixed $text): string {
        if (! is_string($text)) {
            throw new TypeError('wp_strip_all_tags() expects a string, '.get_debug_type($text).' given');
        }

        return trim(strip_tags($text));
    });
}
