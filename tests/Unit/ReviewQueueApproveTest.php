<?php

/**
 * Services\Review_Queue::approve() when the tool fails: whether the change can
 * still be undone depends on whether anything was saved first (#26).
 *
 * The table is a one-row stand-in for $wpdb; the storage itself is the
 * Integration suite's to test. The stand-in ability calls the real
 * record_applied(), as Abilities\Registry does after a write.
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Review_Queue;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';
require_once dirname(__DIR__).'/Support/WpAbilityStandIn.php';

/** One held change, as $wpdb would read and update it. */
final class ReviewQueueApproveTestDb
{
    public string $prefix = 'wp_';

    /** @var array<string, mixed> */
    public array $row = ['id' => '7', 'user_id' => '3', 'ability' => 'uamswp/update-page', 'status' => 'held', 'input' => '{}', 'message' => ''];

    public function prepare(string $query, mixed ...$args): string
    {
        return $query;
    }

    /** @return array<string, mixed> */
    public function get_row(string $query, string $output): array
    {
        return $this->row;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $where
     */
    public function update(string $table, array $data, array $where): int
    {
        $this->row = array_merge($this->row, $data);

        return 1;
    }
}

/** Approve change 7 with a tool that saves post 41 or nothing, then returns $result. */
function review_queue_approve_test_run(bool $saves, mixed $result): ReviewQueueApproveTestDb
{
    $db = new ReviewQueueApproveTestDb;
    $GLOBALS['wpdb'] = $db;
    defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

    Functions\when('get_current_user_id')->justReturn(5);
    Functions\when('wp_set_current_user')->justReturn(null);
    Functions\when('current_time')->justReturn('2026-12-04 12:00:00');
    Functions\when('maybe_serialize')->alias('serialize');
    Functions\when('wp_get_ability')->justReturn(new class($saves, $result) extends WP_Ability
    {
        public function __construct(private bool $saves, private mixed $result) {}

        public function execute(mixed $input): mixed
        {
            if ($this->saves) {
                Review_Queue::record_applied('uamswp/update-page', [], ['before' => [41 => []], 'created' => []]);
            }

            return $this->result;
        }
    });
    Patchwork\redefine([Audit_Log::class, 'record'], static function (): void {});

    Review_Queue::approve(7);

    return $db;
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('keeps a change that failed after saving applied, with the error, so it can be undone', function (): void {
    $db = review_queue_approve_test_run(true, new WP_Error('uamswp_exception', 'Saved, but a later step failed.'));

    expect($db->row['status'])->toBe('applied')
        ->and($db->row['message'])->toBe('Saved, but a later step failed.')
        ->and($db->row['journal'])->not->toBeEmpty()
        ->and($db->row['reviewed_by'])->toBe(5);
});

it('marks a change that failed without saving as failed', function (): void {
    $db = review_queue_approve_test_run(false, new WP_Error('uamswp_exception', 'Nothing was saved.'));

    expect($db->row['status'])->toBe('failed')
        ->and($db->row['message'])->toBe('Nothing was saved.');
});

it('marks a successful change applied, whether or not the journal saw a write', function (bool $saves): void {
    $db = review_queue_approve_test_run($saves, ['post_id' => 41]);

    expect($db->row['status'])->toBe('applied')
        ->and($db->row['message'])->toBe('');
})->with([true, false]);

// cspell:ignore wpdb
