<?php

/**
 * Rate_Limiter: the per-user, per-minute limit every ability wrapper checks.
 *
 * time() is not redefined here, so each test brackets the call: what it asserts holds for the
 * second the call started and the second it ended.
 *
 * @see includes/services/class-rate-limiter.php
 */

declare(strict_types=1);

use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Rate_Limiter;

use function Brain\Monkey\Functions\when;

require_once __DIR__.'/../Support/WpErrorStandIn.php';

/**
 * Stub the settings, the current user and both counter stores, and record every write.
 *
 * @param  array<string, mixed>  $saved  The saved settings.
 * @param  mixed  $cached  What the object cache holds for the key (false: nothing).
 * @param  mixed  $stored  What the transient holds for the key (false: nothing).
 * @return ArrayObject<string, list<array<int, mixed>>> The cache and transient writes, by function.
 */
function rate_limiter_stubs(array $saved, mixed $cached = false, mixed $stored = false, int $user = 7): ArrayObject
{
    $writes = new ArrayObject(['wp_cache_set' => [], 'set_transient' => [], 'read_keys' => []]);
    when('get_option')->alias(
        static fn (string $name, mixed $default = false): mixed => $name === Plugin::OPTION ? $saved : $default
    );
    when('get_current_user_id')->justReturn($user);
    when('wp_cache_get')->alias(static function (string $key, string $group) use ($cached, $writes): mixed {
        $writes['read_keys'] = [...$writes['read_keys'], [$key, $group]];

        return $cached;
    });
    when('get_transient')->alias(static fn (string $key): mixed => $stored);
    when('wp_cache_set')->alias(static function (...$args) use ($writes): bool {
        $writes['wp_cache_set'] = [...$writes['wp_cache_set'], $args];

        return true;
    });
    when('set_transient')->alias(static function (...$args) use ($writes): bool {
        $writes['set_transient'] = [...$writes['set_transient'], $args];

        return true;
    });

    return $writes;
}

/**
 * The keys the call may have used: one for the minute it started, one for the minute it ended.
 *
 * @return list<string>
 */
function rate_limiter_keys(int $user, string $kind, int $before, int $after): array
{
    return array_values(array_unique([
        sprintf('uamswp_mcp_rl_%d_%s_%d', $user, $kind, intdiv($before, 60)),
        sprintf('uamswp_mcp_rl_%d_%s_%d', $user, $kind, intdiv($after, 60)),
    ]));
}

it('allows every call when the limit is zero or below, and counts nothing', function (int $limit): void {
    $writes = rate_limiter_stubs(['rate_limit_reads' => $limit, 'rate_limit_writes' => $limit]);

    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeTrue()
        ->and(Rate_Limiter::check('uamswp/create-page', true))->toBeTrue()
        ->and($writes['wp_cache_set'])->toBe([])
        ->and($writes['set_transient'])->toBe([])
        ->and($writes['read_keys'])->toBe([]);
})->with([0, -1]);

it("counts a read in the user's read bucket for this minute, kept for two minutes", function (): void {
    $writes = rate_limiter_stubs(['rate_limit_reads' => 5, 'rate_limit_writes' => 1], 2);

    $before = time();
    $result = Rate_Limiter::check('uamswp/get-page', false);
    $after = time();

    $keys = rate_limiter_keys(7, 'r', $before, $after);
    [$key, $count, $group, $ttl] = $writes['wp_cache_set'][0];
    expect($result)->toBeTrue()
        ->and($writes['wp_cache_set'])->toHaveCount(1)
        ->and($keys)->toContain($key)
        ->and([$count, $group, $ttl])->toBe([3, 'uamswp_mcp', 120])
        ->and($writes['set_transient'])->toBe([[$key, 3, 120]])
        ->and($writes['read_keys'][0])->toBe([$key, 'uamswp_mcp']);
});

it("counts a write in the user's write bucket, against the write limit", function (): void {
    $writes = rate_limiter_stubs(['rate_limit_reads' => 1, 'rate_limit_writes' => 5], 1, false, 12);

    $before = time();
    $result = Rate_Limiter::check('uamswp/create-page', true);
    $after = time();

    expect($result)->toBeTrue()
        ->and(rate_limiter_keys(12, 'w', $before, $after))->toContain($writes['wp_cache_set'][0][0])
        ->and($writes['wp_cache_set'][0][1])->toBe(2);
});

it('falls back to the transient when the object cache has no count', function (): void {
    $writes = rate_limiter_stubs(['rate_limit_reads' => 10], false, 4);

    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeTrue()
        ->and($writes['wp_cache_set'][0][1])->toBe(5)
        ->and($writes['set_transient'][0][1])->toBe(5);
});

it('trusts the object cache over the transient when the cache has a count, even zero', function (): void {
    $writes = rate_limiter_stubs(['rate_limit_reads' => 10], 0, 9);

    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeTrue()
        ->and($writes['wp_cache_set'][0][1])->toBe(1);
});

it('starts at one when neither store has a count', function (): void {
    $writes = rate_limiter_stubs(['rate_limit_reads' => 1]);

    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeTrue()
        ->and($writes['wp_cache_set'][0][1])->toBe(1);
});

it('allows the call that reaches the limit and refuses the one after it', function (): void {
    rate_limiter_stubs(['rate_limit_reads' => 3], 2);
    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeTrue();

    $writes = rate_limiter_stubs(['rate_limit_reads' => 3], 3);
    $before = time();
    $error = Rate_Limiter::check('uamswp/get-page', false);
    $after = time();

    expect($error)->toBeInstanceOf(WP_Error::class)
        ->and($error->get_error_code())->toBe('uamswp_rate_limited')
        ->and($error->get_error_message())->toBe('Rate limit exceeded: 3 read calls per minute.')
        ->and($error->get_error_data()['status'])->toBe(429)
        ->and($error->get_error_data()['retry_after'])->toBeIn(array_unique([60 - ($before % 60), 60 - ($after % 60)]))
        ->and(array_keys($error->get_error_data()))->toBe(['status', 'retry_after'])
        ->and($writes['wp_cache_set'][0][1])->toBe(4);
});

it('names a refused write as a write', function (): void {
    rate_limiter_stubs(['rate_limit_writes' => 2], 2);

    $error = Rate_Limiter::check('uamswp/create-page', true);

    expect($error)->toBeInstanceOf(WP_Error::class)
        ->and($error->get_error_message())->toBe('Rate limit exceeded: 2 write calls per minute.');
});

it('reads its limits from the defaults when nothing is saved', function (): void {
    rate_limiter_stubs([], 120);
    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeInstanceOf(WP_Error::class);

    rate_limiter_stubs([], 119);
    expect(Rate_Limiter::check('uamswp/get-page', false))->toBeTrue();

    rate_limiter_stubs([], 20);
    expect(Rate_Limiter::check('uamswp/create-page', true))->toBeInstanceOf(WP_Error::class);
});

it('uses one-minute windows', function (): void {
    expect(Rate_Limiter::WINDOW)->toBe(60);
});
