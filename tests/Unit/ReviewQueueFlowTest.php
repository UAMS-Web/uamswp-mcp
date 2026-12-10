<?php

/**
 * Review_Queue end to end with $wpdb, WordPress and the collaborating services stubbed: which calls
 * are held, what is stored, what a reader may learn, and what approve, reject and undo write and audit.
 *
 * Audit_Log, Change_Journal, Reference_Resolver, Acf_Schema and Provider_Gate::custom_tables_write()
 * are redefined, so each test pins what the queue itself decides.
 *
 * @see includes/services/class-review-queue.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Provider_Gate;
use UAMSWP\MCP\Services\Reference_Resolver;
use UAMSWP\MCP\Services\Review_Queue;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpAbilityStandIn.php';

defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

/** A $wpdb holding change rows by id, recording every call. */
final class QueueFlowDb
{
    public string $prefix = 'wp_';

    public int|string $insert_id = 0;

    /** @var list<array<int, mixed>> */
    public array $calls = [];

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** @var mixed what get_results() returns */
    public mixed $results = [];

    public mixed $var = null;

    public function prepare(string $query, mixed ...$args): string
    {
        $i = 0;

        return (string) preg_replace_callback('/%[ds]/', static function (array $m) use (&$i, $args): string {
            $arg = $args[$i++];

            return $m[0] === '%d' ? (string) (int) $arg : "'".$arg."'";
        }, $query);
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARSET=utf8mb4';
    }

    public function get_row(string $query, mixed $output = null): mixed
    {
        $this->calls[] = ['get_row', $query, $output];
        preg_match('/WHERE id = (\d+)/', $query, $m);

        return $this->rows[(int) ($m[1] ?? 0)] ?? null;
    }

    public function get_results(string $query, mixed $output = null): mixed
    {
        $this->calls[] = ['get_results', $query, $output];

        return $this->results;
    }

    public function get_var(string $query): mixed
    {
        $this->calls[] = ['get_var', $query];

        return $this->var;
    }

    /** @param array<mixed> $data */
    public function insert(string $table, array $data): int
    {
        $this->calls[] = ['insert', $table, $data];

        return 1;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<mixed>  $where
     */
    public function update(string $table, array $data, array $where): int
    {
        $this->calls[] = ['update', $table, $data, $where];
        if (isset($where['id'], $this->rows[$where['id']])) {
            $this->rows[$where['id']] = array_merge($this->rows[$where['id']], $data);
        }

        return 1;
    }

    /** @return list<array<int, mixed>> */
    public function of(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === $method));
    }
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

/**
 * A change row as $wpdb reads it.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qrow(array $over = []): array
{
    return $over + [
        'id' => '7', 'created_at' => '2026-12-01 10:00:00', 'user_id' => '3', 'ability' => 'uamswp/update-page', 'status' => 'held',
        'target_ids' => '41,42', 'input' => '{"post_id":41}', 'preview' => '', 'journal' => '', 'message' => '',
        'reviewed_by' => '0', 'reviewed_at' => null, 'undone_by' => '0', 'undone_at' => null,
    ];
}

/**
 * Stubs everything the queue reads. Options: rows (id => row), status (post id => status), defs, resolve
 * (callable(types, ref)), current (user can manage options), user (current user id), unchanged (post id =>
 * bool), tables (custom_tables_write), ability (the object wp_get_ability returns), posts (id => status).
 *
 * @param  array<string, mixed>  $o
 * @return array<string, mixed>
 */
function &qsetup(array $o = []): array
{
    $rec = ['audit' => [], 'users' => [], 'trashed' => [], 'restored' => [], 'order' => [], 'resolved' => [], 'fields_for' => [], 'dbdelta' => [], 'get_field' => [], 'get_post_meta' => []];
    $db = new QueueFlowDb;
    $db->rows = $o['rows'] ?? [];
    $GLOBALS['wpdb'] = $db;
    $rec['db'] = $db;
    Functions\when('current_time')->alias(static fn (string $type, bool $gmt): string => 'NOW('.$type.','.($gmt ? 'gmt' : 'local').')');
    Functions\when('get_current_user_id')->alias(static fn (): int => $o['user'] ?? 5);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => ($o['can'] ?? false) && $cap === 'manage_options');
    Functions\when('wp_json_encode')->alias(static fn (mixed $v): string|false => json_encode($v));
    Functions\when('maybe_serialize')->alias('serialize');
    Functions\when('maybe_unserialize')->alias(static fn (mixed $v): mixed => is_string($v) && preg_match('/^(N;|[abdis]:)/', trim($v)) ? unserialize(trim($v)) : $v);
    Functions\when('get_the_title')->alias(static fn (int $id): string => 'Title'.$id);
    Functions\when('get_post_status')->alias(static fn (int $id): string|false => $o['status'][$id] ?? 'draft');
    Functions\when('get_post')->alias(static fn (int $id): ?object => isset($o['posts'][$id]) ? (object) ['ID' => $id] : null);
    Functions\when('wp_trash_post')->alias(static function (int $id) use (&$rec): void {
        $rec['trashed'][] = $id;
        $rec['order'][] = 'trash:'.$id;
    });
    Functions\when('wp_set_current_user')->alias(static function (int $id) use (&$rec): void {
        $rec['users'][] = $id;
    });
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);
    Functions\when('wp_get_ability')->alias(static fn (string $name): mixed => $o['ability'] ?? null);
    Functions\when('dbDelta')->alias(static function (string $sql) use (&$rec): array {
        $rec['dbdelta'][] = $sql;

        return [];
    });
    Functions\when('get_field')->alias(static function (string $key, int $id, bool $format) use (&$rec, $o): mixed {
        $rec['get_field'][] = [$key, $id, $format];

        return $o['field_value'] ?? false;
    });
    Functions\when('get_post_meta')->alias(static function (int $id, string $key, bool $single) use (&$rec, $o): mixed {
        $rec['get_post_meta'][] = [$id, $key, $single];

        return $o['meta_value'] ?? '';
    });
    Patchwork\redefine([Audit_Log::class, 'record'], static function (string $ability, array $input, mixed $result, float $seconds, string $note = '') use (&$rec): void {
        $rec['audit'][] = [$ability, $input, $result, $seconds, $note];
    });
    Patchwork\redefine([Change_Journal::class, 'unchanged'], static fn (int $id, string $hash): bool => $o['unchanged'][$id] ?? true);
    Patchwork\redefine([Change_Journal::class, 'restore'], static function (int $id, array $snap) use (&$rec): void {
        $rec['restored'][] = [$id, $snap];
        $rec['order'][] = 'restore:'.$id;
    });
    Patchwork\redefine([Provider_Gate::class, 'custom_tables_write'], static fn (): bool => $o['tables'] ?? true);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static function (array $loc) use (&$rec, $o): array {
        $rec['fields_for'][] = $loc;

        return $o['defs'] ?? [];
    });
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref) use (&$rec, $o): int|WP_Error {
        $rec['resolved'][] = [$types, $ref];

        return isset($o['resolve']) ? $o['resolve']($types, $ref) : 500;
    });

    return $rec;
}

/* -- table and install ----------------------------------------------------------------------------- */

it('names its table after the prefix', function (): void {
    qsetup();

    expect(Review_Queue::table())->toBe('wp_uamswp_mcp_changes');
});

it('creates the table through dbDelta, after loading the upgrade API from ABSPATH', function (): void {
    $dir = ABSPATH.'wp-admin/includes';
    if (! is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    // Another test may have loaded this path already, and require_once then skips it, so only its presence is arranged here.
    file_put_contents($dir.'/upgrade.php', "<?php\n");
    $rec = &qsetup();

    try {
        Review_Queue::install();
    } finally {
        unlink($dir.'/upgrade.php');
    }

    expect($rec['dbdelta'])->toHaveCount(1)
        ->and($rec['dbdelta'][0])->toStartWith('CREATE TABLE wp_uamswp_mcp_changes (')
        ->and($rec['dbdelta'][0])->toContain('ability VARCHAR(120) NOT NULL,')
        ->and($rec['dbdelta'][0])->toContain('PRIMARY KEY  (id),')
        ->and($rec['dbdelta'][0])->toEndWith(') DEFAULT CHARSET=utf8mb4;');
});

/* -- live_targets ---------------------------------------------------------------------------------- */

it('holds a change to a published or scheduled post, and no other', function (): void {
    qsetup(['status' => [1 => 'publish', 2 => 'future', 3 => 'draft', 4 => 'pending', 5 => 'trash']]);

    $targets = static fn (int $id): array => Review_Queue::live_targets('uamswp/update-page', ['post_id' => $id]);

    expect($targets(1))->toBe([1])->and($targets(2))->toBe([2])->and($targets(3))->toBe([])->and($targets(4))->toBe([])->and($targets(5))->toBe([]);
});

it('holds nothing for a dry run, a tool outside the namespace, or a read-only tool', function (): void {
    qsetup(['status' => [1 => 'publish']]);

    expect(Review_Queue::live_targets('uamswp/update-page', ['post_id' => 1, 'dry_run' => true]))->toBe([])
        ->and(Review_Queue::live_targets('other/update-page', ['post_id' => 1]))->toBe([])
        ->and(Review_Queue::live_targets('update-page', ['post_id' => 1]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/get-page', ['post_id' => 1]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/describe-site', ['post_id' => 1]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/update-page', []))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/update-page', ['post_id' => 0]))->toBe([]);
});

it('holds the tools that change live content, by name', function (): void {
    qsetup(['status' => [1 => 'publish']]);

    foreach (['update-page', 'update-anything', 'set-status', 'trash-content', 'link-content', 'reorder-people'] as $short) {
        $input = $short === 'link-content' ? ['post_id' => 1, 'from_type' => 'page', 'from' => 'x', 'to_type' => 'page', 'to' => 'y'] : ['post_id' => 1];

        expect(Review_Queue::live_targets('uamswp/'.$short, $input))->toContain(1);
    }

    expect(Review_Queue::live_targets('uamswp/set-status-now', ['post_id' => 1]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/xupdate-page', ['post_id' => 1]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/trash-contents', ['post_id' => 1]))->toBe([]);
});

it('treats publishing or scheduling a draft as changing live content', function (): void {
    qsetup(['status' => [8 => 'draft', 9 => 'publish']]);

    expect(Review_Queue::live_targets('uamswp/set-status', ['post_id' => 8, 'status' => 'publish']))->toBe([8])
        ->and(Review_Queue::live_targets('uamswp/set-status', ['post_id' => 8, 'status' => 'future']))->toBe([8])
        ->and(Review_Queue::live_targets('uamswp/set-status', ['post_id' => 8, 'status' => 'draft']))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/set-status', ['post_id' => 8]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/set-status', ['status' => 'publish']))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/update-page', ['post_id' => 8, 'status' => 'publish']))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/set-status', ['post_id' => 9, 'status' => 'publish']))->toBe([9]);
});

it('holds a reorder of people by every id it names that is live', function (): void {
    qsetup(['status' => [3 => 'publish', 4 => 'draft', 5 => 'publish', 6 => 'publish']]);

    $live = Review_Queue::live_targets('uamswp/reorder-people', ['post_id' => 6, 'ordered_ids' => ['3', 4, '5', 6]]);

    expect($live)->toBe([6, 3, 5])
        ->and(Review_Queue::live_targets('uamswp/reorder-people', []))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/update-page', ['post_id' => 6, 'ordered_ids' => [3]]))->toBe([6]);
});

it('holds a link by the two posts it names, each resolved among its own type', function (): void {
    $rec = &qsetup([
        'status' => [11 => 'publish', 12 => 'publish', 13 => 'draft'],
        'resolve' => static fn (array $types, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No post.') : (int) $ref,
    ]);

    $both = Review_Queue::live_targets('uamswp/link-content', ['from_type' => 'provider', 'from' => '11', 'to_type' => 'location', 'to' => '12']);
    $one = Review_Queue::live_targets('uamswp/link-content', ['from_type' => 'provider', 'from' => 'gone', 'to_type' => 'location', 'to' => 12]);
    $draft = Review_Queue::live_targets('uamswp/link-content', ['from_type' => 'provider', 'from' => 13, 'to_type' => 'location', 'to' => 13]);
    $bare = Review_Queue::live_targets('uamswp/link-content', []);

    expect($both)->toBe([11, 12])->and($one)->toBe([12])->and($draft)->toBe([])->and($bare)->toBe([])
        ->and($rec['resolved'][0])->toBe([['provider'], '11'])->and($rec['resolved'][1])->toBe([['location'], '12'])
        ->and(array_slice($rec['resolved'], -2))->toBe([[[''], ''], [[''], '']]);
});

it('lists each live post once, re-indexed', function (): void {
    qsetup(['status' => [5 => 'draft', 6 => 'publish']]);

    $live = Review_Queue::live_targets('uamswp/reorder-people', ['post_id' => 6, 'ordered_ids' => [5, 6, 6]]);

    expect($live)->toBe([6]);
});

it('holds nothing while an approval is being applied, and again once it is over', function (): void {
    $seen = [];
    $ability = new class($seen) extends WP_Ability
    {
        public function __construct(private array &$seen) {}

        public function execute(mixed $input): mixed
        {
            $this->seen[] = Review_Queue::live_targets('uamswp/update-page', ['post_id' => 41]);

            return ['post_id' => 41];
        }
    };
    qsetup(['rows' => [7 => qrow()], 'ability' => $ability, 'status' => [41 => 'publish']]);

    Review_Queue::approve(7);

    expect($seen)->toBe([[]])->and(Review_Queue::live_targets('uamswp/update-page', ['post_id' => 41]))->toBe([41]);
});

/* -- mirrored links ------------------------------------------------------------------------------- */

it('holds a create or update of a record whose mirrored links name live posts', function (): void {
    $def = ['name' => 'physician_locations', 'key' => 'field_loc', 'post_type' => ['location']];
    $rec = &qsetup([
        'defs' => ['physician_locations' => $def, 'bio' => ['name' => 'bio', 'key' => 'field_bio']],
        'status' => [21 => 'publish', 22 => 'draft', 23 => 'publish'],
        'resolve' => static fn (array $types, mixed $ref): int|WP_Error => $ref === 'gone' ? new WP_Error('x', 'No.') : (is_numeric($ref) ? (int) $ref : 23),
    ]);
    $fields = ['physician_locations' => ['Main', 21, '', null, ['x'], 'gone', 22], 'bio' => 'text'];

    $update = Review_Queue::live_targets('uamswp/update-provider', ['fields' => $fields]);
    $create = Review_Queue::live_targets('uamswp/create-provider', ['fields' => $fields]);

    expect($update)->toBe([23, 21])->and($create)->toBe([23, 21])
        ->and(array_column(array_slice($rec['resolved'], 0, 4), 0))->toBe([['location'], ['location'], ['location'], ['location']])
        ->and(array_column(array_slice($rec['resolved'], 0, 4), 1))->toBe(['Main', 21, 'gone', 22])
        ->and($rec['fields_for'][0])->toBe(['post_type' => 'provider']);
});

it('reads a mirrored field by name alone when there are no field definitions', function (): void {
    $rec = &qsetup(['defs' => [], 'status' => [30 => 'publish'], 'resolve' => static fn (): int => 30]);

    $live = Review_Queue::live_targets('uamswp/update-provider', ['fields' => ['physician_locations' => '30', 'other' => 'x']]);

    expect($live)->toBe([30])->and($rec['resolved'])->toBe([[['location'], '30']]);
});

it('reads a numeric field name as text', function (): void {
    $rec = &qsetup(['defs' => [], 'resolve' => static fn (): int => 30]);

    Review_Queue::live_targets('uamswp/update-provider', ['fields' => [5 => 'x']]);

    expect($rec['resolved'])->toBe([]);
});

it('also holds the records a mirrored field names now, since dropping a link rewrites that side too', function (): void {
    $def = ['name' => 'physician_locations', 'key' => 'field_loc', 'post_type' => ['location']];
    $rec = &qsetup([
        'defs' => ['physician_locations' => $def],
        'status' => [31 => 'publish', 32 => 'publish'],
        'field_value' => [31, '32'],
        'resolve' => static fn (): WP_Error => new WP_Error('x', 'No.'),
    ]);

    $live = Review_Queue::live_targets('uamswp/update-provider', ['post_id' => 9, 'fields' => ['physician_locations' => []]]);
    $created = Review_Queue::live_targets('uamswp/create-provider', ['fields' => ['physician_locations' => []]]);

    expect($live)->toBe([31, 32])->and($created)->toBe([])
        ->and($rec['get_field'])->toBe([['field_loc', 9, false]]);
});

it('reads the current links from post meta for a field with no key', function (): void {
    $rec = &qsetup(['defs' => [], 'status' => [31 => 'publish'], 'meta_value' => '31', 'resolve' => static fn (): WP_Error => new WP_Error('x', 'No.')]);

    $live = Review_Queue::live_targets('uamswp/update-provider', ['post_id' => 9, 'fields' => ['physician_locations' => 'x']]);

    expect($live)->toBe([31])->and($rec['get_post_meta'])->toBe([[9, 'physician_locations', true]]);
});

it('holds nothing for a tool that writes no clinical type, or sends no fields', function (): void {
    $rec = &qsetup(['status' => [1 => 'publish'], 'defs' => ['physician_locations' => ['name' => 'physician_locations']]]);

    expect(Review_Queue::live_targets('uamswp/update-page', ['fields' => ['physician_locations' => 'x']]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/update-provider', ['fields' => []]))->toBe([])
        ->and(Review_Queue::live_targets('uamswp/update-provider', []))->toBe([])
        ->and($rec['fields_for'])->toBe([]);
});

it('matches the tool to a clinical type by its dashed name', function (): void {
    $rec = &qsetup(['defs' => []]);

    foreach (['provider', 'location', 'expertise', 'condition', 'treatment'] as $type) {
        Review_Queue::live_targets('uamswp/update-'.$type, ['fields' => ['x' => 1]]);
        Review_Queue::live_targets('uamswp/create-'.$type, ['fields' => ['x' => 1]]);
    }

    Review_Queue::live_targets('uamswp/update-providers', ['fields' => ['x' => 1]]);
    Review_Queue::live_targets('uamswp/update-xprovider', ['fields' => ['x' => 1]]);

    expect(array_column($rec['fields_for'], 'post_type'))->toBe(['provider', 'provider', 'location', 'location', 'expertise', 'expertise', 'condition', 'condition', 'treatment', 'treatment']);
});

/* -- hold and record_applied ------------------------------------------------------------------------- */

it('stores a held call with its preview and says what it would change', function (): void {
    $rec = &qsetup(['user' => 6]);
    $rec['db']->insert_id = '9';

    $out = Review_Queue::hold('uamswp/update-page', ['post_id' => 41], [41, 42], ['would_write' => 1]);

    expect($rec['db']->of('insert'))->toBe([['insert', 'wp_uamswp_mcp_changes', [
        'created_at' => 'NOW(mysql,gmt)',
        'user_id' => 6,
        'ability' => 'uamswp/update-page',
        'status' => 'held',
        'target_ids' => '41,42',
        'input' => '{"post_id":41}',
        'preview' => '{"would_write":1}',
    ]]])
        ->and($out)->toBe([
            'held_for_review' => true,
            'change_id' => 9,
            'targets' => [41, 42],
            'message' => 'Not applied yet: this changes live content (#41 Title41; #42 Title42), so an administrator must approve it in Tools > AI Changes. Change #9.',
            'preview' => ['would_write' => 1],
        ]);
});

it('records nothing for a call that changed nothing', function (): void {
    $rec = &qsetup();

    expect(Review_Queue::record_applied('uamswp/update-page', [], ['before' => [], 'created' => []]))->toBe(0)
        ->and($rec['db']->calls)->toBe([]);
});

it('records an applied call with its journal, and returns the new change number', function (): void {
    $rec = &qsetup(['user' => 6]);
    $rec['db']->insert_id = '12';
    $journal = ['before' => [41 => ['post' => []]], 'created' => [60]];

    $id = Review_Queue::record_applied('uamswp/update-page', ['post_id' => 41], $journal);

    expect($id)->toBe(12)
        ->and($rec['db']->of('insert'))->toBe([['insert', 'wp_uamswp_mcp_changes', [
            'created_at' => 'NOW(mysql,gmt)',
            'user_id' => 6,
            'ability' => 'uamswp/update-page',
            'status' => 'applied',
            'target_ids' => '41,60',
            'input' => '{"post_id":41}',
            'journal' => serialize($journal),
        ]]]);
});

it('records a call with only created posts, or only snapshots', function (): void {
    $rec = &qsetup();
    $rec['db']->insert_id = 3;

    Review_Queue::record_applied('uamswp/create-page', [], ['before' => [], 'created' => [60]]);
    Review_Queue::record_applied('uamswp/update-page', [], ['before' => [41 => []], 'created' => []]);

    expect(array_column(array_column($rec['db']->of('insert'), 2), 'target_ids'))->toBe(['60', '41']);
});

/* -- reads ----------------------------------------------------------------------------------------- */

it('reads a change by number, as an associative array, or null when there is none', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow()]]);

    expect(Review_Queue::get(7))->toBe(qrow())->and(Review_Queue::get(8))->toBeNull()
        ->and($rec['db']->of('get_row')[0][1])->toBe('SELECT * FROM wp_uamswp_mcp_changes WHERE id = 7')
        ->and($rec['db']->of('get_row')[0][2])->toBe(ARRAY_A);
});

it('summarizes a change without its input, preview or snapshots', function (): void {
    qsetup(['rows' => [7 => qrow(['status' => 'applied', 'reviewed_by' => '4', 'reviewed_at' => '2026-12-02 09:00:00', 'undone_by' => '5', 'undone_at' => '2026-12-03 09:00:00', 'message' => 'Because.', 'target_ids' => '41,,0,42,x'])]]);

    $summary = Review_Queue::summary(7);

    expect($summary)->toBe([
        'change_id' => 7,
        'ability' => 'uamswp/update-page',
        'status' => 'applied',
        'targets' => [41, 42],
        'submitted_by' => 3,
        'submitted_at_utc' => '2026-12-01 10:00:00',
        'reviewed_by' => 4,
        'reviewed_at_utc' => '2026-12-02 09:00:00',
        'undone_by' => 5,
        'undone_at_utc' => '2026-12-03 09:00:00',
        'review_note' => 'Because.',
    ])->and(Review_Queue::summary(99))->toBeNull();
});

it('summarizes a change with no targets as an empty list', function (): void {
    qsetup(['rows' => [7 => qrow(['target_ids' => ''])]]);

    expect(Review_Queue::summary(7)['targets'])->toBe([]);
});

it('lets an administrator read any change and anyone else only their own', function (): void {
    $admin = &qsetup(['can' => true, 'rows' => [7 => qrow()]]);
    $admin_reads = Review_Queue::may_read(7);
    $admin_missing = Review_Queue::may_read(99);
    qsetup(['user' => 3, 'rows' => [7 => qrow()]]);
    $own = Review_Queue::may_read(7);
    qsetup(['user' => 4, 'rows' => [7 => qrow()]]);
    $other = Review_Queue::may_read(7);
    $missing = Review_Queue::may_read(99);

    expect($admin_reads)->toBeTrue()->and($admin_missing)->toBeTrue()->and($admin['db']->of('get_row'))->toBe([])
        ->and($own)->toBeTrue()->and($other)->toBeFalse()->and($missing)->toBeFalse();
});

it('lists the changes of one status, newest first, up to a limit', function (): void {
    $rec = &qsetup();
    $rec['db']->results = [['id' => '9']];

    $rows = Review_Queue::list('held');
    $few = Review_Queue::list('applied', 5);
    $rec['db']->results = null;
    $none = Review_Queue::list('held');

    expect($rows)->toBe([['id' => '9']])->and($none)->toBe([])
        ->and($rec['db']->of('get_results')[0][1])->toBe("SELECT id, created_at, user_id, ability, status, target_ids, input, preview, message, reviewed_by, reviewed_at, undone_by, undone_at FROM wp_uamswp_mcp_changes WHERE status = 'held' ORDER BY id DESC LIMIT 50")
        ->and($rec['db']->of('get_results')[1][1])->toContain("WHERE status = 'applied' ORDER BY id DESC LIMIT 5")
        ->and($rec['db']->of('get_results')[0][2])->toBe(ARRAY_A);
});

it('counts the changes of one status as a number', function (): void {
    $rec = &qsetup();
    $rec['db']->var = '4';

    expect(Review_Queue::count('held'))->toBe(4)
        ->and($rec['db']->of('get_var')[0][1])->toBe("SELECT COUNT(*) FROM wp_uamswp_mcp_changes WHERE status = 'held'");
});

/* -- approve --------------------------------------------------------------------------------------- */

/**
 * An ability that records its input and returns a result, saving through the real record_applied() when told to.
 */
function qability(mixed $result, bool $saves = false, ?Throwable $throws = null, array &$seen = []): WP_Ability
{
    return new class($result, $saves, $throws, $seen) extends WP_Ability
    {
        public function __construct(private mixed $result, private bool $saves, private ?Throwable $throws, private array &$seen) {}

        public function execute(mixed $input): mixed
        {
            $this->seen[] = [$input, $GLOBALS['queue_test_users'] ?? null];
            if ($this->throws) {
                throw $this->throws;
            }

            if ($this->saves) {
                Review_Queue::record_applied('uamswp/update-page', [], ['before' => [41 => []], 'created' => []]);
            }

            return $this->result;
        }
    };
}

it('refuses to approve a change that is not waiting, and audits the refusal', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow(['status' => 'applied'])]]);

    $missing = Review_Queue::approve(8);
    $applied = Review_Queue::approve(7);

    expect($applied)->toBeInstanceOf(WP_Error::class)->and($applied->get_error_code())->toBe('uamswp_change')
        ->and($applied->get_error_message())->toBe('Change #7 is not waiting for review.')
        ->and($missing->get_error_message())->toBe('Change #8 is not waiting for review.')
        ->and($rec['audit'])->toBe([
            ['uamswp/approve-change', ['change_id' => 8], $missing, 0.0, ''],
            ['uamswp/approve-change', ['change_id' => 7], $applied, 0.0, ''],
        ])->and($rec['users'])->toBe([])->and($rec['db']->of('update'))->toBe([]);
});

it('refuses to approve when the tool is not an ability, naming it, and audits with the change number', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow(['ability' => 'uamswp/gone'])], 'ability' => null]);

    $out = Review_Queue::approve(7);

    expect($out)->toBeInstanceOf(WP_Error::class)->and($out->get_error_code())->toBe('uamswp_change')
        ->and($out->get_error_message())->toBe('The tool uamswp/gone is not available.')
        ->and($rec['audit'])->toHaveCount(1)
        ->and($rec['audit'][0][0])->toBe('uamswp/approve-change')->and($rec['audit'][0][1])->toBe(['change_id' => 7])
        ->and($rec['audit'][0][2]->get_error_code())->toBe('uamswp_change')
        ->and($rec['audit'][0][2]->get_error_message())->toBe('Change #7: The tool uamswp/gone is not available.')
        ->and($rec['audit'][0][3])->toBe(0.0)
        ->and($rec['users'])->toBe([])->and($rec['db']->of('update'))->toBe([]);
});

it('applies a held change as the person who asked, then restores the reviewer, and marks it applied', function (): void {
    $seen = [];
    $rec = &qsetup(['user' => 5, 'rows' => [7 => qrow(['user_id' => '3', 'input' => '{"post_id":41,"title":"T"}'])], 'ability' => qability(['post_id' => 41], false, null, $seen)]);

    $out = Review_Queue::approve(7);

    expect($out)->toBe(['post_id' => 41])
        ->and($seen[0][0])->toBe(['post_id' => 41, 'title' => 'T'])
        ->and($rec['users'])->toBe([3, 5])
        ->and($rec['db']->of('update'))->toBe([['update', 'wp_uamswp_mcp_changes', ['reviewed_by' => 5, 'reviewed_at' => 'NOW(mysql,gmt)', 'status' => 'applied'], ['id' => 7]]])
        ->and($rec['audit'])->toBe([['uamswp/approve-change', ['change_id' => 7], ['change_id' => 7], 0.0, 'Change #7.']]);
});

it('records the error of a tool that failed, and marks the change failed when nothing was saved', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow()], 'ability' => qability(new WP_Error('uamswp_exception', 'Nothing saved.'))]);

    $out = Review_Queue::approve(7);

    expect($out)->toBeInstanceOf(WP_Error::class)
        ->and($rec['db']->of('update'))->toBe([['update', 'wp_uamswp_mcp_changes', ['reviewed_by' => 5, 'reviewed_at' => 'NOW(mysql,gmt)', 'message' => 'Nothing saved.', 'status' => 'failed'], ['id' => 7]]])
        ->and($rec['audit'][0][2]->get_error_message())->toBe('Change #7: Nothing saved.');
});

it('leaves a change a later step failed on as applied, so it can be undone', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow()], 'ability' => qability(new WP_Error('uamswp_exception', 'Saved, then failed.'), true)]);

    Review_Queue::approve(7);

    $update = $rec['db']->of('update');

    expect(count($update))->toBe(2)
        ->and($update[0][2]['status'])->toBe('applied')->and(array_key_exists('journal', $update[0][2]))->toBeTrue()
        ->and(array_key_exists('status', $update[1][2]))->toBeFalse()->and($update[1][2]['message'])->toBe('Saved, then failed.')
        ->and($rec['db']->rows[7]['status'])->toBe('applied');
});

it('reuses the held row when the approved tool saves, rather than adding one', function (): void {
    $rec = &qsetup(['user' => 5, 'rows' => [7 => qrow()], 'ability' => qability(['ok' => 1], true)]);

    Review_Queue::approve(7);

    $first = $rec['db']->of('update')[0];

    expect($rec['db']->of('insert'))->toBe([])
        ->and($first[2])->toBe(['status' => 'applied', 'journal' => serialize(['before' => [41 => []], 'created' => []])])
        ->and($first[3])->toBe(['id' => 7]);
});

it('reads a held change whose input is not JSON as having no input', function (): void {
    $seen = [];
    qsetup(['rows' => [7 => qrow(['input' => 'not json'])], 'ability' => qability(['ok' => 1], false, null, $seen)]);

    Review_Queue::approve(7);

    expect($seen[0][0])->toBe([]);
});

it('restores the reviewer and the hold when the tool throws', function (): void {
    $rec = &qsetup(['user' => 5, 'rows' => [7 => qrow()], 'ability' => qability(null, false, new RuntimeException('tool blew up')), 'status' => [41 => 'publish']]);
    $thrown = null;

    try {
        Review_Queue::approve(7);
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toBe('tool blew up')->and($rec['users'])->toBe([3, 5])
        ->and(Review_Queue::live_targets('uamswp/update-page', ['post_id' => 41]))->toBe([41]);
});

/* -- reject ---------------------------------------------------------------------------------------- */

it('rejects a held change with the reviewer note, and audits it', function (): void {
    $rec = &qsetup(['user' => 5, 'rows' => [7 => qrow()]]);

    $out = Review_Queue::reject(7, 'Not now.');

    expect($out)->toBeTrue()
        ->and($rec['db']->of('update'))->toBe([['update', 'wp_uamswp_mcp_changes', ['status' => 'rejected', 'message' => 'Not now.', 'reviewed_by' => 5, 'reviewed_at' => 'NOW(mysql,gmt)'], ['id' => 7]]])
        ->and($rec['audit'])->toBe([['uamswp/reject-change', ['change_id' => 7], ['change_id' => 7], 0.0, 'Change #7.']]);
});

it('rejects with an empty note by default', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow()]]);

    Review_Queue::reject(7);

    expect($rec['db']->of('update')[0][2]['message'])->toBe('');
});

it('does not reject a change that is not waiting, and audits the refusal', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow(['status' => 'rejected'])]]);

    $out = Review_Queue::reject(7, 'x');
    $missing = Review_Queue::reject(8, 'x');

    expect($out)->toBeFalse()->and($missing)->toBeFalse()->and($rec['db']->of('update'))->toBe([])
        ->and(array_column($rec['audit'], 0))->toBe(['uamswp/reject-change', 'uamswp/reject-change'])
        ->and($rec['audit'][0][1])->toBe(['change_id' => 7])
        ->and($rec['audit'][0][2]->get_error_message())->toBe('Change #7 is not waiting for review.')
        ->and($rec['audit'][1][1])->toBe(['change_id' => 8]);
});

/* -- changed_since and undo_blocked -------------------------------------------------------------------- */

it('lists the posts a change touched that changed again, and none for a change that is not applied', function (): void {
    $journal = serialize(['after' => [41 => 'h1', '42' => 'h2', 43 => 'h3']]);
    qsetup(['rows' => [7 => qrow(['status' => 'applied', 'journal' => $journal]), 8 => qrow(['id' => '8', 'status' => 'held', 'journal' => $journal]), 9 => qrow(['id' => '9', 'status' => 'applied', 'journal' => serialize(['before' => []])])], 'unchanged' => [41 => true, 42 => false, 43 => false]]);

    expect(Review_Queue::changed_since(7))->toBe([42, 43])
        ->and(Review_Queue::changed_since(8))->toBe([])
        ->and(Review_Queue::changed_since(9))->toBe([])
        ->and(Review_Queue::changed_since(99))->toBe([]);
});

it('compares each post with the hash recorded for it', function (): void {
    qsetup(['rows' => [7 => qrow(['status' => 'applied', 'journal' => serialize(['after' => [41 => 'abc']])])]]);
    $seen = [];
    Patchwork\redefine([Change_Journal::class, 'unchanged'], static function (int $id, string $hash) use (&$seen): bool {
        $seen[] = [$id, $hash];

        return true;
    });

    Review_Queue::changed_since(7);

    expect($seen)->toBe([[41, 'abc']]);
});

/** A journal with a table row on one snapshot. */
function qjournal(array $over = []): string
{
    return serialize($over + ['before' => [41 => ['post' => [], 'tables' => ['wp_uamswp_physicians' => ['post_id' => 41]]]], 'created' => []]);
}

it('blocks an undo only when the plugin that kept the table values is off and the change touched a table row', function (): void {
    $applied = static fn (string $journal): array => [7 => qrow(['status' => 'applied', 'journal' => $journal])];
    $blocked = 'It was made while ACF Custom Database Tables kept provider and location values, and that plugin has since been turned off. Undoing it would put back out-of-date values. Edit the records by hand instead.';

    qsetup(['tables' => false, 'rows' => $applied(qjournal())]);
    $off = Review_Queue::undo_blocked(7);
    qsetup(['tables' => true, 'rows' => $applied(qjournal())]);
    $on = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(qjournal(['custom_tables' => false]))]);
    $before_plugin_was_active = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(qjournal(['custom_tables' => true]))]);
    $active_then = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(serialize(['before' => [41 => ['post' => []]], 'created' => []]))]);
    $no_tables = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(serialize(['before' => [41 => ['tables' => ['wp_x' => 'not a row']]], 'created' => []]))]);
    $odd_tables = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(serialize(['created' => [60]]))]);
    $no_before = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => [7 => qrow(['status' => 'held', 'journal' => qjournal()])]]);
    $not_applied = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => []]);
    $missing = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(qjournal(['before' => [41 => ['tables' => ['t1' => 'x']], 42 => ['tables' => ['t2' => ['a' => 1]]]]]))]);
    $second_snapshot = Review_Queue::undo_blocked(7);
    qsetup(['tables' => false, 'rows' => $applied(qjournal(['before' => [41 => 'not a snapshot']]))]);
    $odd_snapshot = Review_Queue::undo_blocked(7);

    expect($off)->toBe($blocked)->and($on)->toBeNull()->and($before_plugin_was_active)->toBeNull()->and($active_then)->toBe($blocked)
        ->and($no_tables)->toBeNull()->and($odd_tables)->toBeNull()->and($no_before)->toBeNull()
        ->and($not_applied)->toBeNull()->and($missing)->toBeNull()->and($second_snapshot)->toBe($blocked)->and($odd_snapshot)->toBeNull();
});

it('does not read the change at all while the plugin still writes the tables', function (): void {
    $rec = &qsetup(['tables' => true, 'rows' => [7 => qrow(['status' => 'applied', 'journal' => qjournal()])]]);

    Review_Queue::undo_blocked(7);

    expect($rec['db']->of('get_row'))->toBe([]);
});

/* -- undo ------------------------------------------------------------------------------------------ */

/** An applied change that created posts 60, 61 and 62 and snapshotted post 41. */
function qapplied(array $over = []): array
{
    return [7 => qrow($over + ['status' => 'applied', 'journal' => serialize(['before' => [41 => ['post' => ['ID' => 41]]], 'created' => [60, 61, 62], 'after' => [41 => 'h']])])];
}

it('refuses to undo a change that is not applied, and audits the refusal with the forced flag', function (): void {
    $rec = &qsetup(['rows' => [7 => qrow(['status' => 'held'])]]);

    $plain = Review_Queue::undo(7);
    $forced = Review_Queue::undo(7, true);

    expect($plain->get_error_code())->toBe('uamswp_change')->and($plain->get_error_message())->toBe('Change #7 is not an applied change.')
        ->and($forced->get_error_message())->toBe('Change #7 is not an applied change.')
        ->and($rec['audit'][0][1])->toBe(['change_id' => 7])->and($rec['audit'][1][1])->toBe(['change_id' => 7, 'even_if_changed' => true])
        ->and($rec['audit'][0][0])->toBe('uamswp/undo-change')->and($rec['db']->of('update'))->toBe([])
        ->and(Review_Queue::undo(99)->get_error_message())->toBe('Change #99 is not an applied change.');
});

it('refuses an undo that would put back out-of-date values, even when forced', function (): void {
    $rec = &qsetup(['tables' => false, 'rows' => qapplied(['journal' => qjournal()])]);

    $out = Review_Queue::undo(7, true);

    expect($out->get_error_code())->toBe('uamswp_custom_tables_off')
        ->and($out->get_error_message())->toStartWith('It was made while ACF Custom Database Tables')
        ->and($rec['audit'][0][1])->toBe(['change_id' => 7, 'even_if_changed' => true])
        ->and($rec['audit'][0][2]->get_error_message())->toStartWith('Change #7: It was made while')
        ->and($rec['db']->of('update'))->toBe([])->and($rec['restored'])->toBe([]);
});

it('refuses an undo over later edits, naming the posts, unless forced', function (): void {
    $rec = &qsetup(['rows' => qapplied(), 'unchanged' => [41 => false], 'posts' => [60 => true], 'status' => [60 => 'draft']]);

    $out = Review_Queue::undo(7);

    expect($out->get_error_code())->toBe('uamswp_changed_since')
        ->and($out->get_error_message())->toBe('These records changed after the AI change: 41. Undo would also remove those later edits.')
        ->and($out->get_error_data())->toBe(['changed' => [41]])
        ->and($rec['audit'][0][1])->toBe(['change_id' => 7])
        ->and($rec['audit'][0][2]->get_error_message())->toBe('Change #7: These records changed after the AI change: 41. Undo would also remove those later edits.')
        ->and($rec['trashed'])->toBe([])->and($rec['restored'])->toBe([]);
});

it('trashes the posts the change created, then puts every snapshot back, and marks the change undone', function (): void {
    $rec = &qsetup(['user' => 6, 'rows' => qapplied(), 'posts' => [60 => true, 61 => true], 'status' => [60 => 'publish', 61 => 'trash']]);

    $out = Review_Queue::undo(7);

    expect($out)->toBe(['restored' => [41], 'trashed' => [60]])
        ->and($rec['trashed'])->toBe([60])
        ->and($rec['restored'])->toBe([[41, ['post' => ['ID' => 41]]]])
        ->and($rec['order'])->toBe(['trash:60', 'restore:41'])
        ->and($rec['db']->of('update'))->toBe([['update', 'wp_uamswp_mcp_changes', ['status' => 'undone', 'undone_by' => 6, 'undone_at' => 'NOW(mysql,gmt)'], ['id' => 7]]])
        ->and($rec['audit'])->toBe([['uamswp/undo-change', ['change_id' => 7], ['change_id' => 7], 0.0, 'Change #7.']]);
});

it('undoes over later edits when told to, and says so in the audit', function (): void {
    $rec = &qsetup(['rows' => qapplied(), 'unchanged' => [41 => false]]);

    $out = Review_Queue::undo(7, true);

    expect($out)->toBe(['restored' => [41], 'trashed' => []])
        ->and($rec['audit'])->toBe([['uamswp/undo-change', ['change_id' => 7, 'even_if_changed' => true], ['change_id' => 7], 0.0, 'Change #7, undone anyway.']]);
});

it('undoes a change that has no created posts and several snapshots, restoring them in order', function (): void {
    $journal = serialize(['before' => ['41' => ['a' => 1], 42 => ['b' => 2]]]);
    $rec = &qsetup(['rows' => qapplied(['journal' => $journal])]);

    $out = Review_Queue::undo(7);

    expect($out)->toBe(['restored' => [41, 42], 'trashed' => []])->and($rec['restored'])->toBe([[41, ['a' => 1]], [42, ['b' => 2]]]);
});

/* -- gaps a Linux mutation run found ---------------------------------------------------------------- */

it('takes a single value for the fields of a clinical write as a list of one, without a warning', function (): void {
    qsetup(['defs' => []]);
    set_error_handler(static function (int $no, string $str, string $file, int $line): never {
        throw new ErrorException($str, 0, $no, $file, $line);
    });

    try {
        $live = Review_Queue::live_targets('uamswp/update-provider', ['fields' => 'junk']);
    } finally {
        restore_error_handler();
    }

    expect($live)->toBe([]);
});

it('resolves a link among the post types its field names, one or several, else among the types the edge table gives', function (): void {
    $rec = &qsetup([
        'defs' => [
            'physician_locations' => ['name' => 'physician_locations', 'post_type' => 'custom'],
            'expertise_associated' => ['name' => 'expertise_associated', 'post_type' => ['one', 'two']],
        ],
        'resolve' => static fn (): WP_Error => new WP_Error('x', 'No.'),
    ]);

    Review_Queue::live_targets('uamswp/update-provider', ['fields' => ['physician_locations' => 'A']]);
    Review_Queue::live_targets('uamswp/update-expertise', ['fields' => ['expertise_associated' => 'B']]);

    expect(array_column($rec['resolved'], 0))->toBe([['custom'], ['one', 'two']]);
});

it('goes on to a mirrored field after one that is not', function (): void {
    $rec = &qsetup(['defs' => [], 'resolve' => static fn (): WP_Error => new WP_Error('x', 'No.')]);

    Review_Queue::live_targets('uamswp/update-provider', ['fields' => ['bio' => 'x', 'physician_locations' => 'A']]);

    expect($rec['resolved'])->toBe([[['location'], 'A']]);
});

it('matches the tool of a clinical resource by its dashed name', function (): void {
    $rec = &qsetup(['defs' => []]);

    Review_Queue::live_targets('uamswp/create-clinical-resource', ['fields' => ['x' => 1]]);
    Review_Queue::live_targets('uamswp/update-clinical_resource', ['fields' => ['x' => 1]]);

    expect(array_column($rec['fields_for'], 'post_type'))->toBe(['clinical-resource']);
});

it('replays the input of a held change with its nested lists as arrays', function (): void {
    $seen = [];
    qsetup(['rows' => [7 => qrow(['input' => '{"sections":[{"type":"prose","fields":{"a":1}}]}'])], 'ability' => qability(['post_id' => 41], false, null, $seen)]);

    Review_Queue::approve(7);

    expect($seen[0][0])->toBe(['sections' => [['type' => 'prose', 'fields' => ['a' => 1]]]]);
});

it('keeps the change number prefix of a failure message that only starts like it', function (): void {
    $rec = &qsetup(['rows' => [5 => qrow(['id' => '5'])], 'ability' => qability(new WP_Error('uamswp_exception', 'Change #50 was odd.'))]);

    Review_Queue::approve(5);

    $logged = $rec['audit'][0][2];

    expect($logged->get_error_message())->toBe('Change #5: Change #50 was odd.');
});
