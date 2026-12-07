<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;

/**
 * Audit_Log: one row per tool call (who, which tool, which post, outcome,
 * time), never the payload, plus the "AI-assisted" mark on records a tool
 * changed and the purge of old rows.
 *
 * Audit_Log::recorded() remembers ability and user pairs for the whole PHP
 * process, so each test logs in a user of its own. on_invoked() is WordPress
 * 7.1's hook; the test site runs 7.0, so these tests call it directly.
 *
 * The class is loaded by Plugin::boot() before any test runs, so no mutation
 * run can reach it. Hand mutations, each applied alone and reverted, every one
 * failing at least one test here (October 8, 2026, PHP 8.4, WordPress 7.0.6):
 * - record() calling every result 'ok', ignoring held_for_review, or ignoring
 *   dry_run;
 * - record() taking the post from the input before the result;
 * - record() inserting a new row instead of upgrading the pending attempt;
 * - record() storing more than 2,000 characters of message;
 * - the "AI-assisted" mark set on errors, on reads (get and list tools), or
 *   not at all;
 * - refused() and on_invoked() ignoring the uamswp/ prefix or a row already
 *   recorded;
 * - field_names() leaving out the fields.* names;
 * - purge() using the wrong side of the cutoff, or ignoring the retention
 *   setting;
 * - hooks() scheduling the daily purge again when it is already scheduled.
 *
 * @see includes/services/class-audit-log.php
 */
final class AuditLogTest extends IntegrationTestCase {

	/** @var int */
	private $user;

	public function set_up(): void {
		parent::set_up();
		Audit_Log::install();
		$this->user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user );
	}

	/** @return list<array<string, string>> this test user's rows, newest first */
	private function rows(): array {
		return Audit_Log::recent( 50, $this->user );
	}

	#[DataProvider('outcomes')]
	public function test_each_outcome_is_recorded_as_such( array $input, $result, string $outcome, string $message ): void {
		Audit_Log::record( 'uamswp/update-page', $input, $result, 0.25 );

		$row = $this->rows()[0];
		$this->assertSame( $outcome, $row['outcome'] );
		$this->assertSame( $message, $row['message'] );
		$this->assertSame( '250', $row['duration_ms'] );
		$this->assertSame( 'uamswp/update-page', $row['ability'] );
		$this->assertSame( (string) $this->user, $row['user_id'] );
		$this->assertEqualsWithDelta( time(), strtotime( $row['created_at'] . ' UTC' ), 5 );
	}

	public static function outcomes(): array {
		return array(
			'ok'      => array( array( 'title' => 'T' ), array( 'post_id' => 0 ), 'ok', '' ),
			'error'   => array( array( 'title' => 'T' ), new WP_Error( 'x', 'Bad title.' ), 'error', 'Bad title.' ),
			'held'    => array( array( 'title' => 'T' ), array( 'held_for_review' => true, 'change_id' => 3 ), 'held', '' ),
			'dry run' => array( array( 'title' => 'T', 'dry_run' => true ), array( 'dry_run' => true ), 'dry_run', '' ),
			'held wins over dry run' => array( array( 'dry_run' => true ), array( 'held_for_review' => true ), 'held', '' ),
		);
	}

	public function test_the_post_comes_from_the_result_then_the_input(): void {
		Audit_Log::record( 'uamswp/update-page', array( 'post_id' => 11 ), array( 'post_id' => 22 ), 0.0 );
		Audit_Log::record( 'uamswp/update-post', array( 'post_id' => '33' ), array( 'ok' => true ), 0.0 );
		Audit_Log::record( 'uamswp/describe-site', array(), array( 'ok' => true ), 0.0 );

		$this->assertSame( array( '0', '33', '22' ), wp_list_pluck( $this->rows(), 'post_id' ) );
	}

	public function test_the_payload_is_never_stored_only_its_hash_and_field_names(): void {
		$input = array(
			'post_id' => 5,
			'title'   => 'Patient Jane Roe, DOB 1970-01-01',
			'fields'  => array(
				'physician_npi' => '1234567890',
				7               => 'x',
			),
		);

		Audit_Log::record( 'uamswp/update-provider', $input, array( 'post_id' => 5 ), 0.0 );

		$row = $this->rows()[0];
		$this->assertSame( 'post_id,title,fields,fields.physician_npi,fields.7', $row['fields'] );
		$this->assertSame( sha1( wp_json_encode( $input ) ), $row['input_hash'] );
		$all = implode( '|', $row );
		$this->assertStringNotContainsString( 'Jane Roe', $all );
		$this->assertStringNotContainsString( '1234567890', $all );
	}

	public function test_input_that_cannot_be_encoded_still_gets_a_hash_of_its_own(): void {
		// wp_json_encode() returns false for NAN and INF.
		Audit_Log::record( 'uamswp/update-page', array( 'n' => NAN ), array(), 0.0 );
		Audit_Log::record( 'uamswp/update-post', array( 'n' => INF ), array(), 0.0 );

		$hashes = wp_list_pluck( $this->rows(), 'input_hash' );
		$this->assertCount( 2, array_unique( $hashes ) );
		$this->assertSame( array( sha1( serialize( array( 'n' => INF ) ) ), sha1( serialize( array( 'n' => NAN ) ) ) ), $hashes );
	}

	public function test_a_long_message_is_cut_at_2000_characters(): void {
		Audit_Log::record( 'uamswp/update-page', array(), new WP_Error( 'x', str_repeat( 'é', 2001 ) ), 0.0 );

		$this->assertSame( str_repeat( 'é', 2000 ), $this->rows()[0]['message'] );
	}

	public function test_a_successful_change_marks_the_record_as_ai_assisted(): void {
		$post = self::factory()->post->create();

		Audit_Log::record( 'uamswp/update-page', array(), array( 'post_id' => $post ), 0.0 );

		$mark = json_decode( get_post_meta( $post, Audit_Log::META, true ), true );
		$this->assertSame( array( 'user', 'ability', 'time' ), array_keys( $mark ) );
		$this->assertSame( $this->user, $mark['user'] );
		$this->assertSame( 'uamswp/update-page', $mark['ability'] );
		$this->assertEqualsWithDelta( time(), $mark['time'], 5 );
		$this->assertSame( '_uamswp_mcp_origin', Audit_Log::META );
	}

	#[DataProvider('unmarked')]
	public function test_errors_reads_and_previews_leave_no_mark( string $ability, array $input, bool $error ): void {
		$post   = self::factory()->post->create();
		$result = $error ? new WP_Error( 'x', 'No.' ) : array( 'post_id' => $post );

		Audit_Log::record( $ability, $input + array( 'post_id' => $post ), $result, 0.0 );

		$this->assertSame( '', get_post_meta( $post, Audit_Log::META, true ) );
	}

	public static function unmarked(): array {
		return array(
			'error'    => array( 'uamswp/update-page', array(), true ),
			'get tool' => array( 'uamswp/get-content', array(), false ),
			'list'     => array( 'uamswp/list-kb-topics', array(), false ),
			'dry run'  => array( 'uamswp/update-page', array( 'dry_run' => true ), false ),
		);
	}

	public function test_a_refused_call_is_logged_once_and_only_for_these_tools(): void {
		$why = new WP_Error( 'uamswp_forbidden', 'Not allowed.' );

		$this->assertFalse( Audit_Log::recorded( 'uamswp/create-page' ) );
		Audit_Log::refused( 'uamswp/create-page', array( 'title' => 'T' ), $why );
		Audit_Log::refused( 'uamswp/create-page', array( 'title' => 'T' ), $why );
		Audit_Log::refused( 'other/create-page', array(), $why );

		$this->assertTrue( Audit_Log::recorded( 'uamswp/create-page' ) );
		$this->assertFalse( Audit_Log::recorded( 'uamswp/update-page' ) );
		$this->assertSame( array( 'uamswp/create-page' ), wp_list_pluck( $this->rows(), 'ability' ) );
		$this->assertSame( 'error', $this->rows()[0]['outcome'] );
		$this->assertSame( 'Not allowed.', $this->rows()[0]['message'] );
	}

	public function test_recorded_is_per_user(): void {
		Audit_Log::record( 'uamswp/update-page', array(), array(), 0.0 );
		wp_set_current_user( self::factory()->user->create() );

		$this->assertFalse( Audit_Log::recorded( 'uamswp/update-page' ) );
	}

	public function test_an_invoked_call_leaves_an_attempt_that_the_result_upgrades(): void {
		$tool = new class() {
			public function get_name(): string {
				return 'uamswp/update-page';
			}
		};

		Audit_Log::on_invoked( $tool, array( 'post_id' => 9, 'title' => 'T' ) );
		$attempt = $this->rows();
		Audit_Log::record( 'uamswp/update-page', array( 'post_id' => 9, 'title' => 'T', 'fields' => array( 'a' => 1 ) ), new WP_Error( 'x', 'Failed.' ), 1.5 );
		$after = $this->rows();

		$this->assertCount( 1, $attempt );
		$this->assertSame( 'attempt', $attempt[0]['outcome'] );
		$this->assertSame( '9', $attempt[0]['post_id'] );
		$this->assertSame( 'post_id,title', $attempt[0]['fields'] );
		$this->assertCount( 1, $after, 'the attempt row is upgraded, not joined by a second row' );
		$this->assertSame( $attempt[0]['id'], $after[0]['id'] );
		$this->assertSame( 'error', $after[0]['outcome'] );
		$this->assertSame( 'Failed.', $after[0]['message'] );
		$this->assertSame( '1500', $after[0]['duration_ms'] );
		$this->assertSame( 'post_id,title,fields,fields.a', $after[0]['fields'] );
		$this->assertSame( sha1( wp_json_encode( array( 'post_id' => 9, 'title' => 'T', 'fields' => array( 'a' => 1 ) ) ) ), $after[0]['input_hash'] );
		$this->assertSame( $attempt[0]['request_id'], $after[0]['request_id'] );
	}

	public function test_an_upgraded_attempt_takes_the_result_post(): void {
		Audit_Log::on_invoked( 'uamswp/create-page', array() );
		Audit_Log::record( 'uamswp/create-page', array(), array( 'post_id' => 44 ), 0.0 );

		$this->assertSame( '44', $this->rows()[0]['post_id'] );
		$this->assertSame( 'ok', $this->rows()[0]['outcome'] );
	}

	public function test_on_invoked_skips_other_tools_and_calls_already_recorded(): void {
		Audit_Log::on_invoked( 'other/update-page', array() );
		Audit_Log::refused( 'uamswp/update-page', array(), new WP_Error( 'x', 'No.' ) );
		Audit_Log::on_invoked( 'uamswp/update-page', 'not an array' );

		$this->assertSame( array( 'error' ), wp_list_pluck( $this->rows(), 'outcome' ) );
	}

	public function test_on_invoked_takes_a_name_or_a_tool_and_any_input(): void {
		Audit_Log::on_invoked( 'uamswp/get-content', 'not an array' );

		$row = $this->rows()[0];
		$this->assertSame( 'uamswp/get-content', $row['ability'] );
		$this->assertSame( '', $row['fields'] );
		$this->assertSame( sha1( wp_json_encode( array() ) ), $row['input_hash'] );
	}

	public function test_purge_removes_rows_older_than_the_retention(): void {
		global $wpdb;
		update_option( Plugin::OPTION, array( 'audit_retention' => 30 ) );
		$ids = array();
		foreach ( array( 31, 29, 0 ) as $days ) {
			Audit_Log::record( "uamswp/age-{$days}", array(), array(), 0.0 );
			$id    = (int) $wpdb->insert_id;
			$ids[] = $id;
			$wpdb->update( Audit_Log::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS - ( $days ? 60 : 0 ) ) ), array( 'id' => $id ) );
		}

		Audit_Log::purge();

		$left = array_map( 'intval', wp_list_pluck( $this->rows(), 'id' ) );
		$this->assertNotContains( $ids[0], $left );
		$this->assertContains( $ids[1], $left );
		$this->assertContains( $ids[2], $left );
	}

	public function test_purge_uses_the_default_retention_of_180_days(): void {
		global $wpdb;
		delete_option( Plugin::OPTION );
		Audit_Log::record( 'uamswp/old', array(), array(), 0.0 );
		$old = (int) $wpdb->insert_id;
		Audit_Log::record( 'uamswp/kept', array(), array(), 0.0 );
		$kept = (int) $wpdb->insert_id;
		$wpdb->update( Audit_Log::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 181 * DAY_IN_SECONDS ) ), array( 'id' => $old ) );
		$wpdb->update( Audit_Log::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 179 * DAY_IN_SECONDS ) ), array( 'id' => $kept ) );

		Audit_Log::purge();

		$this->assertSame( array( $kept ), array_map( 'intval', wp_list_pluck( $this->rows(), 'id' ) ) );
	}

	public function test_hooks_listen_for_invocations_and_schedule_one_daily_purge(): void {
		wp_clear_scheduled_hook( 'uamswp_mcp_daily' );
		remove_action( 'wp_ability_invoked', array( Audit_Log::class, 'on_invoked' ), 10 );

		Audit_Log::hooks();
		$first = wp_next_scheduled( 'uamswp_mcp_daily' );
		Audit_Log::hooks();

		$this->assertSame( 10, has_action( 'wp_ability_invoked', array( Audit_Log::class, 'on_invoked' ) ) );
		$this->assertSame( 10, has_action( 'uamswp_mcp_daily', array( Audit_Log::class, 'purge' ) ) );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $first, 5 );
		$this->assertSame( $first, wp_next_scheduled( 'uamswp_mcp_daily' ) );
		$this->assertSame( 'daily', wp_get_schedule( 'uamswp_mcp_daily' ) );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn ( $hooks ) => isset( $hooks['uamswp_mcp_daily'] ) ) );
		wp_clear_scheduled_hook( 'uamswp_mcp_daily' );
	}

	/*
	 * WordPress refuses a duplicate event within ten minutes of an existing
	 * one, which would hide a second schedule in a fast test; one scheduled
	 * five minutes from now stands in for a later page load.
	 */
	public function test_hooks_leave_an_existing_daily_purge_alone(): void {
		wp_clear_scheduled_hook( 'uamswp_mcp_daily' );
		$when = time() + 300;
		wp_schedule_event( $when, 'daily', 'uamswp_mcp_daily' );

		Audit_Log::hooks();

		$this->assertSame( $when, wp_next_scheduled( 'uamswp_mcp_daily' ) );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn ( $hooks ) => isset( $hooks['uamswp_mcp_daily'] ) ) );
		wp_clear_scheduled_hook( 'uamswp_mcp_daily' );
	}

	public function test_recent_rows_by_user_newest_first_with_a_limit(): void {
		foreach ( array( 'a', 'b', 'c' ) as $n ) {
			Audit_Log::record( "uamswp/{$n}", array(), array(), 0.0 );
		}
		$other = self::factory()->user->create();
		wp_set_current_user( $other );
		Audit_Log::record( 'uamswp/other', array(), array(), 0.0 );

		$this->assertSame( array( 'uamswp/c', 'uamswp/b', 'uamswp/a' ), wp_list_pluck( Audit_Log::recent( 50, $this->user ), 'ability' ) );
		$this->assertSame( array( 'uamswp/c', 'uamswp/b' ), wp_list_pluck( Audit_Log::recent( 2, $this->user ), 'ability' ) );
		$this->assertSame( 'uamswp/other', Audit_Log::recent( 1 )[0]['ability'] );
	}
}
