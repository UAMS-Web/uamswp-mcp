<?php

/**
 * Admin\Settings: the settings screen that decides who may use the tools and
 * how often, and the "AI-assisted" label on list screens.
 *
 * Mutation (#112): every mutant of the class is killed by this file or annotated at its line with the
 * reason it cannot be. Run as `pest tests/Unit/SettingsTest.php --mutate --path=admin/class-settings.php --no-cache`, naming the test
 * file: when a mutant child scans tests/Unit itself, Patchwork's stream wrapper fails on the directory
 * read (`readdir(): Argument #1 ... true given`), the child dies before any test, and every mutant is
 * scored as killed. The Unit suite kills them all; none depends on the Integration suite.
 *
 * A dropped (string) cast reaches esc_attr(), esc_html() or wp_strip_all_tags() as an int, null or
 * false. WordPress documents each as taking a string, and the stand-ins in
 * tests/Support/StrictEscapeStandIns.php refuse anything else, so that mutant is a TypeError here.
 *
 * The ABSPATH guard runs as the file loads, before any test, and is annotated.
 *
 * @see admin/class-settings.php
 */

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Admin\Settings;
use UAMSWP\MCP\Plugin;

require_once dirname(__DIR__).'/Support/StrictEscapeStandIns.php';

// Plugin::boot() requires the admin classes by path in wp-admin; the autoloader only maps includes/.
require_once dirname(__DIR__, 2).'/admin/class-settings.php';

/**
 * The settings Plugin::settings() returns: $saved over the defaults.
 *
 * @param  array<string, mixed>  $saved
 */
function settings_test_saved(array $saved): void
{
    Functions\when('get_option')->alias(static fn ($name, $default = false) => $name === Plugin::OPTION ? $saved : $default);
}

/**
 * A wpdb stand-in for Audit_Log::recent(), returning $rows.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function settings_test_audit_rows(array $rows): object
{
    $wpdb = new class($rows)
    {
        public string $prefix = 'wp_';

        /** @var list<string> */
        public array $queries = [];

        /** @param list<array<string, mixed>> $rows */
        public function __construct(private array $rows) {}

        public function prepare(string $sql, mixed ...$args): string
        {
            return vsprintf(str_replace('%d', '%d', $sql), $args);
        }

        /** @return list<array<string, mixed>> */
        public function get_results(string $sql, mixed $output = null): array
        {
            $this->queries[] = $sql;

            return $this->rows;
        }
    };
    $GLOBALS['wpdb'] = $wpdb;

    return $wpdb;
}

/**
 * Stubs for everything render() calls, with $can for manage_options.
 */
function settings_test_render_stubs(bool $can = true, bool $providers = true, bool $users = true): void
{
    Functions\stubEscapeFunctions();
    strict_string_stand_ins();
    Functions\when('current_user_can')->alias(static fn ($cap) => $cap === 'manage_options' ? $can : false);
    Functions\when('rest_url')->alias(static fn ($path) => 'https://example.test/wp-json/'.$path);
    Functions\when('settings_fields')->alias(static function ($group): void {
        echo '[fields:'.$group.']';
    });
    Functions\when('checked')->alias(static function ($on): void {
        echo $on ? " checked='checked'" : '';
    });
    Functions\when('submit_button')->alias(static function (): void {
        echo '[submit]';
    });
    Functions\when('post_type_exists')->alias(static fn ($type) => $providers && $type === 'provider');
    // Find-a-Doc's provider type maps edit_posts to its own capability, as doc_editor holds it.
    Functions\when('get_post_type_object')->alias(static fn ($type) => $providers && $type === 'provider' ? (object) ['cap' => (object) ['edit_posts' => 'edit_physicians']] : null);
    Functions\when('get_userdata')->alias(static fn ($id) => $id === 12 ? (object) ['user_login' => 'dee'] : false);
    // Strict about types: the screen casts IDs from the database before passing them on.
    Functions\when('get_the_author_meta')->alias(static fn ($field, $user) => $field === 'user_login' && is_int($user) ? 'login'.$user : 'NOT-AN-INT');
    // Registry::active_categories() boots the plugin, which is not what is under test here.
    Patchwork\redefine([Registry::class, 'active_categories'], static fn (): array => ['uamswp-discovery', 'uamswp-content']);
    Functions\when('get_edit_post_link')->alias(static fn ($id) => is_int($id) ? 'https://example.test/wp-admin/post.php?post='.$id.'&action=edit' : 'NOT-AN-INT');
    if (! $users) {
        return;
    }
    Functions\when('get_users')->justReturn([
        (object) ['ID' => 7, 'display_name' => 'Ann Editor', 'user_login' => 'ann', 'roles' => ['editor', 'doc_editor']],
        (object) ['ID' => 9, 'display_name' => 'Bo Author', 'user_login' => 'bo', 'roles' => ['author']],
    ]);
}

function settings_test_render(): string
{
    ob_start();
    Settings::render();

    return (string) ob_get_clean();
}

beforeEach(function (): void {
    if (! defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }
    $this->wpdb = $GLOBALS['wpdb'] ?? null;
});

afterEach(function (): void {
    $GLOBALS['wpdb'] = $this->wpdb;
});

describe('hooks', function (): void {
    it('adds the settings page, its option, and the list-screen label', function (): void {
        Settings::hooks();

        expect(has_action('admin_menu', [Settings::class, 'menu']))->toBe(10)
            ->and(has_action('admin_init', [Settings::class, 'register']))->toBe(10)
            ->and(has_filter('manage_pages_columns', [Settings::class, 'origin_column']))->toBe(10)
            ->and(has_filter('manage_posts_columns', [Settings::class, 'origin_column']))->toBe(10)
            ->and(has_action('manage_pages_custom_column', [Settings::class, 'origin_cell']))->toBe(10)
            ->and(has_action('manage_posts_custom_column', [Settings::class, 'origin_cell']))->toBe(10)
            ->and(has_filter('post_class', [Settings::class, 'origin_row_class']))->toBe(10)
            ->and(has_action('admin_head-edit.php', [Settings::class, 'origin_row_style']))->toBe(10);
    });

    it('passes the column cell and row class callbacks every argument they read', function (): void {
        Actions\expectAdded('manage_pages_custom_column')->once()->with([Settings::class, 'origin_cell'], 10, 2);
        Actions\expectAdded('manage_posts_custom_column')->once()->with([Settings::class, 'origin_cell'], 10, 2);
        Filters\expectAdded('post_class')->once()->with([Settings::class, 'origin_row_class'], 10, 3);
        Actions\expectAdded('admin_menu')->once();
        Actions\expectAdded('admin_init')->once();
        Actions\expectAdded('admin_head-edit.php')->once();
        Filters\expectAdded('manage_pages_columns')->once();
        Filters\expectAdded('manage_posts_columns')->once();

        Settings::hooks();
    });

    it('puts the page under Settings for people who manage options', function (): void {
        Functions\expect('add_options_page')->once()->with('UAMSWP MCP', 'UAMSWP MCP', 'manage_options', 'uamswp-mcp', [Settings::class, 'render']);

        Settings::menu();
    });

    it('registers the option with its sanitizer and defaults', function (): void {
        Functions\expect('register_setting')->once()->with('uamswp_mcp', Plugin::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [Settings::class, 'sanitize'],
            'default' => Plugin::default_settings(),
        ]);

        Settings::register();
    });
});

describe('sanitize', function (): void {
    it('falls back to the defaults for anything that is not an array', function (mixed $in): void {
        expect(Settings::sanitize($in))->toBe(Plugin::default_settings());
    })->with(['null' => null, 'string' => 'x', 'number' => 5, 'empty array' => [[]]]);

    it('keeps allowed users as a list of nonzero integer IDs', function (): void {
        $out = Settings::sanitize(['allowed_users' => ['7', 0, 'abc', '9', -3, '']]);

        expect($out['allowed_users'])->toBe([7, 9, -3]);
    });

    it('takes a single allowed user that is not in a list', function (): void {
        expect(Settings::sanitize(['allowed_users' => '12'])['allowed_users'])->toBe([12]);
    });

    it('keeps only known categories, in the registry order', function (): void {
        $out = Settings::sanitize(['enabled_categories' => ['uamswp-people', 'evil', 'uamswp-discovery', 'uamswp-people']]);

        expect($out['enabled_categories'])->toBe(['uamswp-discovery', 'uamswp-people']);
    });

    it('takes a single category that is not in a list', function (): void {
        expect(Settings::sanitize(['enabled_categories' => 'uamswp-kb'])['enabled_categories'])->toBe(['uamswp-kb']);
    });

    it('reads a category that is itself an array as "Array", with one warning at user level', function (): void {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            $out = Settings::sanitize(['enabled_categories' => [['x']]]);
        } finally {
            restore_error_handler();
        }

        expect($out['enabled_categories'])->toBe([])
            ->and($warnings)->toBe([[E_USER_WARNING, 'Array to string conversion']]);
    });

    it('keeps rate limits at zero or more, and retention at a week or more', function (): void {
        $out = Settings::sanitize([
            'rate_limit_reads' => '-5',
            'rate_limit_writes' => '-1',
            'audit_retention' => '6',
        ]);

        expect($out['rate_limit_reads'])->toBe(0)
            ->and($out['rate_limit_writes'])->toBe(0)
            ->and($out['audit_retention'])->toBe(7);
    });

    it('keeps rate limits and retention at their floors exactly', function (): void {
        $out = Settings::sanitize(['rate_limit_reads' => 0, 'rate_limit_writes' => 0, 'audit_retention' => 7]);

        expect([$out['rate_limit_reads'], $out['rate_limit_writes'], $out['audit_retention']])->toBe([0, 0, 7]);
    });

    it('saves submitted numbers as integers', function (): void {
        $out = Settings::sanitize(['rate_limit_reads' => '45', 'rate_limit_writes' => '3.9', 'audit_retention' => '30']);

        expect([$out['rate_limit_reads'], $out['rate_limit_writes'], $out['audit_retention']])->toBe([45, 3, 30]);
    });

    it('uses the default for a number that was not submitted', function (): void {
        $out = Settings::sanitize(['allowed_users' => [1]]);

        expect([$out['rate_limit_reads'], $out['rate_limit_writes'], $out['audit_retention']])->toBe([120, 20, 180]);
    });

    it('turns the Brand organization switch into a boolean', function (mixed $in, bool $on): void {
        expect(Settings::sanitize(['brandorg_editable' => $in])['brandorg_editable'])->toBe($on);
    })->with([
        'checked' => ['1', true],
        'unchecked' => ['', false],
        'zero' => ['0', false],
    ]);

    it('keeps allowed users the page did not list, and drops listed ones left unticked', function (): void {
        settings_test_saved(['allowed_users' => [5, 9, 12, '30']]);

        // Listed: 7 and 9. Ticked: 7. So 9 goes; 5, 12 and 30 were not listed and stay.
        $out = Settings::sanitize(['allowed_users' => ['7'], 'shown_users' => '7,9']);

        expect($out['allowed_users'])->toBe([7, 5, 12, 30]);
    });

    it('keeps every saved user when the page listed no one', function (): void {
        settings_test_saved(['allowed_users' => [5]]);

        expect(Settings::sanitize(['shown_users' => ''])['allowed_users'])->toBe([5]);
    });

    it('does not list a user twice when a kept user is also ticked', function (): void {
        settings_test_saved(['allowed_users' => [5, 12]]);

        expect(Settings::sanitize(['allowed_users' => [5, 7], 'shown_users' => '7'])['allowed_users'])->toBe([5, 7, 12]);
    });

    it('takes the given list as final without the page\'s list of shown users', function (): void {
        settings_test_saved(['allowed_users' => [5, 9]]);

        // As from code or WP-CLI: what is given is the whole allowlist.
        expect(Settings::sanitize(['allowed_users' => [7]])['allowed_users'])->toBe([7]);
    });

    it('returns only the known keys, in the default order', function (): void {
        $out = Settings::sanitize(['evil' => 'x', 'allowed_users' => [1], 'brandorg_editable' => '1']);

        expect(array_keys($out))->toBe(array_keys(Plugin::default_settings()))
            ->and($out['brandorg_editable'])->toBeTrue();
    });
});

describe('render', function (): void {
    it('prints nothing for someone who cannot manage options', function (): void {
        settings_test_render_stubs(can: false);
        Functions\expect('get_users')->never();

        expect(settings_test_render())->toBe('');
    });

    it('shows the endpoint, the option group and the save button', function (): void {
        settings_test_render_stubs();
        settings_test_saved([]);
        settings_test_audit_rows([]);

        $html = settings_test_render();

        expect($html)->toContain('<code>https://example.test/wp-json/mcp/uamswp</code>')
            ->and($html)->toContain('[fields:uamswp_mcp]')
            ->and($html)->toContain('[submit]')
            ->and($html)->toContain('<form method="post" action="options.php">');
    });

    it('lists people who can edit posts or providers, checked when they are allowed', function (): void {
        settings_test_render_stubs(users: false);
        settings_test_saved(['allowed_users' => [9]]);
        settings_test_audit_rows([]);
        Functions\expect('get_users')->once()->with(['capability__in' => ['edit_posts', 'edit_physicians'], 'orderby' => 'display_name', 'number' => 500])->andReturn([
            (object) ['ID' => 7, 'display_name' => 'Ann Editor', 'user_login' => 'ann', 'roles' => ['editor', 'doc_editor']],
            (object) ['ID' => 9, 'display_name' => 'Bo Author', 'user_login' => 'bo', 'roles' => ['author']],
        ]);

        $html = settings_test_render();

        expect($html)->toContain('name="uamswp_mcp_settings[allowed_users][]" value="7" > Ann Editor (ann, editor, doc_editor)</label>')
            ->and($html)->toContain('name="uamswp_mcp_settings[allowed_users][]" value="9"  checked=\'checked\'> Bo Author (bo, author)</label>');
    });

    it('lists people who can edit posts where there are no providers', function (): void {
        settings_test_render_stubs(providers: false, users: false);
        settings_test_saved([]);
        settings_test_audit_rows([]);
        Functions\expect('get_users')->once()->with(['capability__in' => ['edit_posts'], 'orderby' => 'display_name', 'number' => 500])->andReturn([]);

        expect(settings_test_render())->toContain('[shown_users]" value="">');
    });

    it('asks for edit_posts once when the provider type uses it too', function (): void {
        settings_test_render_stubs(users: false);
        settings_test_saved([]);
        settings_test_audit_rows([]);
        Functions\when('get_post_type_object')->justReturn((object) ['cap' => (object) ['edit_posts' => 'edit_posts']]);
        Functions\expect('get_users')->once()->with(['capability__in' => ['edit_posts'], 'orderby' => 'display_name', 'number' => 500])->andReturn([]);

        settings_test_render();
    });

    it('sends the IDs it listed, so a save changes only those', function (): void {
        settings_test_render_stubs();
        settings_test_saved([]);
        settings_test_audit_rows([]);

        expect(settings_test_render())->toContain('<input type="hidden" name="uamswp_mcp_settings[shown_users]" value="7,9">');
    });

    it('names allowed users it does not list, and says a save keeps them', function (): void {
        settings_test_render_stubs();
        settings_test_saved(['allowed_users' => [9, 12, 40, '7']]);
        settings_test_audit_rows([]);

        // 9 is listed; 7 is listed too (saved as a string); 12 is a user the list leaves out; 40 no longer exists.
        expect(settings_test_render())->toContain('<p class="description">Also allowed, not listed above: dee, #40. Saving keeps them.</p>');
    });

    it('says nothing more when every allowed user is listed', function (): void {
        settings_test_render_stubs();
        settings_test_saved(['allowed_users' => [9]]);
        settings_test_audit_rows([]);

        expect(settings_test_render())->not->toContain('Also allowed');
    });

    it('checks every category when none are chosen, and marks which are live', function (): void {
        settings_test_render_stubs();
        settings_test_saved([]);
        settings_test_audit_rows([]);

        $html = settings_test_render();

        foreach (['uamswp-discovery', 'uamswp-content', 'uamswp-kb', 'uamswp-clinical', 'uamswp-people'] as $slug) {
            expect($html)->toContain('[enabled_categories][]" value="'.$slug.'"  checked=\'checked\'>');
        }
        expect($html)->toContain('UAMS Discovery <span style="color:#2e7d32">(live)</span>')
            ->and($html)->toContain('UAMS Knowledge Base <span style="color:#888">(integration not detected)</span>');
    });

    it('checks only the chosen categories', function (): void {
        settings_test_render_stubs();
        settings_test_saved(['enabled_categories' => ['uamswp-content']]);
        settings_test_audit_rows([]);

        $html = settings_test_render();

        expect($html)->toContain('value="uamswp-content"  checked=\'checked\'>')
            ->and($html)->toContain('value="uamswp-discovery" >');
    });

    it('prints saved numbers as integers, whatever was stored', function (): void {
        settings_test_render_stubs();
        settings_test_saved(['rate_limit_reads' => '"><b>x', 'rate_limit_writes' => '7 per minute', 'audit_retention' => '30.5']);
        settings_test_audit_rows([]);

        $html = settings_test_render();

        expect($html)->toContain('name="uamswp_mcp_settings[rate_limit_reads]" value="0"')
            ->and($html)->toContain('name="uamswp_mcp_settings[rate_limit_writes]" value="7"')
            ->and($html)->toContain('name="uamswp_mcp_settings[audit_retention]" value="30"')
            ->and(str_contains($html, '<b>x'))->toBeFalse();
    });

    it('prints user IDs as integers', function (): void {
        settings_test_render_stubs(users: false);
        settings_test_saved([]);
        settings_test_audit_rows([]);
        Functions\when('get_users')->justReturn([(object) ['ID' => '8"><b>', 'display_name' => 'Cy', 'user_login' => 'cy', 'roles' => []]]);

        expect(settings_test_render())->toContain('[allowed_users][]" value="8" > Cy (cy, )</label>');
    });

    it('stops with a TypeError when the user list holds something that is not an object', function (): void {
        settings_test_render_stubs(users: false);
        settings_test_saved([]);
        settings_test_audit_rows([]);
        Functions\when('get_users')->justReturn([5]);

        expect(static fn () => settings_test_render())->toThrow(TypeError::class, 'Expected an object, int given');
        ob_end_clean();
    });

    it('fills in the saved limits and retention', function (): void {
        settings_test_render_stubs();
        settings_test_saved(['rate_limit_reads' => 33, 'rate_limit_writes' => 4, 'audit_retention' => 90]);
        settings_test_audit_rows([]);

        $html = settings_test_render();

        expect($html)->toContain('name="uamswp_mcp_settings[rate_limit_reads]" value="33"')
            ->and($html)->toContain('name="uamswp_mcp_settings[rate_limit_writes]" value="4"')
            ->and($html)->toContain('name="uamswp_mcp_settings[audit_retention]" value="90"');
    });

    it('offers the Brand organization switch only where providers exist', function (bool $providers, bool $on, ?string $expected): void {
        settings_test_render_stubs(providers: $providers);
        settings_test_saved(['brandorg_editable' => $on]);
        settings_test_audit_rows([]);

        $html = settings_test_render();

        if ($expected === null) {
            expect(str_contains($html, 'brandorg_editable'))->toBeFalse();
        } else {
            expect($html)->toContain($expected);
        }
    })->with([
        'no providers' => [false, true, null],
        'off' => [true, false, 'name="uamswp_mcp_settings[brandorg_editable]" value="1" > Show the Brand tab'],
        'on' => [true, true, 'name="uamswp_mcp_settings[brandorg_editable]" value="1"  checked=\'checked\'> Show the Brand tab'],
    ]);

    it('shows a row with no message without a PHP deprecation', function (): void {
        settings_test_render_stubs();
        settings_test_saved([]);
        settings_test_audit_rows([['created_at' => 'x', 'user_id' => '1', 'ability' => 'a', 'post_id' => '0', 'outcome' => 'ok', 'duration_ms' => '1', 'message' => null]]);
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);

        try {
            $html = settings_test_render();
        } finally {
            restore_error_handler();
        }

        expect($deprecations)->toBe([])
            ->and($html)->toContain("<td>1</td>\n\t\t\t\t\t\t<td></td>");
    });

    it('shows the 50 most recent audit rows', function (): void {
        settings_test_render_stubs();
        settings_test_saved([]);
        $wpdb = settings_test_audit_rows([
            ['created_at' => '2026-10-07 12:00:00', 'user_id' => '3', 'ability' => 'uamswp/create-page', 'post_id' => '41"><b>', 'outcome' => 'ok', 'duration_ms' => '12.7', 'message' => 'Ü'.str_repeat('é', 130)],
            ['created_at' => '2026-10-07 12:01:00', 'user_id' => '4', 'ability' => 'uamswp/search-content', 'post_id' => '0', 'outcome' => 'error', 'duration_ms' => '5', 'message' => null],
        ]);

        $html = settings_test_render();

        expect($wpdb->queries)->toBe(['SELECT * FROM wp_uamswp_mcp_audit ORDER BY id DESC LIMIT 50'])
            ->and($html)->toContain('<td>2026-10-07 12:00:00</td>')
            ->and($html)->toContain('<td>login3</td>')
            ->and($html)->toContain('<td><code>uamswp/create-page</code></td>')
            ->and($html)->toContain('<td><a href="https://example.test/wp-admin/post.php?post=41&action=edit">#41</a></td>')
            ->and($html)->toContain('<td>ok</td>')
            ->and($html)->toContain('<td>12</td>')
            ->and($html)->toContain('<td>Ü'.str_repeat('é', 119).'</td>')
            ->and($html)->toContain('<td>login4</td>')
            ->and($html)->toContain("<td><code>uamswp/search-content</code></td>\n\t\t\t\t\t\t<td></td>")
            ->and($html)->toContain('<td>5</td>')
            ->and($html)->toContain("<td>5</td>\n\t\t\t\t\t\t<td></td>");
    });

    it('shows a post with no edit link by number alone', function (): void {
        settings_test_render_stubs();
        settings_test_saved([]);
        settings_test_audit_rows([['created_at' => 'x', 'user_id' => '1', 'ability' => 'a', 'post_id' => '41', 'outcome' => 'ok', 'duration_ms' => '1', 'message' => null]]);
        Functions\when('get_edit_post_link')->justReturn(null);

        expect(settings_test_render())->toContain('<td>#41</td>')
            ->not->toContain('href=""');
    });
});

describe('the AI-assisted label', function (): void {
    it('adds the MCP column after the others', function (): void {
        expect(Settings::origin_column(['cb' => '', 'title' => 'Title']))->toBe(['cb' => '', 'title' => 'Title', 'uamswp_mcp' => 'MCP']);
    });

    it('marks the row of a post the tools touched, in wp-admin only', function (bool $admin, mixed $meta, array $expected): void {
        Functions\when('is_admin')->justReturn($admin);
        Functions\expect('get_post_meta')->atMost()->once()->with(Mockery::on(static fn ($id): bool => $id === 42), '_uamswp_mcp_origin', true)->andReturn($meta);

        expect(Settings::origin_row_class(['post'], [], '42'))->toBe($expected);
    })->with([
        'touched' => [true, '{"ability":"x"}', ['post', 'uamswp-mcp-ai']],
        'not touched' => [true, '', ['post']],
        'front end' => [false, '{"ability":"x"}', ['post']],
    ]);

    it('leaves the row alone without a post ID, and takes a string of classes', function (): void {
        Functions\when('is_admin')->justReturn(true);
        Functions\expect('get_post_meta')->never();

        expect(Settings::origin_row_class('post'))->toBe(['post']);
    });

    it('prints the label style for list screens', function (): void {
        ob_start();
        Settings::origin_row_style();

        expect(ob_get_clean())->toBe('<style>.wp-list-table tr.uamswp-mcp-ai .column-primary::after{content:"AI-assisted";display:inline-block;margin-left:6px;padding:0 6px;border-radius:3px;background:#9d2235;color:#fff;font-size:11px;font-weight:600;line-height:18px}</style>');
    });

    it('fills the MCP cell with who changed the post and when', function (): void {
        Functions\stubEscapeFunctions();
        Functions\expect('get_post_meta')->once()->with(42, '_uamswp_mcp_origin', true)->andReturn('{"ability":"uamswp/update-page","user":5,"time":"1000"}');
        Functions\expect('human_time_diff')->once()->with(Mockery::on(static fn ($from): bool => $from === 1000))->andReturn('3 hours');

        ob_start();
        Settings::origin_cell('uamswp_mcp', 42);

        expect(ob_get_clean())->toBe('<span title="uamswp/update-page by user 5" style="color:#9d2235;font-weight:600">AI-assisted</span><br><small>3 hours ago</small>');
    });

    it('fills the cell from partial origin data', function (): void {
        Functions\stubEscapeFunctions();
        Functions\when('get_post_meta')->justReturn('{}');
        Functions\expect('human_time_diff')->once()->andReturnUsing(static fn ($from) => abs(time() - $from) <= 1 ? 'now' : 'wrong');

        ob_start();
        Settings::origin_cell('uamswp_mcp', 42);

        expect(ob_get_clean())->toBe('<span title=" by user " style="color:#9d2235;font-weight:600">AI-assisted</span><br><small>now ago</small>');
    });

    it('leaves the cell empty for other columns, untouched posts and bad data', function (string $col, mixed $meta): void {
        Functions\when('get_post_meta')->justReturn($meta);
        Functions\expect('human_time_diff')->never();

        ob_start();
        Settings::origin_cell($col, 42);

        expect(ob_get_clean())->toBe('');
    })->with([
        'other column' => ['title', '{"ability":"x"}'],
        'no origin' => ['uamswp_mcp', ''],
        'not JSON' => ['uamswp_mcp', 'nope'],
        'JSON scalar' => ['uamswp_mcp', '5'],
    ]);
});
