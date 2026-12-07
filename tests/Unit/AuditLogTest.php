<?php

/**
 * Services\Audit_Log: the rows it writes for a call, the provenance marker on a changed post, the
 * purge and the admin read.
 *
 * `$wpdb` is a recording stand-in (tests/Support/RecordingWpdb.php): a test reads the rows the log
 * asks it to write and the queries it sends, and fills the answers to its reads. The class keeps
 * two values for the request (what has been recorded, and the request id); each test starts with
 * both cleared, as a new request does.
 *
 * Mutation (#118): every mutant of the class is killed by this file or annotated at its line. Run
 * as `pest tests/Unit/AuditLogTest.php --mutate --path=includes/services/class-audit-log.php
 * --no-cache`.
 *
 * @see includes/services/class-audit-log.php
 */

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;

require_once dirname(__DIR__).'/Support/RecordingWpdb.php';
require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';
require_once dirname(__DIR__).'/Support/WpAbilityStandIn.php';

defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
if (! defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);
}

beforeEach(function (): void {
    foreach (['recorded' => [], 'request_id' => null] as $name => $value) {
        (new ReflectionProperty(Audit_Log::class, $name))->setValue(null, $value);
    }

    $this->db = new RecordingWpdb;
    $GLOBALS['wpdb'] = $this->db;
    $GLOBALS['audit_test_user'] = 7;
    Functions\when('get_current_user_id')->alias(static fn (): int => $GLOBALS['audit_test_user']);
    Functions\when('current_time')->alias(static fn (string $type, $gmt = 0): string => $gmt ? '2026-12-07 12:00:00' : '2026-12-07 06:00:00');
    Functions\when('wp_json_encode')->alias(static fn ($data) => json_encode($data));
    $GLOBALS['audit_test_uuids'] = 0;
    Functions\when('wp_generate_uuid4')->alias(static fn (): string => 'abcdefgh-0000-4000-8000-00000000000'.++$GLOBALS['audit_test_uuids']);
    $this->meta = [];
    $meta = &$this->meta;
    Functions\when('update_post_meta')->alias(static function ($id, $key, $value) use (&$meta): bool {
        $meta[] = [$id, $key, $value];

        return true;
    });
    unset($_SERVER['HTTP_MCP_SESSION_ID']);
});

afterEach(function (): void {
    unset($GLOBALS['wpdb'], $_SERVER['HTTP_MCP_SESSION_ID']);
});

/**
 * The row insert() writes, with this file's fixed clock, user and first request id.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function audit_test_row(array $over): array
{
    return array_replace([
        'created_at' => '2026-12-07 12:00:00',
        'user_id' => 7,
        'ability' => 'uamswp/create-page',
        'post_id' => 0,
        'outcome' => 'ok',
        'input_hash' => sha1('[]'),
        'fields' => '',
        'message' => '',
        'duration_ms' => 0,
        'request_id' => 'abcdefgh-0000-4000-8000-000000000001',
    ], $over);
}

/** The SQL record() sends to find this request's attempt row for $ability. */
function audit_test_pending_query(string $ability): string
{
    return "SELECT id FROM wp_uamswp_mcp_audit WHERE request_id = 'abcdefgh-0000-4000-8000-000000000001' AND ability = '{$ability}' AND outcome = 'attempt' ORDER BY id DESC LIMIT 1";
}

describe('install and hooks', function (): void {
    it('creates the table through dbDelta, after loading the upgrade API from ABSPATH', function (): void {
        $dir = ABSPATH.'wp-admin/includes';
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/upgrade.php', "<?php\n\$GLOBALS['audit_test_upgrade_loaded'] = true;\n");
        $sql = [];
        Functions\when('dbDelta')->alias(static function (string $q) use (&$sql): array {
            $sql[] = $q;

            return [];
        });

        try {
            Audit_Log::install();
        } finally {
            unlink($dir.'/upgrade.php');
        }

        expect($GLOBALS['audit_test_upgrade_loaded'] ?? false)->toBeTrue()
            ->and($sql)->toHaveCount(1)
            ->and($sql[0])->toStartWith('CREATE TABLE wp_uamswp_mcp_audit (')
            ->and($sql[0])->toContain('request_id VARCHAR(64) NOT NULL DEFAULT \'\',')
            ->and($sql[0])->toEndWith(') DEFAULT CHARSET=utf8mb4;');
    });

    it('listens for invoked abilities and the daily purge, and schedules the purge an hour out', function (): void {
        Actions\expectAdded('wp_ability_invoked')->once()->with([Audit_Log::class, 'on_invoked'], 10, 2);
        Actions\expectAdded('uamswp_mcp_daily')->once()->with([Audit_Log::class, 'purge'], 10, 1);
        Functions\when('wp_next_scheduled')->justReturn(false);
        $scheduled = [];
        Functions\when('wp_schedule_event')->alias(static function ($time, $recurrence, $hook) use (&$scheduled): bool {
            $scheduled[] = [$time, $recurrence, $hook];

            return true;
        });

        $before = time();
        Audit_Log::hooks();
        $after = time();

        expect($scheduled)->toHaveCount(1)
            ->and($scheduled[0][0])->toBeGreaterThanOrEqual($before + 3600)
            ->and($scheduled[0][0])->toBeLessThanOrEqual($after + 3600)
            ->and(array_slice($scheduled[0], 1))->toBe(['daily', 'uamswp_mcp_daily']);
    });

    it('does not schedule the purge again when it is already scheduled', function (): void {
        Functions\when('wp_next_scheduled')->justReturn(1_800_000_000);
        Functions\expect('wp_schedule_event')->never();

        Audit_Log::hooks();
    });
});

describe('recorded and refused', function (): void {
    it('knows what has been recorded for this user in this request', function (): void {
        $this->db->vars = [null];
        expect(Audit_Log::recorded('uamswp/create-page'))->toBeFalse();

        Audit_Log::record('uamswp/create-page', [], ['ok' => true], 0.0);

        expect(Audit_Log::recorded('uamswp/create-page'))->toBeTrue()
            ->and(Audit_Log::recorded('uamswp/update-page'))->toBeFalse()
            ->and(Audit_Log::recorded('uamswp/create-pag'))->toBeFalse();
        $GLOBALS['audit_test_user'] = 8;
        expect(Audit_Log::recorded('uamswp/create-page'))->toBeFalse();
        $GLOBALS['audit_test_user'] = 77;
        expect(Audit_Log::recorded('uamswp/create-page'))->toBeFalse();
    });

    it('records a refused call once, with no duration', function (): void {
        $this->db->vars = [null];

        Audit_Log::refused('uamswp/create-page', ['title' => 'T'], new WP_Error('rest_forbidden', 'No.'));
        Audit_Log::refused('uamswp/create-page', ['title' => 'T'], new WP_Error('rest_forbidden', 'No.'));

        expect($this->db->of('insert'))->toBe([['insert', 'wp_uamswp_mcp_audit', audit_test_row([
            'outcome' => 'error',
            'input_hash' => sha1('{"title":"T"}'),
            'fields' => 'title',
            'message' => 'No.',
        ])]]);
    });

    it('leaves a refused call to another plugin alone', function (string $ability): void {
        Audit_Log::refused($ability, [], new WP_Error('rest_forbidden', 'No.'));

        expect($this->db->calls)->toBe([]);
    })->with(['another plugin' => 'other/uamswp/', 'no namespace' => 'create-page']);
});

describe('on_invoked', function (): void {
    it('writes an attempt row for an ability named by string or object', function (mixed $ability): void {
        Audit_Log::on_invoked($ability, ['post_id' => '41', 'fields' => ['a' => 1]]);

        expect($this->db->calls)->toBe([['insert', 'wp_uamswp_mcp_audit', audit_test_row([
            'post_id' => 41,
            'outcome' => 'attempt',
            'input_hash' => sha1('{"post_id":"41","fields":{"a":1}}'),
            'fields' => 'post_id,fields,fields.a',
        ])]]);
    })->with([
        'a name' => 'uamswp/create-page',
        'an ability' => fn () => new class extends WP_Ability
        {
            public function get_name(): string
            {
                return 'uamswp/create-page';
            }
        },
    ]);

    it('reads input that is not an array as no input', function (): void {
        Audit_Log::on_invoked('uamswp/create-page', 'not input');

        expect($this->db->of('insert'))->toBe([['insert', 'wp_uamswp_mcp_audit', audit_test_row(['outcome' => 'attempt'])]]);
    });

    it('reads a name that is not a string as text', function (): void {
        Audit_Log::on_invoked(new class
        {
            public function get_name(): string
            {
                return 'other/x';
            }
        });
        Audit_Log::on_invoked(5);

        expect($this->db->calls)->toBe([]);
    });

    it('writes nothing for another plugin, or for an ability already recorded', function (): void {
        Audit_Log::on_invoked('other/uamswp/');
        $this->db->vars = [null];
        Audit_Log::record('uamswp/create-page', [], ['ok' => true], 0.0);
        $this->db->calls = [];

        Audit_Log::on_invoked('uamswp/create-page');

        expect($this->db->calls)->toBe([]);
    });
});

describe('record', function (): void {
    it('fills in this request\'s attempt row', function (float $seconds, int $ms): void {
        $this->db->vars = ['12'];
        $long = str_repeat('x', 1999).'yz';

        Audit_Log::record('uamswp/update-page', ['post_id' => 41, 'fields' => ['a' => 1]], new WP_Error('uamswp_bad', $long), $seconds);

        expect($this->db->calls)->toBe([
            ['get_var', audit_test_pending_query('uamswp/update-page')],
            ['update', 'wp_uamswp_mcp_audit', [
                'outcome' => 'error',
                'post_id' => 41,
                'message' => str_repeat('x', 1999).'y',
                'duration_ms' => $ms,
                'fields' => 'post_id,fields,fields.a',
                'input_hash' => sha1('{"post_id":41,"fields":{"a":1}}'),
            ], ['id' => 12]],
        ])->and($this->meta)->toBe([]);
    })->with([
        'rounded down' => [1.0004, 1000],
        'rounded up' => [1.0006, 1001],
    ]);

    it('writes a new row when there is no attempt row, and marks the post', function (float $seconds, int $ms): void {
        $this->db->vars = [null];
        $long = 'ab'.str_repeat('x', 1999);

        Audit_Log::record('uamswp/update-page', ['post_id' => 41], ['post_id' => '41'], $seconds, $long);

        expect($this->db->of('insert'))->toBe([['insert', 'wp_uamswp_mcp_audit', audit_test_row([
            'ability' => 'uamswp/update-page',
            'post_id' => 41,
            'input_hash' => sha1('{"post_id":41}'),
            'fields' => 'post_id',
            'message' => 'ab'.str_repeat('x', 1998),
            'duration_ms' => $ms,
        ])]])
            ->and($this->meta)->toHaveCount(1)
            ->and(array_slice($this->meta[0], 0, 2))->toBe([41, '_uamswp_mcp_origin']);
        $marker = json_decode($this->meta[0][2], true);
        expect(array_keys($marker))->toBe(['user', 'ability', 'time'])
            ->and($marker['user'])->toBe(7)
            ->and($marker['ability'])->toBe('uamswp/update-page')
            ->and(abs($marker['time'] - time()))->toBeLessThanOrEqual(2);
    })->with([
        'rounded down' => [1.0004, 1000],
        'rounded up' => [1.0006, 1001],
    ]);

    it('names the outcome', function (mixed $result, array $input, string $outcome): void {
        $this->db->vars = [null];

        Audit_Log::record('uamswp/get-content', $input, $result, 0.0);

        expect($this->db->of('insert')[0][2]['outcome'])->toBe($outcome)
            ->and($this->db->of('insert')[0][2]['message'])->toBe($result instanceof WP_Error ? 'Bad.' : '');
    })->with([
        'an error' => [new WP_Error('uamswp_bad', 'Bad.'), [], 'error'],
        'held for review' => [['held_for_review' => true], ['dry_run' => true], 'held'],
        'not held' => [['held_for_review' => false], [], 'ok'],
        'not an array, with a held flag in the input' => ['done', ['held_for_review' => true], 'ok'],
        'a dry run' => [['post_id' => 0], ['dry_run' => true], 'dry_run'],
        'not a dry run' => [[], ['dry_run' => false], 'ok'],
    ]);

    it('takes the post from the result, else from the input, else none', function (mixed $result, array $input, int $post_id): void {
        $this->db->vars = ['3'];

        Audit_Log::record('uamswp/get-content', $input, $result, 0.0);

        expect($this->db->of('update')[0][2]['post_id'])->toBe($post_id);
    })->with([
        'the result' => [['post_id' => '41'], ['post_id' => 9], 41],
        'a result with none' => [['post_id' => 0], ['post_id' => '9'], 9],
        'a result that is not an array' => [new WP_Error('x', 'y'), ['post_id' => 9], 9],
        'neither' => [[], [], 0],
    ]);

    it('marks a changed post only after a successful write that names one', function (string $ability, mixed $result): void {
        $this->db->vars = [null];

        Audit_Log::record($ability, [], $result, 0.0);

        expect($this->meta)->toBe([]);
    })->with([
        'a read' => ['uamswp/get-content', ['post_id' => 41]],
        'a list' => ['uamswp/list-pages', ['post_id' => 41]],
        'an error' => ['uamswp/update-page', new WP_Error('x', 'y')],
        'no post' => ['uamswp/update-page', ['post_id' => 0]],
        'held for review' => ['uamswp/update-page', ['post_id' => 41, 'held_for_review' => true]],
    ]);
});

describe('hash, field names and request id', function (): void {
    it('hashes input that cannot be encoded as JSON from its serialized form', function (): void {
        Functions\when('wp_json_encode')->justReturn(false);

        Audit_Log::on_invoked('uamswp/create-page', ['title' => 'T']);

        expect($this->db->of('insert')[0][2]['input_hash'])->toBe(sha1(serialize(['title' => 'T'])));
    });

    it('lists only the top-level names when fields is not a list', function (): void {
        Audit_Log::on_invoked('uamswp/create-page', ['title' => 'T', 'fields' => 'x']);

        expect($this->db->of('insert')[0][2]['fields'])->toBe('title,fields');
    });

    it('lists a field by its numeric index', function (): void {
        Audit_Log::on_invoked('uamswp/create-page', ['fields' => ['b', 'c']]);

        expect($this->db->of('insert')[0][2]['fields'])->toBe('fields,fields.0,fields.1');
    });

    it('keeps one request id for the request', function (): void {
        Audit_Log::on_invoked('uamswp/create-page');
        Audit_Log::on_invoked('uamswp/update-page');

        expect(array_map(static fn (array $c): string => $c[2]['request_id'], $this->db->of('insert')))
            ->toBe(['abcdefgh-0000-4000-8000-000000000001', 'abcdefgh-0000-4000-8000-000000000001']);
    });

    it('prefixes the request id with the MCP session id', function (): void {
        $_SERVER['HTTP_MCP_SESSION_ID'] = ' s<b>1 ';
        Functions\when('wp_unslash')->alias(static fn ($v) => $v);
        Functions\when('sanitize_text_field')->alias(static fn (string $v): string => trim(strip_tags($v)));

        Audit_Log::on_invoked('uamswp/create-page');

        expect($this->db->of('insert')[0][2]['request_id'])->toBe('s1:abcdefgh');
    });
});

describe('purge and recent', function (): void {
    it('deletes rows older than the retention setting', function (): void {
        Functions\when('get_option')->alias(static fn ($name, $default = false) => $name === Plugin::OPTION ? ['audit_retention' => '3'] : $default);

        $before = time();
        Audit_Log::purge();
        $after = time();

        $queries = $this->db->of('query');
        expect($queries)->toHaveCount(1);
        $allowed = array_map(
            static fn (int $t): string => "DELETE FROM wp_uamswp_mcp_audit WHERE created_at < '".gmdate('Y-m-d H:i:s', $t - 3 * 86400)."'",
            range($before, $after)
        );
        expect($allowed)->toContain($queries[0][1]);
    });

    it('reads the newest rows, for one user when asked', function (): void {
        $this->db->results = [[['id' => 2]], [['id' => 1]]];

        $all = Audit_Log::recent();
        $mine = Audit_Log::recent(5, 7);

        expect($all)->toBe([['id' => 2]])
            ->and($mine)->toBe([['id' => 1]])
            ->and($this->db->of('get_results'))->toBe([
                ['get_results', 'SELECT * FROM wp_uamswp_mcp_audit ORDER BY id DESC LIMIT 100', 'ARRAY_A'],
                ['get_results', 'SELECT * FROM wp_uamswp_mcp_audit WHERE user_id = 7 ORDER BY id DESC LIMIT 5', 'ARRAY_A'],
            ]);
    });

    it('reads no rows as an empty list', function (): void {
        $this->db->results = [null];

        expect(Audit_Log::recent())->toBe([]);
    });
});
