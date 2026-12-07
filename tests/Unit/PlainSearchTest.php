<?php

/**
 * Plain_Search: keeping the site-search plugins out of this plugin's own queries.
 *
 * @see includes/services/class-plain-search.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Plain_Search;

use function Brain\Monkey\Filters\expectAdded;

require_once __DIR__.'/../Support/WpQueryStandIn.php';

it('tells Relevanssi through its own filter, with both arguments', function (): void {
    expectAdded('relevanssi_search_ok')->once()->with([Plain_Search::class, 'relevanssi_search_ok'], 10, 2);

    Plain_Search::hooks();

    expect(Plain_Search::FLAG)->toBe('uamswp_mcp_plain_search');
});

it("lists every status that is not internal, except ACF's acf-disabled, renumbered", function (): void {
    Functions\expect('get_post_stati')
        ->once()
        ->with(['internal' => false])
        ->andReturn(['publish' => 'publish', 'acf-disabled' => 'acf-disabled', 'draft' => 'draft', 'inactive' => 'inactive']);

    expect(Plain_Search::content_statuses())->toBe(['publish', 'draft', 'inactive']);
});

it("marks query arguments for WordPress' own search, keeping the caller's arguments", function (): void {
    expect(Plain_Search::args(['post_type' => 'page', 'suppress_filters' => false]))->toBe([
        'post_type' => 'page',
        'suppress_filters' => true,
        'uamswp_mcp_plain_search' => true,
    ]);
});

it('turns Relevanssi away from a flagged query', function (): void {
    $query = new WP_Query(['s' => 'heart', 'uamswp_mcp_plain_search' => true]);

    expect(Plain_Search::relevanssi_search_ok(true, $query))->toBeFalse();
});

it("leaves Relevanssi's own answer for any other query", function (mixed $query, mixed $ok): void {
    expect(Plain_Search::relevanssi_search_ok($ok, $query))->toBe($ok);
})->with([
    'a query without the flag, ok' => [new WP_Query(['s' => 'heart']), true],
    'a query without the flag, refused' => [new WP_Query(['s' => 'heart']), false],
    'a query with the flag off' => [new WP_Query(['uamswp_mcp_plain_search' => false]), true],
    'not a query' => [['uamswp_mcp_plain_search' => true], true],
    'null' => [null, true],
]);
