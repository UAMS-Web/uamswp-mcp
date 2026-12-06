<?php

/**
 * Runtime differences the level 10 change to the change journal and audit log introduced (#63):
 * what each one now does that it did not do before.
 *
 * @see includes/services/class-audit-log.php
 * @see includes/services/class-change-journal.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;

defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
if (! defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);
}

/** A `$wpdb` stand-in that records what it is asked, and answers from what a test set. */
final class Level10JournalDb
{
    public string $prefix = 'wp_';

    public string $posts = 'wp_posts';

    public string $postmeta = 'wp_postmeta';

    /** @var list<mixed> */
    public array $queries = [];

    public function __construct(public mixed $prepared = 'prepared', public mixed $row = null) {}

    public function prepare(string $query, mixed ...$args): mixed
    {
        return $this->prepared;
    }

    public function query(mixed $sql): int
    {
        $this->queries[] = $sql;

        return 0;
    }

    public function get_row(mixed $sql, string $output): mixed
    {
        return $this->row;
    }

    /** @return array<mixed> */
    public function get_results(mixed $sql, string $output): array
    {
        return [];
    }

    public function get_var(mixed $sql): mixed
    {
        return null;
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
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('stops with a TypeError, and sends no query, when the purge query cannot be prepared', function (): void {
    $db = new Level10JournalDb(null);
    $GLOBALS['wpdb'] = $db;
    Functions\when('get_option')->justReturn([]);

    expect(static fn () => Audit_Log::purge())->toThrow(TypeError::class, 'Expected a string, null given')
        ->and($db->queries)->toBe([]);
});

it('asks FacetWP to re-index once when a post is restored', function (): void {
    $GLOBALS['wpdb'] = new Level10JournalDb;
    Functions\when('get_current_blog_id')->justReturn(9411);
    Functions\when('clean_post_cache')->justReturn(null);
    Functions\when('wp_cache_delete')->justReturn(true);

    $indexer = new class
    {
        /** @var list<int> */
        public array $indexed = [];

        public function index(int $post_id): void
        {
            $this->indexed[] = $post_id;
        }
    };
    Functions\expect('FWP')->once()->andReturn((object) ['indexer' => $indexer]);

    Change_Journal::restore(41, ['post' => ['ID' => 41, 'post_title' => 'T'], 'meta' => [], 'terms' => [], 'tables' => []]);

    expect($indexer->indexed)->toBe([41]);
});

it('passes an empty post type, not null, when a post row has none', function (): void {
    $GLOBALS['wpdb'] = new Level10JournalDb('prepared', ['ID' => 41, 'post_type' => null]);
    Functions\when('get_current_blog_id')->justReturn(9412);
    $seen = 'never called';
    Functions\when('get_object_taxonomies')->alias(static function (mixed $type) use (&$seen): array {
        $seen = $type;

        return [];
    });

    Change_Journal::snapshot(41);

    expect($seen)->toBe('');
});

// cspell:ignore wpdb
