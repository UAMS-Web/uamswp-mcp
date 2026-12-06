<?php

/**
 * Narrowing in the journal and review queue: a tool that is not an ability, and post meta that
 * cannot be read.
 *
 * @see includes/services/class-change-journal.php
 * @see includes/services/class-review-queue.php
 * @see includes/services/class-value.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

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

it('refuses a tool that is not an ability, and records the refusal', function (): void {
    Functions\when('wp_get_ability')->justReturn('not a tool');
    $recorded = [];
    Patchwork\redefine([Audit_Log::class, 'record'], static function (string $ability, array $input, mixed $result) use (&$recorded): void {
        $recorded[] = [$ability, $result];
    });

    $result = Review_Queue::approve(7);

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_message())->toBe('The tool uamswp/update-page is not available.')
        ->and($recorded)->toHaveCount(1)
        ->and($recorded[0][0])->toBe('uamswp/approve-change')
        ->and($recorded[0][1]->get_error_message())->toBe('Change #7: The tool uamswp/update-page is not available.');
});

it('stops with a TypeError when post meta cannot be read', function (): void {
    // A blog of its own: the table list is cached per blog.
    Functions\when('get_current_blog_id')->justReturn(9301);

    expect(static fn () => Change_Journal::fingerprint(41))->toThrow(TypeError::class, 'Expected an array, null given');
});

// cspell:ignore wpdb
