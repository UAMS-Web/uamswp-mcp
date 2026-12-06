<?php

/**
 * Runtime differences the level 9 slices introduced (#54 to #58): what each one now does that
 * it did not do before, for input ACF or the JSON an ability reads would not normally carry.
 *
 * @see includes/services/class-block-compiler.php
 * @see includes/services/class-content-reader.php
 * @see includes/services/class-provider-gate.php
 * @see includes/services/class-reference-resolver.php
 * @see includes/services/class-acf-schema.php
 * @see includes/services/class-review-queue.php
 * @see includes/services/class-change-journal.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Provider_Gate;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Review_Queue;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

/**
 * Call a private method on an instance whose constructor has not run.
 *
 * @param  class-string  $service
 * @param  array<int, mixed>  $args  By-reference parameters must be passed as references.
 */
function level9_call(string $service, string $method, array $args): mixed
{
    $class = new ReflectionClass($service);
    $reflected = $class->getMethod($method);

    return $reflected->invokeArgs($reflected->isStatic() ? null : $class->newInstanceWithoutConstructor(), $args);
}

/**
 * Run $call, collecting the warnings it raises.
 *
 * @return array{0: mixed, 1: list<array{0: int, 1: string}>} The result and each [level, message].
 */
function level9_warnings(callable $call): array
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

/** A `$wpdb` stand-in for the journal and the review queue: it accepts every write. */
final class Level9Db
{
    public string $prefix = 'wp_';

    public string $posts = 'wp_posts';

    public string $postmeta = 'wp_postmeta';

    public int $insert_id = 12;

    public function prepare(string $query, mixed ...$args): string
    {
        return $query;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<mixed>  $where
     */
    public function update(string $table, array $data, array $where): int
    {
        return 1;
    }

    /** @param  array<mixed>  $where */
    public function delete(string $table, array $where): int
    {
        return 1;
    }

    /** @param  array<mixed>  $data */
    public function insert(string $table, array $data): int
    {
        return 1;
    }

    public function get_var(mixed $sql): mixed
    {
        return null;
    }
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('stops with a TypeError for a null sub-field even where the value is not an array', function (string $service, string $method, Closure $args): void {
    expect(static fn () => level9_call($service, $method, $args()))
        ->toThrow(TypeError::class, 'Expected an array, null given');
})->with([
    'reading a group' => [Content_Reader::class, 'format_value', static fn (): array => [['type' => 'group', 'sub_fields' => [null]], 'not an array', false]],
    'flattening a block group' => [Block_Compiler::class, 'flatten_into', static function (): array {
        $data = [];

        return [&$data, ['type' => 'group', 'key' => 'field_g', 'sub_fields' => [null]], 'g', 'not an array', 'path'];
    }],
    'copying a group for the gate' => [Provider_Gate::class, 'raw_to_names', static fn (): array => [['type' => 'group', 'sub_fields' => [null]], 'not an array']],
]);

it('stops with a TypeError that names the type for a null sub-field in a schema group', function (): void {
    Functions\when('wp_strip_all_tags')->alias(static fn (mixed $text): string => is_scalar($text) ? trim(strip_tags((string) $text)) : '');

    expect(static fn () => Acf_Schema::field_schema(['type' => 'group', 'key' => 'g', 'name' => 'g', 'sub_fields' => [null]]))
        ->toThrow(TypeError::class, 'Expected an array, null given');
});

it('describes a field whose instructions are an array as "Array", where core read them as empty', function (): void {
    Functions\when('wp_strip_all_tags')->alias(static fn (mixed $text): string => is_scalar($text) ? trim(strip_tags((string) $text)) : '');

    [$schema, $warnings] = level9_warnings(static fn () => Acf_Schema::field_schema(['type' => 'text', 'label' => 'F', 'instructions' => ['a']]));

    expect($schema['description'])->toBe('F. Array')
        ->and($warnings)->toBe([[E_USER_WARNING, 'Array to string conversion']]);
});

it('passes a taxonomy name to get_term as a string', function (): void {
    $seen = [];
    Functions\when('get_term')->alias(static function (mixed $id, mixed $taxonomy) use (&$seen): bool {
        $seen = [$id, $taxonomy];

        return false;
    });

    level9_call(Content_Reader::class, 'format_value', [['type' => 'taxonomy', 'taxonomy' => 7, 'field_type' => 'select'], [3], false]);

    expect($seen)->toBe([3, '7']);
});

it('reports an array user reference once, as "Array", with one user-level warning', function (): void {
    Functions\when('get_user_by')->justReturn(false);

    [$result, $warnings] = level9_warnings(static fn () => (new ReflectionClass(Reference_Resolver::class))->newInstanceWithoutConstructor()->user(['a']));

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_message())->toBe('No user "Array".')
        ->and($warnings)->toBe([[E_USER_WARNING, 'Array to string conversion']]);
});

it('stops with a TypeError when a held change targets something that is not an integer', function (): void {
    $GLOBALS['wpdb'] = new Level9Db;
    Functions\when('current_time')->justReturn('2026-12-06 12:00:00');
    Functions\when('get_current_user_id')->justReturn(5);
    Functions\when('wp_json_encode')->alias('json_encode');
    Functions\when('get_the_title')->justReturn('Title');

    expect(static fn () => Review_Queue::hold('uamswp/update-page', [], [null], []))
        ->toThrow(TypeError::class, 'must be of type int, null given');
});

it('reads a missing meta row key from the journal as an undefined key, not as an offset on null', function (): void {
    $GLOBALS['wpdb'] = new Level9Db;
    Functions\when('get_current_blog_id')->justReturn(9421);
    Functions\when('clean_post_cache')->justReturn(null);
    Functions\when('wp_cache_delete')->justReturn(true);
    // Another test in the process may have defined FWP(), so stub it to a plain return.
    Functions\when('FWP')->justReturn(null);

    [, $warnings] = level9_warnings(static function (): void {
        Change_Journal::restore(41, ['post' => ['ID' => 41], 'meta' => [null], 'terms' => [], 'tables' => []]);
    });

    expect($warnings[0][1] ?? '')->toBe('Undefined array key "meta_key"');
});

// cspell:ignore wpdb
