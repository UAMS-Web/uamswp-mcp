<?php

/**
 * Admin\Review_Page: Tools > AI Changes, where administrators approve or reject
 * AI edits to live content and undo applied changes.
 *
 * Review_Queue is replaced with Patchwork: its storage is the Integration
 * suite's to test. handle() ends in wp_safe_redirect() and exit, so the
 * redirect stub throws, and the test reads what was set before it.
 *
 * Mutation (#112): every mutant of the class is killed by this file or annotated at its line with the
 * reason it cannot be. Run as `pest tests/Unit/ReviewPageTest.php --mutate --path=admin/class-review-page.php --no-cache`, naming the test
 * file: when a mutant child scans tests/Unit itself, Patchwork's stream wrapper fails on the directory
 * read (`readdir(): Argument #1 ... true given`), the child dies before any test, and every mutant is
 * scored as killed. The Unit suite kills them all; none depends on the Integration suite.
 *
 * A dropped (string) cast reaches esc_attr(), esc_html() or wp_strip_all_tags() as an int, null or
 * false. WordPress documents each as taking a string, and the stand-ins in
 * tests/Support/StrictEscapeStandIns.php refuse anything else, so that mutant is a TypeError here.
 *
 * Annotated, not killed: the ABSPATH guard (it runs as the file loads, before any test), and the (int) casts on Review_Queue::count(), which is
 * declared to return int. json_decode()'s associative flag is not equivalent: a nested empty object
 * is encoded as {} without it and [] with it, and a test pins that.
 *
 * @see admin/class-review-page.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Admin\Review_Page;
use UAMSWP\MCP\Services\Review_Queue;

require_once dirname(__DIR__).'/Support/StrictEscapeStandIns.php';

// Plugin::boot() requires the admin classes by path in wp-admin; the autoloader only maps includes/.
require_once dirname(__DIR__, 2).'/admin/class-review-page.php';

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

/** Thrown by the wp_die() and wp_safe_redirect() stubs, so a test stops where the page would. */
final class ReviewPageTestStop extends RuntimeException {}

/**
 * Review_Queue as the page sees it: lists by status, and the calls handle() makes.
 *
 * @param  array<string, list<array<string, mixed>>>  $lists
 * @return ArrayObject<string, mixed> every call, by method
 */
function review_page_test_queue(array $lists = [], int $held = 0, mixed $approve = true, bool $reject = true, mixed $undo = ['restored' => [], 'trashed' => []], array $blocked = []): ArrayObject
{
    $calls = new ArrayObject;
    Patchwork\redefine([Review_Queue::class, 'count'], static function (string $status) use ($held, $calls): int {
        $calls['count'] = $status;

        return $held;
    });
    // Records the arguments as passed, so a default is Review_Queue's own, not this stand-in's.
    Patchwork\redefine([Review_Queue::class, 'list'], static function (string ...$args) use ($lists, $calls): array {
        $calls['list'] = array_merge($calls['list'] ?? [], [implode(':', $args)]);

        return $lists[$args[0]] ?? [];
    });
    Patchwork\redefine([Review_Queue::class, 'approve'], static function (int $id) use ($approve, $calls) {
        $calls['approve'] = $id;

        return $approve;
    });
    Patchwork\redefine([Review_Queue::class, 'reject'], static function (int $id, string $note = '') use ($reject, $calls): bool {
        $calls['reject'] = [$id, $note];

        return $reject;
    });
    Patchwork\redefine([Review_Queue::class, 'undo'], static function (int $id, bool $force = false) use ($undo, $calls) {
        $calls['undo'] = [$id, $force];

        return $undo;
    });
    // $blocked: change ID => why it can no longer be undone (#93).
    Patchwork\redefine([Review_Queue::class, 'undo_blocked'], static function (int $id) use ($blocked, $calls): ?string {
        $calls['undo_blocked'] = array_merge($calls['undo_blocked'] ?? [], [$id]);

        return $blocked[$id] ?? null;
    });

    return $calls;
}

/** WordPress functions the page uses, as plain stand-ins. */
function review_page_test_wp(bool $can = true): void
{
    Functions\stubEscapeFunctions();
    strict_string_stand_ins();
    Functions\when('current_user_can')->alias(static fn ($cap) => $cap === 'manage_options' && $can);
    Functions\when('admin_url')->alias(static fn ($path = '') => 'https://example.test/wp-admin/'.$path);
    Functions\when('add_query_arg')->alias(static fn (array $args, string $url) => $url.'?'.http_build_query($args));
    Functions\when('get_current_user_id')->justReturn(5);
    Functions\when('wp_unslash')->returnArg();
    Functions\when('sanitize_key')->alias(static fn ($key) => preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)));
    Functions\when('sanitize_text_field')->alias(static fn ($text) => trim(strip_tags((string) $text)));
    Functions\when('wp_nonce_field')->alias(static fn ($action, $name, $referer, $echo) => $echo ? '' : '[nonce:'.$action.':'.$name.($referer === true ? ':referer' : '').']');
    Functions\when('get_userdata')->alias(static fn ($id) => is_int($id) && $id === 3 ? (object) ['display_name' => 'Ann Admin'] : false);
    Functions\when('get_edit_post_link')->alias(static fn ($id) => in_array($id, [41, 53], true) ? 'https://example.test/wp-admin/post.php?post='.$id.'&action=edit' : null);
    Functions\when('get_the_title')->alias(static fn ($id) => $id === 41 ? 'Clinic <b>Hours</b>' : '');
    Functions\when('wp_die')->alias(static function ($message, $status = 500): void {
        throw new ReviewPageTestStop('die:'.$status.':'.$message);
    });
    Functions\when('wp_safe_redirect')->alias(static function ($url): void {
        throw new ReviewPageTestStop('redirect:'.$url);
    });
}

/**
 * Post $post to handle(); returns [the stop, the message it saved].
 *
 * @param  array<string, mixed>  $post
 * @return array{0: string, 1: ?string, 2: ?string}
 */
function review_page_test_handle(array $post): array
{
    $saved = [null, null];
    Functions\when('set_transient')->alias(static function ($key, $value, $ttl) use (&$saved): bool {
        $saved = [$key.'|'.$ttl, $value];

        return true;
    });
    $before = $_POST;
    $_POST = $post;

    try {
        Review_Page::handle();
        $stop = 'returned';
    } catch (ReviewPageTestStop $e) {
        $stop = $e->getMessage();
    } finally {
        $_POST = $before;
    }

    return [$stop, $saved[0], $saved[1]];
}

function review_page_test_render(): string
{
    ob_start();
    Review_Page::render();

    return (string) ob_get_clean();
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function review_page_test_row(int $id, array $extra = []): array
{
    return array_merge([
        'id' => (string) $id,
        'user_id' => '3',
        'created_at' => '2026-10-07 12:00:00',
        'ability' => 'uamswp/update-page',
        'target_ids' => '41',
        'input' => '{}',
        'reviewed_by' => null,
        'status' => 'held',
        'message' => '',
    ], $extra);
}

describe('hooks and menu', function (): void {
    it('adds the page, its form handler and the waiting notice', function (): void {
        Review_Page::hooks();

        expect(has_action('admin_menu', [Review_Page::class, 'menu']))->toBe(10)
            ->and(has_action('admin_post_uamswp_mcp_change', [Review_Page::class, 'handle']))->toBe(10)
            ->and(has_action('admin_notices', [Review_Page::class, 'waiting_notice']))->toBe(10)
            ->and(Review_Page::SLUG)->toBe('uamswp-mcp-changes')
            ->and(Review_Page::ACTION)->toBe('uamswp_mcp_change');
    });

    it('counts held changes in the menu label for administrators', function (int $held, string $label): void {
        review_page_test_wp();
        $calls = review_page_test_queue(held: $held);
        Functions\expect('add_management_page')->once()->with('AI Changes', $label, 'manage_options', 'uamswp-mcp-changes', [Review_Page::class, 'render']);

        Review_Page::menu();

        expect($calls['count'])->toBe('held');
    })->with([
        'none waiting' => [0, 'AI Changes'],
        'two waiting' => [2, 'AI Changes <span class="awaiting-mod">2</span>'],
    ]);

    it('does not count for someone who is not an administrator', function (): void {
        review_page_test_wp(can: false);
        $calls = review_page_test_queue(held: 4);
        Functions\expect('add_management_page')->once()->with('AI Changes', 'AI Changes', 'manage_options', 'uamswp-mcp-changes', [Review_Page::class, 'render']);

        Review_Page::menu();

        expect(isset($calls['count']))->toBeFalse();
    });
});

describe('the waiting notice', function (): void {
    it('tells administrators how many changes wait, on the dashboard and list screens', function (string $base, int $n, string $words): void {
        review_page_test_wp();
        review_page_test_queue(held: $n);
        Functions\when('get_current_screen')->justReturn((object) ['base' => $base]);

        ob_start();
        Review_Page::waiting_notice();

        expect(ob_get_clean())->toBe('<div class="notice notice-warning"><p><strong>'.$n.' AI '.$words.' waiting for review.</strong> <a href="https://example.test/wp-admin/tools.php?page=uamswp-mcp-changes">Review in Tools &gt; AI Changes</a></p></div>');
    })->with([
        'one, dashboard' => ['dashboard', 1, 'change is'],
        'three, list screen' => ['edit', 3, 'changes are'],
    ]);

    it('says nothing elsewhere, to others, or with nothing waiting', function (bool $can, ?string $base, int $n): void {
        review_page_test_wp(can: $can);
        review_page_test_queue(held: $n);
        Functions\when('get_current_screen')->justReturn($base === null ? null : (object) ['base' => $base]);

        ob_start();
        Review_Page::waiting_notice();

        expect(ob_get_clean())->toBe('');
    })->with([
        'not an administrator' => [false, 'dashboard', 2],
        'no screen' => [true, null, 2],
        'another screen' => [true, 'post', 2],
        'nothing waiting' => [true, 'dashboard', 0],
    ]);
});

describe('handle', function (): void {
    it('refuses anyone who is not an administrator, before reading the form', function (): void {
        review_page_test_wp(can: false);
        $calls = review_page_test_queue();
        Functions\expect('check_admin_referer')->never();

        [$stop] = review_page_test_handle(['change_id' => '7', 'op' => 'approve']);

        expect($stop)->toBe('die:403:Only site administrators can review AI changes.')
            ->and(isset($calls['approve']))->toBeFalse();
    });

    it('checks the nonce for this change and action', function (): void {
        review_page_test_wp();
        review_page_test_queue();
        Functions\expect('check_admin_referer')->once()->with('uamswp_mcp_change_approve_7');

        review_page_test_handle(['change_id' => '7', 'op' => 'Approve']);
    });

    it('approves a change and says so', function (mixed $result, string $message): void {
        review_page_test_wp();
        $calls = review_page_test_queue(approve: $result);
        Functions\when('check_admin_referer')->justReturn(1);

        [$stop, $key, $saved] = review_page_test_handle(['change_id' => '7', 'op' => 'approve']);

        expect($calls['approve'])->toBe(7)
            ->and($saved)->toBe($message)
            ->and($key)->toBe('uamswp_mcp_change_msg_5|300')
            ->and($stop)->toBe('redirect:https://example.test/wp-admin/tools.php?page=uamswp-mcp-changes');
    })->with([
        'applied' => [true, 'Change #7 approved and applied.'],
        'failed' => [new WP_Error('x', 'The page changed.'), 'Change #7 could not be applied: The page changed.'],
    ]);

    it('rejects a change with the reviewer note', function (bool $result, string $message): void {
        review_page_test_wp();
        $calls = review_page_test_queue(reject: $result);
        Functions\when('check_admin_referer')->justReturn(1);

        [, , $saved] = review_page_test_handle(['change_id' => '8', 'op' => 'reject', 'note' => ' Not <b>yet</b> ']);

        expect($calls['reject'])->toBe([8, 'Not yet'])
            ->and($saved)->toBe($message);
    })->with([
        'rejected' => [true, 'Change #8 rejected; nothing was changed.'],
        'not waiting' => [false, 'Change #8 is not waiting for review.'],
    ]);

    it('rejects with an empty note when none was sent', function (): void {
        review_page_test_wp();
        $calls = review_page_test_queue();
        Functions\when('check_admin_referer')->justReturn(1);

        review_page_test_handle(['change_id' => '8', 'op' => 'reject']);

        expect($calls['reject'])->toBe([8, '']);
    });

    it('undoes a change and counts what it restored and trashed', function (string $op, bool $force, array $result, string $message): void {
        review_page_test_wp();
        $calls = review_page_test_queue(undo: $result);
        Functions\when('check_admin_referer')->justReturn(1);

        [, , $saved] = review_page_test_handle(['change_id' => '9', 'op' => $op]);

        expect($calls['undo'])->toBe([9, $force])
            ->and($saved)->toBe($message);
    })->with([
        'undo, nothing trashed' => ['undo', false, ['restored' => [1, 2], 'trashed' => []], 'Change #9 undone: 2 record(s) restored.'],
        'undo anyway, one trashed' => ['undo_anyway', true, ['restored' => [1], 'trashed' => [4]], 'Change #9 undone: 1 record(s) restored, 1 new record(s) moved to the trash.'],
    ]);

    it('explains an undo that was refused', function (string $code, string $message): void {
        review_page_test_wp();
        review_page_test_queue(undo: new WP_Error($code, 'The page was edited since.'));
        Functions\when('check_admin_referer')->justReturn(1);

        [, , $saved] = review_page_test_handle(['change_id' => '9', 'op' => 'undo']);

        expect($saved)->toBe($message);
    })->with([
        'changed since' => ['uamswp_changed_since', 'Change #9 was not undone. The page was edited since. Use "Undo anyway" to undo it regardless.'],
        'other' => ['uamswp_not_found', 'Change #9 was not undone. The page was edited since.'],
        'custom tables off, no "anyway" offered' => ['uamswp_custom_tables_off', 'Change #9 was not undone. The page was edited since.'],
    ]);

    it('says so for an unknown action, and reads a missing ID as 0', function (): void {
        review_page_test_wp();
        $calls = review_page_test_queue();
        Functions\expect('check_admin_referer')->once()->with('uamswp_mcp_change__0');

        [, , $saved] = review_page_test_handle([]);

        expect($saved)->toBe('Unknown action.')
            ->and(isset($calls['approve']) || isset($calls['reject']) || isset($calls['undo']))->toBeFalse();
    });
});

describe('render', function (): void {
    it('turns away anyone who is not an administrator', function (): void {
        review_page_test_wp(can: false);
        $calls = review_page_test_queue();

        expect(review_page_test_render())->toBe('<div class="wrap"><h1>AI Changes</h1><p>Only site administrators can review AI changes.</p></div>')
            ->and(isset($calls['list']))->toBeFalse();
    });

    it('shows and clears the message from the last action', function (): void {
        review_page_test_wp();
        review_page_test_queue();
        Functions\expect('get_transient')->once()->with('uamswp_mcp_change_msg_5')->andReturn('Change #7 <approved>.');
        Functions\expect('delete_transient')->once()->with('uamswp_mcp_change_msg_5');

        expect(review_page_test_render())->toContain('<div class="notice notice-info inline"><p>Change #7 &lt;approved&gt;.</p></div>');
    });

    it('shows three empty lists', function (): void {
        review_page_test_wp();
        $calls = review_page_test_queue();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);

        $html = review_page_test_render();

        expect($html)->toStartWith('<div class="wrap"><h1>AI Changes</h1><p>Changes made through the AI tools')
            ->and($html)->toEndWith('</div>')
            ->and($html)->toContain('<h2>Waiting for review</h2><p>Nothing is waiting.</p>')
            ->and($html)->toContain('<p>None yet.</p>')
            ->and($html)->toContain('<h2>Closed</h2><p>None.</p>')
            ->and(str_contains($html, 'notice-info'))->toBeFalse()
            ->and($calls['list'])->toBe(['held', 'applied:50', 'rejected:20', 'undone:20', 'failed:20']);
    });

    it('lists a held change with what it asks for and approve and reject buttons', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('get_field')->alias(static fn ($name, $post, $format) => $post === 41 && $format === false ? ['old' => 'Mon-Fri'][$name] ?? null : 'WRONG');
        review_page_test_queue(['held' => [review_page_test_row(7, [
            'id' => '7"><b>',
            'input' => json_encode([
                'post_id' => '41',
                'title' => 'New <i>title</i>',
                'dry_run' => false,
                'client_token' => 'abc',
                'blocks' => ['a' => 1],
                'note' => '',
                'body' => 'A'.str_repeat('x', 140),
                'fields' => ['old' => 'Mon-Sat', 'empty_now' => 'Yes'],
            ]),
        ])]]);

        $html = review_page_test_render();
        $form = static fn (string $op, string $label, string $css): string => '<form method="post" action="https://example.test/wp-admin/admin-post.php" style="display:inline"><input type="hidden" name="action" value="uamswp_mcp_change"><input type="hidden" name="op" value="'.$op.'"><input type="hidden" name="change_id" value="7">[nonce:uamswp_mcp_change_'.$op.'_7:_wpnonce:referer]<button type="submit" class="'.$css.'">'.$label.'</button></form> ';

        expect($html)->toContain('<tbody><tr><td>7</td><td>Ann Admin</td><td>2026-10-07 12:00:00</td><td><code>uamswp/update-page</code></td><td><a href="https://example.test/wp-admin/post.php?post=41&action=edit">Clinic &lt;b&gt;Hours&lt;/b&gt;</a></td><td><ul style="margin:0"><li><code>title</code>: New title</li><li><code>blocks</code>: {&quot;a&quot;:1}</li><li><code>note</code>: (empty)</li><li><code>body</code>: A'.str_repeat('x', 136).'...</li><li><code>old</code>: Mon-Fri <strong>&rarr;</strong> Mon-Sat</li><li><code>empty_now</code>: (empty) <strong>&rarr;</strong> Yes</li></ul></td><td style="white-space:nowrap">'.$form('approve', 'Approve', 'button button-primary').$form('reject', 'Reject', 'button').'</td></tr></tbody>')
            ->and($html)->toContain('<li><code>title</code>: New title</li>')
            ->and($html)->toContain('<li><code>blocks</code>: {&quot;a&quot;:1}</li>')
            ->and($html)->toContain('<li><code>note</code>: (empty)</li>')
            ->and($html)->toContain('<li><code>body</code>: A'.str_repeat('x', 136).'...</li>')
            ->and($html)->toContain('<li><code>old</code>: Mon-Fri <strong>&rarr;</strong> Mon-Sat</li>')
            ->and($html)->toContain('<li><code>empty_now</code>: (empty) <strong>&rarr;</strong> Yes</li>')
            ->and(str_contains($html, 'client_token'))->toBeFalse()
            ->and(str_contains($html, '<code>post_id</code>'))->toBeFalse()
            ->and(str_contains($html, '<code>dry_run</code>'))->toBeFalse()
            ->and(str_contains($html, '<code>fields</code>'))->toBeFalse()
            ->and($html)->toContain('<form method="post" action="https://example.test/wp-admin/admin-post.php" style="display:inline"><input type="hidden" name="action" value="uamswp_mcp_change"><input type="hidden" name="op" value="approve"><input type="hidden" name="change_id" value="7">[nonce:uamswp_mcp_change_approve_7:_wpnonce:referer]<button type="submit" class="button button-primary">Approve</button></form> ')
            ->and($html)->toContain('<input type="hidden" name="op" value="reject"><input type="hidden" name="change_id" value="7">[nonce:uamswp_mcp_change_reject_7:_wpnonce:referer]<button type="submit" class="button">Reject</button></form> ');
    });

    it('keeps a 140-character value whole', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['held' => [review_page_test_row(7, ['input' => json_encode(['body' => str_repeat('é', 140), 'n' => 5, 'z' => null])])]]);

        $html = review_page_test_render();

        expect($html)->toContain('<li><code>body</code>: '.str_repeat('é', 140).'</li>')
            ->and($html)->toContain('<li><code>n</code>: 5</li>')
            ->and($html)->toContain('<li><code>z</code>: (empty)</li>');
    });

    it('shows field values without a current value when the change names no post', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        Functions\expect('get_field')->never();
        review_page_test_queue(['held' => [review_page_test_row(7, ['input' => json_encode(['fields' => ['old' => 'Mon-Sat']])])]]);

        expect(review_page_test_render())->toContain('<li><code>old</code>: (empty) <strong>&rarr;</strong> Mon-Sat</li>');
    });

    it('names records with no edit link or title by ID, and unknown users by ID', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['held' => [review_page_test_row(7, ['user_id' => '12abc', 'target_ids' => '41,0,abc,52,53', 'input' => 'not json'])]]);

        $html = review_page_test_render();

        expect($html)->toContain('<td>user #12</td>')
            ->and($html)->toContain('<td><a href="https://example.test/wp-admin/post.php?post=41&action=edit">Clinic &lt;b&gt;Hours&lt;/b&gt;</a>, #52, <a href="https://example.test/wp-admin/post.php?post=53&action=edit">#53</a></td>')
            ->and($html)->toContain('<td><ul style="margin:0"></ul></td>');
    });

    it('handles a change with no input and no records', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['held' => [review_page_test_row(7, ['input' => null, 'target_ids' => null])]]);

        expect(review_page_test_render())->toContain('<td><code>uamswp/update-page</code></td><td></td><td><ul style="margin:0"></ul></td>');
    });

    it('lists fields sent as a single value under their index', function (): void {
        review_page_test_wp();
        // The integer index 0 reaches esc_html() without a cast, by design, and WordPress accepts it.
        Functions\when('esc_html')->alias(static fn ($text): string => htmlspecialchars((string) $text, ENT_QUOTES));
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['held' => [review_page_test_row(7, ['input' => json_encode(['fields' => 'x'])])]]);

        expect(review_page_test_render())->toContain('<ul style="margin:0"><li><code>0</code>: (empty) <strong>&rarr;</strong> x</li></ul>');
    });

    it('shows a nested empty object as a JSON list, since the held input is decoded as arrays', function (): void {
        review_page_test_wp();
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['held' => [review_page_test_row(7, ['input' => '{"fields":{"x":{}}}'])]]);

        expect(review_page_test_render())->toContain('<li><code>x</code>: (empty) <strong>&rarr;</strong> []</li>');
    });

    it('shows a value that cannot be encoded as empty', function (): void {
        review_page_test_wp();
        Functions\when('wp_json_encode')->justReturn(false);
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['held' => [review_page_test_row(7, ['input' => json_encode(['fields' => ['x' => ['a']]])])]]);

        expect(review_page_test_render())->toContain('<li><code>x</code>: (empty) <strong>&rarr;</strong> (empty)</li>');
    });

    it('lists applied changes with who approved them and undo buttons', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['applied' => [
            review_page_test_row(10, ['id' => '10"><b>', 'reviewed_by' => '3', 'status' => 'applied']),
            review_page_test_row(11, ['reviewed_by' => null, 'status' => 'applied', 'target_ids' => null]),
        ]]);

        $html = review_page_test_render();

        expect($html)->toContain('<tbody><tr><td>10</td><td>Ann Admin</td><td>2026-10-07 12:00:00</td><td><code>uamswp/update-page</code></td><td><a href="https://example.test/wp-admin/post.php?post=41&action=edit">Clinic &lt;b&gt;Hours&lt;/b&gt;</a></td><td>Ann Admin</td><td style="white-space:nowrap">')
            ->and($html)->toContain('<tr><td>11</td><td>Ann Admin</td><td>2026-10-07 12:00:00</td><td><code>uamswp/update-page</code></td><td></td><td>(draft, no review needed)</td>')
            ->and($html)->toContain('<td style="white-space:nowrap"><form method="post" action="https://example.test/wp-admin/admin-post.php" style="display:inline"><input type="hidden" name="action" value="uamswp_mcp_change"><input type="hidden" name="op" value="undo"><input type="hidden" name="change_id" value="10">[nonce:uamswp_mcp_change_undo_10:_wpnonce:referer]<button type="submit" class="button">Undo</button></form> <form method="post" action="https://example.test/wp-admin/admin-post.php" style="display:inline"><input type="hidden" name="action" value="uamswp_mcp_change"><input type="hidden" name="op" value="undo_anyway"><input type="hidden" name="change_id" value="10">[nonce:uamswp_mcp_change_undo_anyway_10:_wpnonce:referer]<button type="submit" class="button-link">Undo anyway</button></form> </td></tr><tr><td>11</td>')
            ->and($html)->toContain('<h2>Waiting for review</h2><p>Nothing is waiting.</p>')
            ->and($html)->toContain('applied right away. Applied changes can be undone, except where the list below says why not.</p>');
    });

    it('shows the error on an applied change that failed part way, and nothing on the rest', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue(['applied' => [review_page_test_row(10, ['status' => 'applied', 'message' => 'Save <b>failed</b>']), review_page_test_row(11, ['status' => 'applied', 'message' => null])]]);

        $html = review_page_test_render();

        expect($html)->toContain('<p class="description" style="white-space:normal">A later step failed, so only part of this change may be saved: Save &lt;b&gt;failed&lt;/b&gt;</p></td></tr><tr><td>11</td>')
            ->and(substr_count($html, 'A later step failed'))->toBe(1);
    });

    it('says why a change can no longer be undone instead of offering undo', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        $calls = review_page_test_queue(
            ['applied' => [review_page_test_row(10, ['status' => 'applied']), review_page_test_row(11, ['status' => 'applied'])]],
            blocked: [10 => 'Values moved <b>since</b>.']
        );

        $html = review_page_test_render();

        expect($html)->toContain('<td style="white-space:nowrap"><span class="description" style="white-space:normal">Can no longer be undone. Values moved &lt;b&gt;since&lt;/b&gt;.</span></td></tr><tr><td>11</td>')
            ->and($html)->not->toContain('name="change_id" value="10"')
            ->and($html)->toContain('<input type="hidden" name="op" value="undo_anyway"><input type="hidden" name="change_id" value="11">')
            ->and($calls['undo_blocked'])->toBe([10, 11]);
    });

    it('lists closed changes from all three statuses, in that order', function (): void {
        review_page_test_wp();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('delete_transient')->justReturn(true);
        review_page_test_queue([
            'rejected' => [review_page_test_row(20, ['id' => '20"><b>', 'status' => 'rejected', 'message' => 'Not <b>now</b>'])],
            'undone' => [review_page_test_row(21, ['status' => 'undone', 'message' => null, 'target_ids' => null])],
            'failed' => [review_page_test_row(22, ['status' => 'failed', 'message' => 'Save failed'])],
        ]);

        $html = review_page_test_render();

        expect($html)->toContain('<tbody><tr><td>20</td><td>rejected</td><td>Ann Admin</td><td><code>uamswp/update-page</code></td><td><a href="https://example.test/wp-admin/post.php?post=41&action=edit">Clinic &lt;b&gt;Hours&lt;/b&gt;</a></td><td>Not &lt;b&gt;now&lt;/b&gt;</td></tr>')
            ->and($html)->toContain('<tr><td>21</td><td>undone</td><td>Ann Admin</td><td><code>uamswp/update-page</code></td><td></td><td></td></tr><tr><td>22</td><td>failed</td>')
            ->and(strpos($html, '<td>20</td>'))->toBeLessThan(strpos($html, '<td>21</td>'))
            ->and(strpos($html, '<td>21</td>'))->toBeLessThan(strpos($html, '<td>22</td>'))
            ->and($html)->toContain('<p>None yet.</p>');
    });
});
