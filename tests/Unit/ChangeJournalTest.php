<?php

/**
 * Services\Change_Journal: when it listens, which posts it snapshots, what a snapshot holds, the
 * "changed since" fingerprint, and writing a snapshot back.
 *
 * `$wpdb` is a recording stand-in (tests/Support/RecordingWpdb.php) that answers each read from a
 * site a test describes: post rows, meta rows, which custom tables exist and their rows. The class
 * keeps its state for the call in static properties; each test starts with all of them cleared.
 *
 * Mutation (#118): every mutant of the class is killed by this file or annotated at its line. Run
 * as `pest tests/Unit/ChangeJournalTest.php --mutate --path=includes/services/class-change-journal.php
 * --no-cache`.
 *
 * @see includes/services/class-change-journal.php
 */

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Provider_Gate;

require_once dirname(__DIR__).'/Support/RecordingWpdb.php';
require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';
require_once dirname(__DIR__).'/Support/WpPostStandIn.php';

defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

beforeEach(function (): void {
    foreach (['active' => false, 'before' => [], 'created' => [], 'table_names' => []] as $name => $value) {
        (new ReflectionProperty(Change_Journal::class, $name))->setValue(null, $value);
    }

    $GLOBALS['journal_blog'] = 1;
    $GLOBALS['journal_types'] = [];
    $GLOBALS['journal_log'] = [];
    Functions\when('get_current_blog_id')->alias(static fn (): int => $GLOBALS['journal_blog']);
    Functions\when('get_post_type')->alias(static fn ($id) => is_int($id) ? ($GLOBALS['journal_types'][$id] ?? 'page') : 'not an integer');
    Functions\when('get_object_taxonomies')->justReturn([]);
    Functions\when('wp_json_encode')->alias(static fn ($data) => json_encode($data));
    Patchwork\redefine([Provider_Gate::class, 'custom_tables_write'], static fn (): bool => true);
    $this->db = journal_test_db();
});

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

/**
 * A `$wpdb` for a site with these posts, meta rows and custom tables.
 *
 * @param  array<int, ?array<string, mixed>>  $posts
 * @param  array<int, list<array<string, mixed>>>  $meta
 * @param  array<string, array<int, ?array<string, mixed>>>  $tables  existing custom tables, with their rows by post ID
 */
function journal_test_db(array $posts = [], array $meta = [], array $tables = []): RecordingWpdb
{
    $db = new RecordingWpdb;
    $db->answer = static function (string $method, mixed $query) use ($posts, $meta, $tables): mixed {
        $query = (string) $query;
        if (preg_match("/^SHOW TABLES LIKE '(\\w+)'$/", $query, $m)) {
            return isset($tables[$m[1]]) ? $m[1] : null;
        }
        if (preg_match('/^SELECT \* FROM wp_posts WHERE ID = (\d+)$/', $query, $m)) {
            return $posts[(int) $m[1]] ?? null;
        }
        if (preg_match('/^SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = (\d+) ORDER BY meta_id$/', $query, $m)) {
            return $meta[(int) $m[1]] ?? [];
        }
        if (preg_match('/^SELECT \* FROM (\w+) WHERE post_id = (\d+)$/', $query, $m)) {
            return $tables[$m[1]][(int) $m[2]] ?? null;
        }

        throw new LogicException("Unexpected {$method}: {$query}");
    };
    $GLOBALS['wpdb'] = $db;

    return $db;
}

/** Stand-ins for the calls restore() makes after writing, each logged to $GLOBALS['journal_log']. */
function journal_test_after_write(): void
{
    require_once dirname(__DIR__).'/Support/RelevanssiStandIn.php';
    require_once dirname(__DIR__).'/Support/AcfFlushStandIn.php';
    $GLOBALS['relevanssi_stand_in_indexed'] = [];
    $GLOBALS['acf_flush_stand_in_flushed'] = [];
    foreach (['clean_post_cache', 'wp_cache_delete', 'wp_set_object_terms'] as $fn) {
        Functions\when($fn)->alias(static function (mixed ...$args) use ($fn): void {
            $GLOBALS['journal_log'][] = [$fn, ...$args];
        });
    }
    Functions\when('taxonomy_exists')->alias(static fn ($tax): bool => in_array($tax, ['category', 'single'], true));
    Functions\when('FWP')->justReturn(null);
}

describe('defaults and hooks', function (): void {
    // First: once a test defines relevanssi_get_custom_fields() it exists for the rest of the process.
    it('does not ask Relevanssi to index when only half of its functions are loaded', function (): void {
        if (function_exists('relevanssi_get_custom_fields')) {
            $this->markTestSkipped('relevanssi_get_custom_fields() is already defined in this process.');
        }

        Functions\when('clean_post_cache')->justReturn(null);
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('FWP')->justReturn(null);
        require_once dirname(__DIR__).'/Support/RelevanssiIndexDocStandIn.php';
        $GLOBALS['relevanssi_stand_in_indexed'] = [];

        Change_Journal::restore(41, ['post' => ['ID' => 41, 'post_title' => 'T'], 'meta' => [], 'terms' => [], 'tables' => []]);

        expect($GLOBALS['relevanssi_stand_in_indexed'])->toBe([]);
    });

    it('is not listening until it is started', function (): void {
        expect((new ReflectionProperty(Change_Journal::class, 'active'))->getDefaultValue())->toBeFalse();
    });

    it('adds its hooks once, however often it is started', function (): void {
        foreach (['add_post_metadata', 'update_post_metadata', 'delete_post_metadata'] as $filter) {
            Filters\expectAdded($filter)->once()->with([Change_Journal::class, 'on_meta'], 1, 2);
        }
        Actions\expectAdded('pre_post_update')->once()->with([Change_Journal::class, 'touch'], 1, 1);
        Filters\expectAdded('pre_trash_post')->once()->with([Change_Journal::class, 'on_trash'], 1, 2);
        Filters\expectAdded('acf/pre_update_value')->once()->with([Change_Journal::class, 'on_acf'], 1, 3);
        Actions\expectAdded('wp_insert_post')->once()->with([Change_Journal::class, 'on_insert'], 1, 3);

        Change_Journal::start();
        Change_Journal::start();
    });

    it('starts each call with nothing recorded', function (): void {
        Change_Journal::start();
        Change_Journal::touch(41);
        Change_Journal::on_insert(50);

        Change_Journal::start();

        expect(Change_Journal::finish())->toBe(['before' => [], 'created' => [], 'after' => [], 'custom_tables' => true]);
    });
});

describe('what it records', function (): void {
    it('snapshots a post the first time it is touched, and lists posts created during the call', function (): void {
        $this->db = journal_test_db([41 => ['ID' => '41', 'post_type' => 'page']]);
        Change_Journal::start();

        Change_Journal::touch(41);
        Change_Journal::touch('41');
        Change_Journal::on_insert(50);
        Change_Journal::on_insert('50', null, false);
        Change_Journal::on_insert(51);
        $out = Change_Journal::finish();

        $snapshot = ['post' => ['ID' => '41', 'post_type' => 'page'], 'meta' => [], 'terms' => [], 'tables' => []];
        expect($out)->toBe([
            'before' => [41 => $snapshot],
            'created' => [50, 51],
            'after' => [41 => Change_Journal::fingerprint(41), 50 => Change_Journal::fingerprint(50), 51 => Change_Journal::fingerprint(51)],
            'custom_tables' => true,
        ]);
    });

    it('stops listening when it finishes, and forgets what it recorded', function (): void {
        Change_Journal::start();
        Change_Journal::touch(41);
        Change_Journal::finish();

        Change_Journal::touch(42);
        Change_Journal::on_insert(52);

        expect(Change_Journal::finish())->toBe(['before' => [], 'created' => [], 'after' => [], 'custom_tables' => true]);
    });

    it('records nothing before it is started', function (): void {
        Change_Journal::touch(41);
        Change_Journal::on_insert(50);

        expect($this->db->calls)->toBe([])
            ->and(Change_Journal::finish()['created'])->toBe([]);
    });

    it('snapshots only a real post that has not been created or snapshotted in this call', function (): void {
        $GLOBALS['journal_types'] = [60 => false, 61 => 'revision'];
        Change_Journal::start();
        Change_Journal::on_insert(50);

        foreach ([0, -1, 60, 61, '50', 1] as $id) {
            Change_Journal::touch($id);
        }

        expect(array_keys(Change_Journal::finish()['before']))->toBe([1]);
    });

    it('does not list an updated post, a snapshotted one, or WordPress\'s own history as created', function (): void {
        $GLOBALS['journal_types'] = [53 => 'revision', 54 => 'customize_changeset'];
        Change_Journal::start();
        Change_Journal::touch(41);

        Change_Journal::on_insert(41);
        Change_Journal::on_insert(52, null, true);
        Change_Journal::on_insert(53);
        Change_Journal::on_insert(54);

        expect(Change_Journal::finish()['created'])->toBe([]);
    });

    it('lists created posts once each', function (): void {
        Change_Journal::start();
        Change_Journal::on_insert(50);
        Change_Journal::on_insert(50);
        Change_Journal::on_insert(51);

        expect(Change_Journal::finish()['created'])->toBe([50, 51]);
    });

    it('snapshots the post a meta write, a trash or an ACF write is about to change, and passes the value on', function (): void {
        Change_Journal::start();

        expect(Change_Journal::on_meta('meta check', '41'))->toBe('meta check')
            ->and(Change_Journal::on_trash('trash check', new WP_Post(['ID' => 42])))->toBe('trash check')
            ->and(Change_Journal::on_trash(null, '43'))->toBeNull()
            ->and(Change_Journal::on_acf('acf check', 'value', '44'))->toBe('acf check')
            ->and(Change_Journal::on_acf('options check', 'value', 'options'))->toBe('options check')
            ->and(array_keys(Change_Journal::finish()['before']))->toBe([41, 42, 43, 44]);
    });
});

describe('snapshot', function (): void {
    it('holds the post row, its meta, its terms and its rows in the custom tables that exist', function (): void {
        $row = ['ID' => '41', 'post_type' => 'provider'];
        $meta = [['meta_key' => 'a', 'meta_value' => '1']];
        $physician = ['post_id' => '41', 'x' => '1'];
        $this->db = journal_test_db([41 => $row], [41 => $meta], ['wp_uamswp_physicians' => [41 => $physician]]);
        Functions\when('get_object_taxonomies')->alias(static fn ($type): array => $type === 'provider' ? ['category', 'region'] : []);
        Functions\when('wp_get_object_terms')->alias(static fn ($id, $tax, $args) => $id === 41 && $tax === 'category' && $args === ['fields' => 'ids', 'orderby' => 'term_order']
            ? ['3', '4']
            : new WP_Error('invalid', 'No.'));

        expect(Change_Journal::snapshot(41))->toBe([
            'post' => $row,
            'meta' => $meta,
            'terms' => ['category' => [3, 4], 'region' => []],
            'tables' => ['wp_uamswp_physicians' => $physician],
        ])->and($this->db->calls)->toBe([
            ['get_row', 'SELECT * FROM wp_posts WHERE ID = 41', 'ARRAY_A'],
            ['get_results', 'SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = 41 ORDER BY meta_id', 'ARRAY_A'],
            ['get_var', "SHOW TABLES LIKE 'wp_uamswp_physicians'"],
            ['get_var', "SHOW TABLES LIKE 'wp_uamswp_locations'"],
            ['get_row', 'SELECT * FROM wp_uamswp_physicians WHERE post_id = 41', 'ARRAY_A'],
        ]);
    });

    it('looks the custom tables up once per site', function (): void {
        $this->db = journal_test_db([], [], ['wp_uamswp_locations' => []]);

        Change_Journal::snapshot(41);
        Change_Journal::snapshot(42);
        $GLOBALS['journal_blog'] = 2;
        Change_Journal::snapshot(43);

        expect(count($this->db->of('get_var')))->toBe(4)
            ->and(Change_Journal::snapshot(44)['tables'])->toBe(['wp_uamswp_locations' => null]);
    });

    it('holds no terms for a post that is not there', function (): void {
        Functions\expect('get_object_taxonomies')->never();

        expect(Change_Journal::snapshot(41))->toBe(['post' => null, 'meta' => [], 'terms' => [], 'tables' => []]);
    });
});

describe('fingerprint and unchanged', function (): void {
    beforeEach(function (): void {
        $this->meta = [
            ['meta_key' => 'b', 'meta_value' => '2'],
            ['meta_key' => '_edit_lock', 'meta_value' => '1'],
            ['meta_key' => 'a', 'meta_value' => '9'],
            ['meta_key' => '_edit_last', 'meta_value' => '1'],
            ['meta_key' => 'a', 'meta_value' => '1'],
            ['meta_key' => '_uamswp_mcp_origin', 'meta_value' => '{}'],
            ['meta_key' => 'blank', 'meta_value' => ''],
            ['meta_key' => '_seopress_analysis_data', 'meta_value' => 'x'],
            ['meta_key' => '_seopress_content_analysis_api', 'meta_value' => 'x'],
            ['meta_key' => '_seopress_analysis_data_oxygen', 'meta_value' => 'x'],
            ['meta_key' => '_relevanssi_related_posts', 'meta_value' => 'x'],
        ];
        $this->db = journal_test_db([41 => ['ID' => '41', 'post_modified' => 'm', 'post_modified_gmt' => 'g', 'post_type' => 'page']], [41 => $this->meta]);
        $post = ['ID' => '41', 'post_type' => 'page'];
        $this->current = md5((string) json_encode([
            'post' => $post,
            'meta' => [['meta_key' => 'a', 'meta_value' => '1'], ['meta_key' => 'a', 'meta_value' => '9'], ['meta_key' => 'b', 'meta_value' => '2']],
            'terms' => [],
            'tables' => [],
        ]));
        $this->legacy = md5((string) json_encode([
            'post' => $post,
            'meta' => array_values(array_filter($this->meta, static fn (array $m): bool => ! in_array($m['meta_key'], ['_edit_lock', '_edit_last', '_uamswp_mcp_origin'], true))),
            'terms' => [],
            'tables' => [],
        ]));
    });

    it('hashes the post without its modified times, and its meta as a set without volatile or blank rows', function (): void {
        expect(Change_Journal::fingerprint(41))->toBe($this->current);
    });

    it('accepts a fingerprint from this version or from 0.5.1', function (): void {
        expect(Change_Journal::unchanged(41, $this->current))->toBeTrue()
            ->and(Change_Journal::unchanged(41, $this->legacy))->toBeTrue()
            ->and(Change_Journal::unchanged(41, md5('other')))->toBeFalse();
    });

    it('hashes a post that is not there', function (): void {
        expect(Change_Journal::fingerprint(42))->toBe(md5((string) json_encode(['post' => null, 'meta' => [], 'terms' => [], 'tables' => []])));
    });

    it('hashes a snapshot that cannot be encoded as an empty string', function (): void {
        Functions\when('wp_json_encode')->justReturn(false);

        expect(Change_Journal::fingerprint(41))->toBe(md5(''));
    });

    it('refuses a meta row that is not an array', function (): void {
        $this->db = journal_test_db([41 => ['ID' => '41', 'post_type' => 'page']], [41 => ['a=1']]);

        expect(static fn () => Change_Journal::fingerprint(41))->toThrow(TypeError::class, 'Expected an array, string given');
    });
});

describe('restore', function (): void {
    beforeEach(function (): void {
        journal_test_after_write();
    });

    it('writes the snapshot back and refreshes the caches and indexes', function (): void {
        $this->db = journal_test_db([], [], ['wp_uamswp_physicians' => [], 'wp_uamswp_locations' => []]);
        $indexer = new class
        {
            public function index(int $id): void
            {
                $GLOBALS['journal_log'][] = ['index', $id];
            }
        };
        Functions\when('FWP')->justReturn((object) ['indexer' => $indexer]);

        Change_Journal::restore(41, [
            'post' => ['ID' => 41, 'post_title' => 'T'],
            'meta' => [['meta_key' => 'a', 'meta_value' => '1'], ['meta_key' => 'b', 'meta_value' => '2']],
            'terms' => ['category' => ['3'], 'gone' => [4], 'single' => '5'],
            'tables' => ['wp_other' => ['post_id' => 41], 'wp_uamswp_physicians' => ['post_id' => 41, 'x' => '1'], 'wp_uamswp_locations' => null],
        ]);

        expect($this->db->calls)->toBe([
            ['update', 'wp_posts', ['post_title' => 'T'], ['ID' => 41]],
            ['delete', 'wp_postmeta', ['post_id' => 41]],
            ['insert', 'wp_postmeta', ['post_id' => 41, 'meta_key' => 'a', 'meta_value' => '1']],
            ['insert', 'wp_postmeta', ['post_id' => 41, 'meta_key' => 'b', 'meta_value' => '2']],
            ['get_var', "SHOW TABLES LIKE 'wp_uamswp_physicians'"],
            ['get_var', "SHOW TABLES LIKE 'wp_uamswp_locations'"],
            ['delete', 'wp_uamswp_physicians', ['post_id' => 41]],
            ['insert', 'wp_uamswp_physicians', ['post_id' => 41, 'x' => '1']],
            ['delete', 'wp_uamswp_locations', ['post_id' => 41]],
        ])->and($GLOBALS['journal_log'])->toBe([
            ['wp_set_object_terms', 41, [3], 'category'],
            ['wp_set_object_terms', 41, [5], 'single'],
            ['clean_post_cache', 41],
            ['wp_cache_delete', 41, 'post_meta'],
            ['index', 41],
        ])->and($GLOBALS['acf_flush_stand_in_flushed'])->toBe([41])
            ->and($GLOBALS['relevanssi_stand_in_indexed'])->toBe([['post' => 41, 'remove_first' => true, 'custom_fields' => ['zz_stand_in_field'], 'bypass_global_post' => true]]);
    });

    it('does nothing for a snapshot of a post that was not there', function (): void {
        Change_Journal::restore(41, ['post' => null, 'meta' => [], 'terms' => [], 'tables' => []]);

        expect($this->db->calls)->toBe([])
            ->and($GLOBALS['journal_log'])->toBe([]);
    });

    it('refuses meta that is one value rather than a list of rows', function (): void {
        expect(static fn () => Change_Journal::restore(41, ['post' => ['post_title' => 'T'], 'meta' => 'a=1', 'terms' => [], 'tables' => []]))
            ->toThrow(TypeError::class, 'Expected an array, string given');
    });

    it('reads terms and tables that are one value as a list of one, which names nothing', function (): void {
        Change_Journal::restore(41, ['post' => ['post_title' => 'T'], 'meta' => [], 'terms' => 'category', 'tables' => 'wp_uamswp_physicians']);

        expect(array_column($GLOBALS['journal_log'], 0))->toBe(['clean_post_cache', 'wp_cache_delete'])
            ->and($GLOBALS['relevanssi_stand_in_indexed'])->toHaveCount(1)
            ->and(array_column($this->db->calls, 0))->toBe(['update', 'delete', 'get_var', 'get_var']);
    });

    it('leaves FacetWP alone when it has no indexer', function (): void {
        Functions\when('FWP')->justReturn((object) ['other' => true]);

        Change_Journal::restore(41, ['post' => ['post_title' => 'T'], 'meta' => [], 'terms' => [], 'tables' => []]);

        expect(array_column($GLOBALS['journal_log'], 0))->not->toContain('index');
    });
});

// cspell:ignore wpdb
