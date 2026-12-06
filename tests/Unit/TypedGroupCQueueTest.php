<?php

/**
 * Narrowing in the journal and review queue: a tool that is not an object, and post meta that
 * cannot be read.
 *
 * @see includes/services/class-change-journal.php
 * @see includes/services/class-review-queue.php
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;

/** One held change, and a post whose meta query fails. */
final class TypedGroupCDb
{
    public string $prefix = 'wp_';

    public string $posts = 'wp_posts';

    public string $postmeta = 'wp_postmeta';

    public function prepare(string $query, mixed ...$args): string
    {
        return $query;
    }

    public function get_row(string $query, string $output): mixed
    {
        return str_contains($query, 'uamswp_mcp_changes')
            ? ['id' => '7', 'user_id' => '3', 'ability' => 'uamswp/update-page', 'status' => 'held', 'input' => '{}']
            : null;
    }

    public function get_results(string $query, string $output): mixed
    {
        return null;
    }

    public function get_var(string $query): mixed
    {
        return null;
    }
}

beforeEach(function (): void {
    $GLOBALS['wpdb'] = new TypedGroupCDb;
    defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
});

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('calls a method on an untyped object with its arguments', function (): void {
    expect(Value::call(new ArrayObject([1, 2]), 'offsetGet', 1))->toBe(2);
});

it('passes an object through and refuses anything else', function (): void {
    $object = new stdClass;

    expect(Value::expect_object($object))->toBe($object)
        ->and(static fn () => Value::expect_object(7))->toThrow(TypeError::class, 'Expected an object, int given');
});

it('stops with a TypeError when the tool to approve is not an object', function (): void {
    Functions\when('get_current_user_id')->justReturn(5);
    Functions\when('wp_set_current_user')->justReturn(null);
    Functions\when('wp_get_ability')->justReturn('not a tool');

    expect(static fn () => Review_Queue::approve(7))->toThrow(TypeError::class, 'Expected an object, string given');
});

it('stops with a TypeError when post meta cannot be read', function (): void {
    // A blog of its own: the table list is cached per blog.
    Functions\when('get_current_blog_id')->justReturn(9301);

    expect(static fn () => Change_Journal::fingerprint(41))->toThrow(TypeError::class, 'Expected an array, null given');
});

// cspell:ignore wpdb
