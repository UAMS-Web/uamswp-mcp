<?php

/**
 * Admin\Gate_Page: Tools > UAMSWP MCP Gate, the Phase 0 gate for servers
 * without a command line. Step 1 (a form post) writes a twin of a provider;
 * step 2 (the next page load) compares it, deletes it unless kept, and stores
 * the result for display and in the audit log.
 *
 * Provider_Gate and Audit_Log::record() are replaced with Patchwork: the
 * writer, the compare and the log table belong to the Integration suite.
 * wp_die() and wp_safe_redirect() stubs throw, so the `exit` after a redirect
 * is never reached and a test reads what was stored before it.
 *
 * Mutation (#112): every mutant of the class is killed by this file or annotated at its line with the
 * reason it cannot be. Run as `pest tests/Unit/GatePageTest.php --mutate --path=admin/class-gate-page.php --no-cache`, naming the test
 * file: when a mutant child scans tests/Unit itself, Patchwork's stream wrapper fails on the directory
 * read (`readdir(): Argument #1 ... true given`), the child dies before any test, and every mutant is
 * scored as killed. The Unit suite kills them all; none depends on the Integration suite.
 *
 * A dropped (string) cast reaches esc_attr(), esc_html() or wp_strip_all_tags() as an int, null or
 * false. WordPress documents each as taking a string, and the stand-ins in
 * tests/Support/StrictEscapeStandIns.php refuse anything else, so that mutant is a TypeError here.
 *
 * Annotated, not killed: the ABSPATH guard (it runs as the file loads, before any test), and the '' defaults of reference_other and reference in
 * handle_write(), since absint() turns any non-numeric default into 0, as it does ''. The redirect
 * condition in finish() and the (array) cast on the stored skipped list are not equivalent: the
 * page reaches finish() without an error only on the page load, so tests call it directly there, and
 * a stored single value is one skipped entry.
 *
 * @see admin/class-gate-page.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Admin\Gate_Page;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Provider_Gate;

require_once dirname(__DIR__).'/Support/StrictEscapeStandIns.php';

// Plugin::boot() requires the admin classes by path in wp-admin; the autoloader only maps includes/.
require_once dirname(__DIR__, 2).'/admin/class-gate-page.php';

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

/** Thrown by the wp_die() and wp_safe_redirect() stubs, so a test stops where the page would. */
final class GatePageTestStop extends RuntimeException {}

/**
 * The state a test reads: transients by key, audit records, calls into the gate.
 */
final class GatePageTestState
{
    /** @var array<string, array{0: mixed, 1: int}> */
    public array $transients = [];

    /** @var list<array{0: string, 1: array<string, mixed>, 2: mixed, 3: float}> */
    public array $audit = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $post = [];
}

/**
 * WordPress functions the page uses, as plain stand-ins.
 *
 * @param  array<string, bool>  $caps  manage_options, create_providers, delete_providers
 * @param  array<int, object>  $posts  get_post() by ID
 */
function gate_page_test_wp(array $caps = [], bool $provider_type = true, array $posts = [], bool $doing_write = false): GatePageTestState
{
    $state = new GatePageTestState;
    $caps += ['manage_options' => true, 'create_providers' => true, 'delete_providers' => true];
    if (! defined('HOUR_IN_SECONDS')) {
        define('HOUR_IN_SECONDS', 3600);
        define('DAY_IN_SECONDS', 86400);
    }
    Functions\stubEscapeFunctions();
    strict_string_stand_ins();
    Functions\when('get_post_type_object')->alias(static fn ($type) => $type === 'provider' && $provider_type
        ? (object) ['cap' => (object) ['create_posts' => 'create_providers', 'delete_posts' => 'delete_providers']]
        : null);
    Functions\when('current_user_can')->alias(static fn ($cap) => $caps[$cap] ?? false);
    Functions\when('get_current_user_id')->justReturn(5);
    Functions\when('admin_url')->alias(static fn ($path = '') => 'https://example.test/wp-admin/'.$path);
    Functions\when('add_query_arg')->alias(static fn (array $args, string $url) => $url.'?'.http_build_query($args));
    Functions\when('wp_unslash')->returnArg();
    Functions\when('absint')->alias(static fn ($v) => abs((int) $v));
    Functions\when('wp_create_nonce')->alias(static fn ($action) => 'nonce-'.$action);
    Functions\when('current_time')->alias(static fn ($type) => $type === 'mysql' ? '2026-10-07 12:00:00' : 'WRONG');
    Functions\when('get_post_type')->alias(static fn ($id) => in_array($id, [41, 52], true) ? 'provider' : ($id === 60 ? 'page' : false));
    Functions\when('get_post')->alias(static fn ($id) => $posts[$id] ?? null);
    Functions\when('get_edit_post_link')->alias(static fn ($id, $context = 'display') => 'https://example.test/wp-admin/post.php?post='.$id.'&action=edit&context='.$context);
    Functions\when('set_transient')->alias(static function ($key, $value, $ttl) use ($state): bool {
        $state->transients[$key] = [$value, $ttl];

        return true;
    });
    Functions\when('get_transient')->alias(static fn ($key) => $state->transients[$key][0] ?? false);
    Functions\when('delete_transient')->alias(static function ($key) use ($state): bool {
        unset($state->transients[$key]);

        return true;
    });
    Functions\when('wp_die')->alias(static function ($message, $status = 500): void {
        throw new GatePageTestStop('die:'.$status.':'.$message);
    });
    Functions\when('wp_safe_redirect')->alias(static function ($url): void {
        throw new GatePageTestStop('redirect:'.$url);
    });
    Patchwork\redefine('doing_action', static fn ($hook = null): bool => $doing_write && $hook === 'admin_post_uamswp_mcp_gate');
    Patchwork\redefine([Audit_Log::class, 'record'], static function (string $ability, array $input, $result, float $seconds) use ($state): void {
        $state->audit[] = [$ability, $input, $result, $seconds];
    });

    return $state;
}

/**
 * Provider_Gate as the page sees it.
 *
 * @param  array{input?: array<string, mixed>, skipped?: list<string>}  $built
 * @param  array{diffs?: list<array<string, string>>, notes?: list<string>}  $compared
 */
function gate_page_test_gate(GatePageTestState $state, array $built = [], mixed $twin = 90, array $compared = [], mixed $removed = ['lists' => 2, 'rows' => 1]): void
{
    $built += ['input' => ['a' => 1, 'b' => 2, 'c' => 3], 'skipped' => []];
    $compared += ['diffs' => [], 'notes' => ['Compared 3 fields.']];
    // Not static: Patchwork binds an instance method's stand-in to the instance.
    Patchwork\redefine([Provider_Gate::class, 'build_input'], function (int $ref) use ($state, $built): array {
        $state->calls[] = 'build_input:'.$ref;

        return $built;
    });
    Patchwork\redefine([Provider_Gate::class, 'write_twin'], function (int $ref, array $input) use ($state, $twin) {
        $state->calls[] = 'write_twin:'.$ref.':'.implode(',', array_keys($input));

        return $twin;
    });
    Patchwork\redefine([Provider_Gate::class, 'compare'], function (int $ref, int $twin_id) use ($state, $compared): array {
        $state->calls[] = 'compare:'.$ref.':'.$twin_id;

        return $compared;
    });
    Patchwork\redefine([Provider_Gate::class, 'remove_twin'], static function (int $twin_id) use ($state, $removed) {
        $state->calls[] = 'remove_twin:'.$twin_id;

        return $removed;
    });
}

/** A draft twin as run_compare() requires it. */
function gate_page_test_twin(array $override = []): object
{
    return (object) ($override + ['post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'Smith, Ann (MCP twin)']);
}

/**
 * Run $callable, returning where it stopped.
 */
function gate_page_test_run(callable $callable, array $post = [], array $get = []): string
{
    [$before_post, $before_get] = [$_POST, $_GET];
    [$_POST, $_GET] = [$post, $get];

    try {
        $callable();

        return 'returned';
    } catch (GatePageTestStop $e) {
        return $e->getMessage();
    } finally {
        [$_POST, $_GET] = [$before_post, $before_get];
    }
}

function gate_page_test_render(): string
{
    ob_start();
    Gate_Page::render();

    return (string) ob_get_clean();
}

const GATE_PAGE_TEST_URL = 'https://example.test/wp-admin/tools.php?page=uamswp-mcp-gate';

describe('hooks and menu', function (): void {
    it('adds the page and its form handler', function (): void {
        Gate_Page::hooks();

        expect(has_action('admin_menu', [Gate_Page::class, 'menu']))->toBe(10)
            ->and(has_action('admin_post_uamswp_mcp_gate', [Gate_Page::class, 'handle_write']))->toBe(10)
            ->and([Gate_Page::SLUG, Gate_Page::ACTION, Gate_Page::ABILITY])->toBe(['uamswp-mcp-gate', 'uamswp_mcp_gate', 'uamswp/phase0-gate']);
    });

    it('adds the page under Tools only where providers exist, and runs step 2 on its load', function (): void {
        Functions\when('post_type_exists')->alias(static fn ($type) => $type === 'provider');
        Functions\expect('add_management_page')->once()->with('UAMSWP MCP Gate', 'UAMSWP MCP Gate', 'manage_options', 'uamswp-mcp-gate', [Gate_Page::class, 'render'])->andReturn('tools_page_uamswp-mcp-gate');

        Gate_Page::menu();

        expect(has_action('load-tools_page_uamswp-mcp-gate', [Gate_Page::class, 'on_load']))->toBe(10);
    });

    it('adds no page without providers', function (): void {
        Functions\when('post_type_exists')->justReturn(false);
        Functions\expect('add_management_page')->never();

        Gate_Page::menu();
    });
});

describe('step 1: write the twin', function (): void {
    it('refuses anyone who cannot manage options and create and delete providers', function (array $caps, bool $type): void {
        $state = gate_page_test_wp($caps, $type);
        gate_page_test_gate($state);
        Functions\expect('check_admin_referer')->never();

        expect(gate_page_test_run(Gate_Page::handle_write(...), ['reference' => '41']))->toBe('die:403:You need to be a site administrator who can create and delete providers.')
            ->and($state->calls)->toBe([]);
    })->with([
        'not an administrator' => [['manage_options' => false], true],
        'cannot create providers' => [['create_providers' => false], true],
        'cannot delete providers' => [['delete_providers' => false], true],
        'no provider type' => [[], false],
    ]);

    it('writes the twin and sends the browser to step 2', function (array $post, int $ref, bool $keep): void {
        $state = gate_page_test_wp();
        gate_page_test_gate($state, ['input' => ['a' => 1, 'b' => 2, 'c' => 3], 'skipped' => ['field x (deprecated)']]);
        Functions\expect('check_admin_referer')->once()->with('uamswp_mcp_gate');

        $stop = gate_page_test_run(Gate_Page::handle_write(...), $post);

        [$pending, $ttl] = $state->transients['uamswp_mcp_gate_pending_5'];
        expect($stop)->toBe('redirect:'.GATE_PAGE_TEST_URL.'&step=compare&_wpnonce=nonce-uamswp_mcp_gate_compare')
            ->and($state->calls)->toBe(['build_input:'.$ref, 'write_twin:'.$ref.':a,b,c'])
            ->and($ttl)->toBe(3600)
            ->and(array_keys($pending))->toBe(['reference', 'twin', 'keep', 'fields', 'skipped', 'seconds'])
            ->and([$pending['reference'], $pending['twin'], $pending['keep'], $pending['fields'], $pending['skipped']])->toBe([$ref, 90, $keep, 3, ['field x (deprecated)']])
            ->and($pending['seconds'])->toBeFloat()->toBeGreaterThanOrEqual(0.0)->toBeLessThan(5.0)
            ->and($state->audit)->toBe([]);
    })->with([
        'picked from the list' => [['reference' => '41'], 41, false],
        'typed ID wins' => [['reference' => '41', 'reference_other' => '52', 'keep' => '1'], 52, true],
        'empty typed ID' => [['reference' => '41', 'reference_other' => '', 'keep' => ''], 41, false],
    ]);

    it('records a missing or wrong reference and sends the browser back', function (array $post, int $ref): void {
        $state = gate_page_test_wp(doing_write: true);
        gate_page_test_gate($state);
        Functions\when('check_admin_referer')->justReturn(1);

        $stop = gate_page_test_run(Gate_Page::handle_write(...), $post);

        [$result, $ttl] = $state->transients['uamswp_mcp_gate_result_5'];
        expect($stop)->toBe('redirect:'.GATE_PAGE_TEST_URL)
            ->and($state->calls)->toBe([])
            ->and($ttl)->toBe(86400)
            ->and($result)->toBe(['reference' => $ref, 'twin' => 0, 'passed' => false, 'error' => 'Pick a provider, or enter a provider ID.', 'diffs' => [], 'notes' => [], 'time' => '2026-10-07 12:00:00'])
            ->and($state->audit[0][0])->toBe('uamswp/phase0-gate')
            ->and($state->audit[0][1])->toBe(['reference' => $ref])
            ->and($state->audit[0][2]->get_error_code())->toBe('uamswp_gate')
            ->and($state->audit[0][2]->get_error_message())->toBe('Pick a provider, or enter a provider ID.')
            ->and($state->audit[0][3])->toBe(0.0);
    })->with([
        'nothing picked' => [[], 0],
        'not a provider' => [['reference_other' => '60'], 60],
        'no such post' => [['reference' => '99'], 99],
    ]);

    it('records a twin the writer could not save, with its error data when there is some', function (mixed $data, string $error): void {
        $state = gate_page_test_wp(doing_write: true);
        gate_page_test_gate($state, twin: new WP_Error('uamswp_invalid', 'Validation failed.', $data));
        Functions\when('check_admin_referer')->justReturn(1);

        $stop = gate_page_test_run(Gate_Page::handle_write(...), ['reference' => '41']);

        [$result] = $state->transients['uamswp_mcp_gate_result_5'];
        expect($stop)->toBe('redirect:'.GATE_PAGE_TEST_URL)
            ->and($result['error'])->toBe($error)
            ->and($result['twin'])->toBe(0)
            ->and($state->audit[0][3])->toBeGreaterThanOrEqual(0.0)->toBeLessThan(5.0)
            ->and($state->audit[0][2]->get_error_message())->toBe($error);
    })->with([
        'with data' => [['errors' => [['field' => 'x']]], 'The writer could not save the twin: {"errors":[{"field":"x"}]}'],
        'without data' => ['', 'The writer could not save the twin: Validation failed.'],
    ]);

    it('stores an error without redirecting when not handling the form post', function (array $post, mixed $twin, string $error): void {
        $state = gate_page_test_wp(doing_write: false);
        gate_page_test_gate($state, twin: $twin);
        Functions\when('check_admin_referer')->justReturn(1);

        expect(gate_page_test_run(Gate_Page::handle_write(...), $post))->toBe('returned')
            ->and($state->transients['uamswp_mcp_gate_result_5'][0]['error'])->toBe($error)
            ->and(isset($state->transients['uamswp_mcp_gate_pending_5']))->toBeFalse();
    })->with([
        'no reference' => [[], 90, 'Pick a provider, or enter a provider ID.'],
        'writer error' => [['reference' => '41'], new WP_Error('x', 'Nope.'), 'The writer could not save the twin: Nope.'],
    ]);
});

describe('step 2: compare', function (): void {
    it('runs only for step=compare, and only for those allowed', function (array $get, array $caps): void {
        $state = gate_page_test_wp($caps);
        Functions\expect('check_admin_referer')->never();

        expect(gate_page_test_run(Gate_Page::on_load(...), [], $get))->toBe('returned')
            ->and($state->transients)->toBe([]);
    })->with([
        'no step' => [[], []],
        'another step' => [['step' => 'write'], []],
        'not allowed' => [['step' => 'compare'], ['manage_options' => false]],
    ]);

    it('compares, deletes the twin, stores a pass, and reloads the page', function (): void {
        $state = gate_page_test_wp(posts: [90 => gate_page_test_twin()]);
        gate_page_test_gate($state, compared: ['diffs' => [], 'notes' => ['Compared 3 fields.', 'FacetWP not compared.']]);
        Functions\expect('check_admin_referer')->once()->with('uamswp_mcp_gate_compare');
        $state->transients['uamswp_mcp_gate_pending_5'] = [['reference' => '41', 'twin' => '90', 'keep' => false, 'fields' => '3', 'skipped' => ['x', 'y'], 'seconds' => 1.5], 3600];

        $stop = gate_page_test_run(Gate_Page::on_load(...), [], ['step' => 'compare']);

        [$result, $ttl] = $state->transients['uamswp_mcp_gate_result_5'];
        expect($stop)->toBe('redirect:'.GATE_PAGE_TEST_URL)
            ->and(isset($state->transients['uamswp_mcp_gate_pending_5']))->toBeFalse()
            ->and($state->calls)->toBe(['compare:41:90', 'remove_twin:90'])
            ->and($ttl)->toBe(86400)
            ->and($result)->toBe([
                'reference' => 41,
                'twin' => 90,
                'passed' => true,
                'error' => '',
                'diffs' => [],
                'notes' => ['Skipped x.', 'Skipped y.', 'Twin #90 written with 3 fields.', 'Compared 3 fields.', 'FacetWP not compared.', 'Twin deleted, and taken out of 2 list(s) and 1 table row(s).'],
                'time' => '2026-10-07 12:00:00',
            ])
            ->and($state->audit[0][0])->toBe('uamswp/phase0-gate')
            ->and($state->audit[0][1])->toBe(['reference' => 41])
            ->and($state->audit[0][2])->toBe(['message' => 'Phase 0 gate PASSED.'])
            ->and($state->audit[0][3])->toBeGreaterThanOrEqual(1.5)->toBeLessThan(6.5);
    });

    it('stores a failure with its differences', function (): void {
        $state = gate_page_test_wp(posts: [90 => gate_page_test_twin()]);
        $diffs = [['what' => 'physician_npi', 'reference' => '123', 'twin' => ''], ['what' => 'terms', 'reference' => 'a', 'twin' => 'b']];
        gate_page_test_gate($state, compared: ['diffs' => $diffs, 'notes' => []]);
        Functions\when('check_admin_referer')->justReturn(1);
        $state->transients['uamswp_mcp_gate_pending_5'] = [['reference' => 41, 'twin' => 90, 'keep' => false, 'fields' => 3, 'skipped' => [], 'seconds' => 0.0], 3600];

        gate_page_test_run(Gate_Page::on_load(...), [], ['step' => 'compare']);

        [$result] = $state->transients['uamswp_mcp_gate_result_5'];
        expect($result['passed'])->toBeFalse()
            ->and($result['diffs'])->toBe($diffs)
            ->and($result['error'])->toBe('')
            ->and($state->audit[0][2]->get_error_message())->toBe('2 difference(s). Phase 0 gate FAILED.');
    });

    it('lists a skipped field stored as one value rather than a list', function (): void {
        // run_compare() reads the stored skipped list as an array: a single value is one entry, not a TypeError.
        $state = gate_page_test_wp(posts: [90 => gate_page_test_twin()]);
        gate_page_test_gate($state);
        Functions\when('check_admin_referer')->justReturn(1);
        $state->transients['uamswp_mcp_gate_pending_5'] = [['reference' => 41, 'twin' => 90, 'keep' => false, 'fields' => 3, 'skipped' => 'field x (deprecated)', 'seconds' => 0.0], 3600];

        gate_page_test_run(Gate_Page::on_load(...), [], ['step' => 'compare']);

        expect($state->transients['uamswp_mcp_gate_result_5'][0]['notes'][0])->toBe('Skipped field x (deprecated).');
    });

    it('does not redirect for a result without an error, even inside the form post', function (): void {
        // The redirect is for an error found while handling the form post. finish() is private and the page
        // reaches it without an error only on the page load, so the call is made directly to pin the condition.
        $state = gate_page_test_wp(doing_write: true);
        $finish = new ReflectionMethod(Gate_Page::class, 'finish');

        $returned = true;
        try {
            $finish->invoke(null, 41, [], 90, 1.0, ['Compared 3 fields.']);
        } catch (GatePageTestStop $stop) {
            $returned = $stop->getMessage();
        }

        expect($returned)->toBeTrue()
            ->and($state->transients['uamswp_mcp_gate_result_5'][0]['passed'])->toBeTrue()
            ->and($state->transients['uamswp_mcp_gate_result_5'][0]['error'])->toBe('');
    });

    it('keeps the twin when asked, or reports that it could not be removed', function (bool $keep, mixed $removed, string $note, array $calls): void {
        $state = gate_page_test_wp(posts: [90 => gate_page_test_twin()]);
        gate_page_test_gate($state, removed: $removed);
        Functions\when('check_admin_referer')->justReturn(1);
        $state->transients['uamswp_mcp_gate_pending_5'] = [['reference' => 41, 'twin' => 90, 'keep' => $keep, 'fields' => 3, 'skipped' => [], 'seconds' => 0.0], 3600];

        gate_page_test_run(Gate_Page::on_load(...), [], ['step' => 'compare']);

        expect(array_slice($state->transients['uamswp_mcp_gate_result_5'][0]['notes'], -1))->toBe([$note])
            ->and($state->calls)->toBe($calls);
    })->with([
        'kept' => [true, null, 'Twin kept as a draft: https://example.test/wp-admin/post.php?post=90&action=edit&context=raw', ['compare:41:90']],
        'not removed' => [false, new WP_Error('x', 'The twin could not be deleted.'), 'The twin could not be deleted.', ['compare:41:90', 'remove_twin:90']],
    ]);

    it('compares nothing when the twin is no longer a draft twin', function (?object $twin): void {
        $state = gate_page_test_wp(posts: $twin ? [90 => $twin] : []);
        gate_page_test_gate($state);
        Functions\when('check_admin_referer')->justReturn(1);
        $state->transients['uamswp_mcp_gate_pending_5'] = [['reference' => 41, 'twin' => 90, 'keep' => false, 'fields' => 3, 'skipped' => [], 'seconds' => 2.25], 3600];

        $stop = gate_page_test_run(Gate_Page::on_load(...), [], ['step' => 'compare']);

        [$result] = $state->transients['uamswp_mcp_gate_result_5'];
        expect($stop)->toBe('redirect:'.GATE_PAGE_TEST_URL)
            ->and($state->calls)->toBe([])
            ->and($result['error'])->toBe('The twin #90 is no longer a draft twin; nothing compared.')
            ->and($result['twin'])->toBe(90)
            ->and($result['notes'])->toBe([])
            ->and($state->audit[0][3])->toBe(2.25);
    })->with([
        'gone' => [null],
        'not a provider' => [gate_page_test_twin(['post_type' => 'page'])],
        'published' => [gate_page_test_twin(['post_status' => 'publish'])],
        'not a twin title' => [gate_page_test_twin(['post_title' => 'Smith, Ann'])],
    ]);

    it('does nothing on a reload after the compare, or when step 1 expired', function (): void {
        $state = gate_page_test_wp();
        gate_page_test_gate($state);
        Functions\when('check_admin_referer')->justReturn(1);

        expect(gate_page_test_run(Gate_Page::on_load(...), [], ['step' => 'compare']))->toBe('redirect:'.GATE_PAGE_TEST_URL)
            ->and($state->calls)->toBe([])
            ->and($state->audit)->toBe([])
            ->and($state->transients)->toBe([]);
    });
});

describe('render', function (): void {
    it('turns away anyone not allowed to run it', function (): void {
        gate_page_test_wp(['manage_options' => false]);
        Functions\expect('get_posts')->never();

        expect(gate_page_test_render())->toBe('<div class="wrap"><h1>UAMSWP MCP Gate</h1><p>You need to be a site administrator who can create and delete providers.</p></div>');
    });

    it('offers the 10 most recently created providers and the form', function (): void {
        gate_page_test_wp();
        Functions\expect('get_posts')->once()->with(['post_type' => 'provider', 'post_status' => 'publish', 'posts_per_page' => 10, 'orderby' => 'ID', 'order' => 'DESC'])->andReturn([
            (object) ['ID' => 52, 'post_title' => 'Lee, <b>Bo</b>'],
            (object) ['ID' => '41"><b>', 'post_title' => 'Smith, Ann'],
        ]);
        Functions\when('get_the_date')->alias(static fn ($format, $post) => $format === 'Y-m-d' ? '2026-0'.($post->ID === 52 ? '9' : '8').'-01' : 'WRONG');
        Functions\when('wp_nonce_field')->alias(static function ($action): void {
            echo '[nonce:'.$action.']';
        });
        Functions\when('submit_button')->alias(static function ($text): void {
            echo '[submit:'.$text.']';
        });

        $html = gate_page_test_render();

        expect($html)->toContain('<form method="post" action="https://example.test/wp-admin/admin-post.php">')
            ->and($html)->toContain('<input type="hidden" name="action" value="uamswp_mcp_gate">')
            ->and($html)->toContain('[nonce:uamswp_mcp_gate]')
            ->and($html)->toContain('<option value="52">#52 Lee, &lt;b&gt;Bo&lt;/b&gt; (2026-09-01)</option>')
            ->and($html)->toContain('<option value="41">#41 Smith, Ann (2026-08-01)</option>')
            ->and($html)->toContain('[submit:Run gate]')
            ->and(str_contains($html, 'notice'))->toBeFalse();
    });

    it('lists a provider whose creation date cannot be read with an empty date', function (): void {
        gate_page_test_wp();
        Functions\when('get_posts')->justReturn([(object) ['ID' => 52, 'post_title' => 'Lee, Bo']]);
        Functions\when('get_the_date')->justReturn(false);
        Functions\when('wp_nonce_field')->justReturn('');
        Functions\when('submit_button')->justReturn('');

        expect(gate_page_test_render())->toContain('<option value="52">#52 Lee, Bo ()</option>');
    });

    it('stops on stored differences that are not a list, rather than leaving them out', function (): void {
        $state = gate_page_test_wp();
        $state->transients['uamswp_mcp_gate_result_5'] = [['reference' => 41, 'twin' => 90, 'passed' => false, 'diffs' => 'not a list', 'notes' => [], 'time' => 't', 'error' => ''], 86400];
        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_the_title')->justReturn('Smith, Ann');

        $level = ob_get_level();
        try {
            expect(gate_page_test_render(...))->toThrow(TypeError::class, 'Expected an array, string given');
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    });

    it('reads a stored difference row that is null as an undefined key and carries on', function (): void {
        $state = gate_page_test_wp();
        $state->transients['uamswp_mcp_gate_result_5'] = [['reference' => 41, 'twin' => 90, 'passed' => false, 'diffs' => [null], 'notes' => [], 'time' => 't', 'error' => ''], 86400];
        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_the_title')->justReturn('Smith, Ann');
        Functions\when('wp_nonce_field')->justReturn('');
        Functions\when('submit_button')->justReturn('');

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            $html = gate_page_test_render();
        } finally {
            restore_error_handler();
        }

        expect($warnings[0] ?? null)->toBe([E_WARNING, 'Undefined array key "what"'])
            ->and($html)->toContain('<tr><td><code></code></td>');
    });

    it('stops on stored notes that are not a list, rather than leaving them out', function (): void {
        $state = gate_page_test_wp();
        $state->transients['uamswp_mcp_gate_result_5'] = [['reference' => 41, 'twin' => 90, 'passed' => true, 'diffs' => [], 'notes' => 'not a list', 'time' => 't', 'error' => ''], 86400];
        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_the_title')->justReturn('Smith, Ann');

        $level = ob_get_level();
        try {
            expect(gate_page_test_render(...))->toThrow(TypeError::class, 'Expected an array, string given');
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    });

    it('shows a stored pass, error, or failure with its differences and notes', function (array $result, array $expected, array $absent): void {
        $state = gate_page_test_wp();
        $state->transients['uamswp_mcp_gate_result_5'] = [$result + ['reference' => '41"><b>', 'twin' => 90, 'diffs' => [], 'notes' => [], 'time' => '2026-10-07 12:00:00', 'error' => ''], 86400];
        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_the_title')->alias(static fn ($id) => $id === 41 ? 'Smith, <i>Ann</i>' : 'WRONG');
        Functions\when('wp_nonce_field')->justReturn('');
        Functions\when('submit_button')->justReturn('');

        $html = preg_replace('/\s+/', ' ', gate_page_test_render());

        foreach ($expected as $text) {
            expect($html)->toContain($text);
        }
        foreach ($absent as $text) {
            expect(str_contains($html, $text))->toBeFalse();
        }
    })->with([
        'passed' => [
            ['passed' => true, 'notes' => ['Twin #90 written with 3 fields.', 'Twin <deleted>.']],
            ['<div class="notice notice-success inline" style="padding:8px 12px">', '<strong>PASSED</strong> for #41 Smith, &lt;i&gt;Ann&lt;/i&gt; <span style="color:#666">(2026-10-07 12:00:00)</span></p>', '<p>No differences.</p>', '<ul style="list-style:disc;margin-left:20px"> <li>Twin #90 written with 3 fields.</li> <li>Twin &lt;deleted&gt;.</li> </ul>'],
            ['FAILED', '<table class="widefat'],
        ],
        'error' => [
            ['passed' => false, 'error' => 'Pick a <b>provider</b>.'],
            ['<div class="notice notice-error inline"', '<strong>FAILED</strong> for #41', '<p>Pick a &lt;b&gt;provider&lt;/b&gt;.</p>'],
            ['No differences', 'difference(s):', '<ul style="list-style', '<table class="widefat'],
        ],
        'failed' => [
            ['passed' => false, 'diffs' => [['what' => 'physician_npi', 'reference' => '1<2', 'twin' => ''], ['what' => 'terms', 'reference' => 'a', 'twin' => 'b']]],
            ['<strong>FAILED</strong>', '<p>2 difference(s):</p>', '<tr><td><code>physician_npi</code></td><td>1&lt;2</td><td></td></tr>', '<tr><td><code>terms</code></td><td>a</td><td>b</td></tr>', '<thead><tr><th>What</th><th>Original</th><th>Copy made by the plugin</th></tr></thead>'],
            ['No differences', 'PASSED', '<ul style="list-style'],
        ],
    ]);
});
