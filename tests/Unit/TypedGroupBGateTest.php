<?php

/**
 * Narrowing in the provider gate: the $wpdb accessors it reads through, and a list query that
 * fails.
 *
 * @see includes/services/class-provider-gate.php
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Provider_Gate;
use UAMSWP\MCP\Services\Value;

/** A $wpdb whose queries fail: no rows, no table. */
class TypedGroupBDb
{
    public string $prefix = 'wp_';

    public string $postmeta = 'wp_postmeta';

    public function prepare(string $query, mixed ...$args): string
    {
        return $query.' /* '.implode(',', $args).' */';
    }

    public function esc_like(string $text): string
    {
        return $text;
    }

    public function get_results(string $query): mixed
    {
        return null;
    }

    public function get_var(string $query): mixed
    {
        return null;
    }
}

/** A $wpdb whose list query returns rows as arrays, not objects. */
final class TypedGroupBArrayRowsDb extends TypedGroupBDb
{
    public function get_results(string $query): mixed
    {
        return str_contains($query, 'postmeta') ? [['meta_id' => 1, 'post_id' => 7, 'meta_value' => 'a:0:{}']] : null;
    }
}

beforeEach(function (): void {
    $GLOBALS['wpdb'] = new TypedGroupBDb;
});

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('hands back $wpdb as it is, a stand-in included', function (): void {
    expect(Value::db())->toBe($GLOBALS['wpdb']);
});

it('prepares a query through $wpdb', function (): void {
    expect(Value::prepare('SELECT %d, %s', 4, 'a'))->toBe('SELECT %d, %s /* 4,a */');
});

it('warns and still deletes the twin when the list query fails', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'Someone (MCP twin)']);
    Functions\expect('wp_delete_post')->once()->with(41, true);

    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = [$level, $message];

        return true;
    });

    try {
        $removed = Provider_Gate::remove_twin(41);
    } finally {
        restore_error_handler();
    }

    expect($removed)->toBe(['lists' => 0, 'rows' => 0])
        ->and($warnings)->toBe([[E_USER_WARNING, 'foreach() argument must be of type array|object, null given']]);
});

it('warns at user level for a list row that is not an object, and still deletes the twin', function (): void {
    Functions\when('maybe_unserialize')->returnArg();
    $GLOBALS['wpdb'] = new TypedGroupBArrayRowsDb;
    Functions\when('get_post')->justReturn((object) ['post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'Someone (MCP twin)']);
    Functions\expect('wp_delete_post')->once()->with(41, true);

    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = [$level, $message];

        return true;
    });

    try {
        $removed = Provider_Gate::remove_twin(41);
    } finally {
        restore_error_handler();
    }

    expect($removed)->toBe(['lists' => 0, 'rows' => 0])
        ->and($warnings)->toBe([[E_USER_WARNING, 'Attempt to read property "meta_value" on array']]);
});

it('reads no custom-table writer from a hook list that is empty or not an array', function (mixed $filters): void {
    $GLOBALS['wp_filter'] = $filters;

    try {
        expect(Provider_Gate::custom_tables_write())->toBeFalse();
    } finally {
        unset($GLOBALS['wp_filter']);
    }
})->with([
    'array without the hook' => [[]],
    'null' => [null],
]);

it('refuses a hook list that is an ArrayAccess object, which it once read as an array', function (): void {
    $GLOBALS['wp_filter'] = new ArrayObject([]);

    try {
        expect(static fn () => Provider_Gate::custom_tables_write())->toThrow(Error::class, 'Cannot use object of type ArrayObject as array');
    } finally {
        unset($GLOBALS['wp_filter']);
    }
});

// cspell:ignore wpdb
