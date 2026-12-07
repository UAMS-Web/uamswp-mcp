<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;

/**
 * Review_Queue: which calls are held for review, what is stored, and approve,
 * reject and undo with every refusal they make.
 *
 * AbilitiesRegisterTest walks the whole flow once through the tools; this file
 * pins each method on its own, including the paths that flow never reaches.
 *
 * The class is loaded by Plugin::boot() before any test runs, so no mutation
 * run can reach it. Hand mutations, each applied alone and reverted, every one
 * failing at least one test here (October 8, 2026, PHP 8.4, WordPress 7.0.6):
 * - LIVE without 'future'; holdable() without 'update-' or without
 *   'reorder-people'; short_name() without its uamswp/ check (#55);
 *   live_targets() ignoring dry_run or ignoring $approving;
 * - the set-status rule without its status check, or without its post_id
 *   check;
 * - record_applied() storing an empty journal;
 * - approve() accepting a change that is not held, not switching to the
 *   requester, or leaving a change that applied nothing as held;
 * - reject() accepting a change that is not held;
 * - undo() ignoring changed_since(), trashing a post already in the trash,
 *   or not restoring the snapshots.
 *
 * @see includes/services/class-review-queue.php
 */
final class ReviewQueueTest extends IntegrationTestCase {

	/** @var int */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		wp_get_abilities();
		Review_Queue::install();
		Audit_Log::install();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	private function page( string $status, string $title = 'Page' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => $status,
				'post_title'  => $title,
				'post_date'   => 'future' === $status ? gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) : current_time( 'mysql' ),
			)
		);
	}

	/** @return list<string> abilities in this user's audit rows, newest first */
	private static function audited( int $user ): array {
		return array_values( wp_list_pluck( Audit_Log::recent( 50, $user ), 'ability' ) );
	}

	#[DataProvider('holdable_abilities')]
	public function test_only_write_tools_that_reach_live_content_are_held( string $ability, bool $held ): void {
		$live = $this->page( 'publish' );

		$this->assertSame( $held ? array( $live ) : array(), Review_Queue::live_targets( $ability, array( 'post_id' => $live ) ) );
	}

	public static function holdable_abilities(): array {
		return array(
			'update-page'        => array( 'uamswp/update-page', true ),
			'update-provider'    => array( 'uamswp/update-provider', true ),
			'set-status'         => array( 'uamswp/set-status', true ),
			'trash-content'      => array( 'uamswp/trash-content', true ),
			'reorder-people'     => array( 'uamswp/reorder-people', true ),
			'create-page'        => array( 'uamswp/create-page', false ),
			'get-content'        => array( 'uamswp/get-content', false ),
			// Only a uamswp/ name has a short name (#55): these slice to update-page without the check.
			'another namespace'  => array( 'evilwp/update-page', false ),
			'no namespace'       => array( 'abcdefgupdate-page', false ),
			'shorter namespace'  => array( 'other/update-page', false ),
		);
	}

	public function test_live_means_published_or_scheduled(): void {
		$targets = array();
		foreach ( array( 'publish', 'future', 'draft', 'pending', 'private' ) as $status ) {
			$id                = $this->page( $status );
			$targets[ $status ] = Review_Queue::live_targets( 'uamswp/update-page', array( 'post_id' => (string) $id ) );
			$this->assertSame( in_array( $status, array( 'publish', 'future' ), true ) ? array( $id ) : array(), $targets[ $status ], $status );
		}
	}

	public function test_a_dry_run_and_a_call_without_a_post_are_never_held(): void {
		$live = $this->page( 'publish' );

		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/update-page', array( 'post_id' => $live, 'dry_run' => true ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/update-page', array() ) );
	}

	public function test_reordering_people_counts_every_live_person_once(): void {
		$a     = $this->page( 'publish' );
		$b     = $this->page( 'publish' );
		$draft = $this->page( 'draft' );

		$this->assertSame( array( $a, $b ), Review_Queue::live_targets( 'uamswp/reorder-people', array( 'post_id' => $a, 'ordered_ids' => array( (string) $b, $draft, $a ) ) ) );
		$this->assertSame( array( $b ), Review_Queue::live_targets( 'uamswp/reorder-people', array( 'ordered_ids' => $b ) ) );
	}

	public function test_a_link_is_held_when_either_end_is_live(): void {
		$live  = $this->page( 'publish' );
		$draft = $this->page( 'draft' );
		$in    = static function ( $from, $to ): array {
			return array( 'from_type' => 'page', 'from' => $from, 'to_type' => 'page', 'to' => $to );
		};

		$this->assertSame( array( $live ), Review_Queue::live_targets( 'uamswp/link-content', $in( $draft, $live ) ) );
		$this->assertSame( array( $live ), Review_Queue::live_targets( 'uamswp/link-content', $in( $live, 999999 ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/link-content', $in( $draft, $draft ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/link-content', array() ) );
	}

	/**
	 * Find-a-Doc writes the other side of physician_locations into the linked location on save,
	 * whatever the provider's status, so a draft provider that names a published location changes
	 * the location; the same holds for every mirrored field (Clinical_Types::mirrored()). Without ACF
	 * loaded the field has no definition and is known by name, as Clinical_Types::mirrored() knows it.
	 */
	public function test_a_mirrored_link_from_a_draft_to_a_live_record_is_held(): void {
		// Without Find-a-Doc, register its two types for this test only, so no later test sees them.
		$registered = array();
		foreach ( array( 'provider', 'location' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				register_post_type( $type, array( 'public' => true ) );
				$registered[] = $type;
			}
		}
		try {
			$this->assert_mirrored_links_are_held();
		} finally {
			foreach ( $registered as $type ) {
				unregister_post_type( $type );
			}
		}
	}

	private function assert_mirrored_links_are_held(): void {
		$live  = self::factory()->post->create( array( 'post_type' => 'location', 'post_status' => 'publish' ) );
		$draft = self::factory()->post->create( array( 'post_type' => 'location', 'post_status' => 'draft' ) );
		$mine  = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'draft' ) );

		// Creating a draft provider at a live location is held for the location, by id or by reference.
		$this->assertSame( array( $live ), Review_Queue::live_targets( 'uamswp/create-provider', array( 'title' => 'Dr', 'fields' => array( 'physician_locations' => array( (string) $live, $draft ) ) ) ) );
		$this->assertSame( array( $live ), Review_Queue::live_targets( 'uamswp/create-provider', array( 'fields' => array( 'physician_locations' => get_post_field( 'post_name', $live ) ) ) ) );
		// Links to draft records only, a field that is not mirrored, and a reference that does not resolve are applied now.
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/create-provider', array( 'fields' => array( 'physician_locations' => array( $draft ) ) ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/create-provider', array( 'fields' => array( 'physician_first_name' => 'Jane' ) ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/create-provider', array( 'fields' => array( 'physician_locations' => array( 999999, '' ) ) ) ) );
		// Dropping a live location from a draft provider rewrites the location too.
		update_post_meta( $mine, 'physician_locations', array( (string) $live ) );
		$this->assertSame( array( $live ), Review_Queue::live_targets( 'uamswp/update-provider', array( 'post_id' => $mine, 'fields' => array( 'physician_locations' => array( $draft ) ) ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/update-provider', array( 'post_id' => $mine, 'title' => 'Dr' ) ) );
		// Other tools, and dry runs, are unchanged.
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/create-page', array( 'fields' => array( 'physician_locations' => array( $live ) ) ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/create-provider', array( 'dry_run' => true, 'fields' => array( 'physician_locations' => array( $live ) ) ) ) );
	}

	public function test_publishing_or_scheduling_a_draft_is_held(): void {
		$draft = $this->page( 'draft' );

		$this->assertSame( array( $draft ), Review_Queue::live_targets( 'uamswp/set-status', array( 'post_id' => (string) $draft, 'status' => 'publish' ) ) );
		$this->assertSame( array( $draft ), Review_Queue::live_targets( 'uamswp/set-status', array( 'post_id' => $draft, 'status' => 'future' ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/set-status', array( 'post_id' => $draft, 'status' => 'pending' ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/set-status', array( 'post_id' => $draft ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/set-status', array( 'status' => 'publish' ) ) );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/update-page', array( 'post_id' => $draft, 'status' => 'publish' ) ) );
	}

	public function test_hold_stores_the_call_and_explains_it(): void {
		$a = $this->page( 'publish', 'Clinic Hours' );
		$b = $this->page( 'publish', 'Parking' );

		$out = Review_Queue::hold( 'uamswp/update-page', array( 'post_id' => $a, 'title' => 'New' ), array( $a, $b ), array( 'dry_run' => true, 'n' => 1 ) );
		$row = Review_Queue::get( $out['change_id'] );

		$this->assertSame(
			array(
				'held_for_review' => true,
				'change_id'       => $out['change_id'],
				'targets'         => array( $a, $b ),
				'message'         => "Not applied yet: this changes live content (#{$a} Clinic Hours; #{$b} Parking), so an administrator must approve it in Tools > AI Changes. Change #{$out['change_id']}.",
				'preview'         => array( 'dry_run' => true, 'n' => 1 ),
			),
			$out
		);
		$this->assertGreaterThan( 0, $out['change_id'] );
		$this->assertSame( 'held', $row['status'] );
		$this->assertSame( (string) $this->admin, $row['user_id'] );
		$this->assertSame( 'uamswp/update-page', $row['ability'] );
		$this->assertSame( "{$a},{$b}", $row['target_ids'] );
		$this->assertSame( array( 'post_id' => $a, 'title' => 'New' ), json_decode( $row['input'], true ) );
		$this->assertSame( array( 'dry_run' => true, 'n' => 1 ), json_decode( $row['preview'], true ) );
		$this->assertNull( $row['journal'] );
		$this->assertEqualsWithDelta( time(), strtotime( $row['created_at'] . ' UTC' ), 5 );
	}

	public function test_record_applied_skips_a_call_that_changed_nothing(): void {
		global $wpdb;
		$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Review_Queue::table() );

		$this->assertSame( 0, Review_Queue::record_applied( 'uamswp/update-page', array(), array( 'before' => array(), 'created' => array(), 'after' => array() ) ) );
		$this->assertSame( $rows, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Review_Queue::table() ) );
	}

	public function test_record_applied_stores_the_journal_and_every_touched_post(): void {
		$journal = array( 'before' => array( 11 => array( 'x' ) ), 'created' => array( 12, 13 ), 'after' => array( 11 => 'h' ) );

		$id  = Review_Queue::record_applied( 'uamswp/create-page', array( 'title' => 'T' ), $journal );
		$row = Review_Queue::get( $id );

		$this->assertSame( 'applied', $row['status'] );
		$this->assertSame( '11,12,13', $row['target_ids'] );
		$this->assertSame( $journal, maybe_unserialize( $row['journal'] ) );
		$this->assertSame( array( 'title' => 'T' ), json_decode( $row['input'], true ) );
		$this->assertSame( (string) $this->admin, $row['user_id'] );
	}

	public function test_get_list_and_count(): void {
		$ids = array();
		foreach ( array( 'held', 'held', 'applied', 'held' ) as $status ) {
			$ids[] = Review_Queue::record_applied( 'uamswp/create-page', array(), array( 'before' => array(), 'created' => array( 1 ), 'after' => array() ) );
			$GLOBALS['wpdb']->update( Review_Queue::table(), array( 'status' => $status ), array( 'id' => end( $ids ) ) );
		}

		$this->assertNull( Review_Queue::get( 999999 ) );
		$this->assertSame( 3, Review_Queue::count( 'held' ) );
		$this->assertSame( 0, Review_Queue::count( 'rejected' ) );
		$this->assertSame( array( (string) $ids[3], (string) $ids[1], (string) $ids[0] ), wp_list_pluck( Review_Queue::list( 'held' ), 'id' ) );
		$this->assertSame( array( (string) $ids[3], (string) $ids[1] ), wp_list_pluck( Review_Queue::list( 'held', 2 ), 'id' ) );
		$this->assertArrayNotHasKey( 'journal', Review_Queue::list( 'applied' )[0] );
		$this->assertSame( array( 'id', 'created_at', 'user_id', 'ability', 'status', 'target_ids', 'input', 'preview', 'message', 'reviewed_by', 'reviewed_at', 'undone_by', 'undone_at' ), array_keys( Review_Queue::list( 'applied' )[0] ) );
	}

	public function test_approve_refuses_a_change_that_is_not_held(): void {
		$applied = Review_Queue::record_applied( 'uamswp/create-page', array(), array( 'before' => array(), 'created' => array( 1 ), 'after' => array() ) );

		foreach ( array( 999999, $applied ) as $id ) {
			$r = Review_Queue::approve( $id );
			$this->assertWPError( $r );
			$this->assertSame( "Change #{$id} is not waiting for review.", $r->get_error_message() );
		}
		$this->assertSame( 'applied', Review_Queue::get( $applied )['status'] );
	}

	public function test_approve_refuses_a_tool_that_is_gone(): void {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$held = Review_Queue::hold( 'uamswp/no-such-tool', array(), array(), array() );

		$r = Review_Queue::approve( $held['change_id'] );

		$this->assertWPError( $r );
		$this->assertSame( 'The tool uamswp/no-such-tool is not available.', $r->get_error_message() );
		$this->assertSame( 'held', Review_Queue::get( $held['change_id'] )['status'] );
	}

	public function test_approve_runs_as_the_requester_and_records_the_reviewer(): void {
		$live      = $this->page( 'publish', 'Before' );
		// Another administrator: with no one on the allowlist, only administrators may use the tools.
		$requester = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $requester );
		$held = wp_get_ability( 'uamswp/update-page' )->execute( array( 'post_id' => $live, 'title' => 'After' ) );
		$this->assertTrue( $held['held_for_review'] );
		wp_set_current_user( $this->admin );

		$r = Review_Queue::approve( $held['change_id'] );

		$row = Review_Queue::get( $held['change_id'] );
		$this->assertIsArray( $r );
		$this->assertArrayNotHasKey( 'held_for_review', $r );
		$this->assertSame( $this->admin, get_current_user_id() );
		$this->assertSame( 'After', get_post( $live )->post_title );
		$this->assertSame( 'applied', $row['status'] );
		$this->assertSame( (string) $this->admin, $row['reviewed_by'] );
		$this->assertNotNull( $row['reviewed_at'] );
		$this->assertNotNull( $row['journal'] );
		$this->assertSame( (string) $live, $row['target_ids'] );
		// The requester has two rows for the tool (the held call and the approved run); the reviewer has none.
		$this->assertSame( array( 'uamswp/update-page', 'uamswp/update-page' ), self::audited( $requester ) );
		$this->assertSame( array( 'uamswp/approve-change' ), self::audited( $this->admin ) );
	}

	public function test_approve_marks_a_failed_call_and_keeps_its_error(): void {
		$held = Review_Queue::hold( 'uamswp/update-page', array( 'post_id' => 999999, 'title' => 'X' ), array( 999999 ), array() );

		$r = Review_Queue::approve( $held['change_id'] );

		$row = Review_Queue::get( $held['change_id'] );
		$this->assertWPError( $r );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( $r->get_error_message(), $row['message'] );
		$this->assertSame( (string) $this->admin, $row['reviewed_by'] );
		$this->assertContains( 'uamswp/approve-change', self::audited( $this->admin ) );
	}

	public function test_approve_closes_a_change_that_applied_nothing(): void {
		$live = $this->page( 'publish', 'Same' );
		// A dry run writes nothing, so the journal records nothing and the row is still held afterwards.
		$held = Review_Queue::hold( 'uamswp/update-page', array( 'post_id' => $live, 'title' => 'Other', 'dry_run' => true ), array( $live ), array() );

		$this->assertIsArray( Review_Queue::approve( $held['change_id'] ) );

		$row = Review_Queue::get( $held['change_id'] );
		$this->assertSame( 'applied', $row['status'] );
		$this->assertNull( $row['journal'] );
		$this->assertSame( 'Same', get_post( $live )->post_title );
		$this->assertSame( (string) $this->admin, $row['reviewed_by'] );
	}

	public function test_reject_closes_a_held_change_with_the_note(): void {
		$held = Review_Queue::hold( 'uamswp/update-page', array(), array(), array() );

		$this->assertTrue( Review_Queue::reject( $held['change_id'], 'Wrong page.' ) );

		$row = Review_Queue::get( $held['change_id'] );
		$this->assertSame( 'rejected', $row['status'] );
		$this->assertSame( 'Wrong page.', $row['message'] );
		$this->assertSame( (string) $this->admin, $row['reviewed_by'] );
		$this->assertNotNull( $row['reviewed_at'] );
		$this->assertContains( 'uamswp/reject-change', self::audited( $this->admin ) );
		$this->assertFalse( Review_Queue::reject( $held['change_id'] ), 'a second reject finds nothing waiting' );
		$this->assertFalse( Review_Queue::reject( 999999 ) );
	}

	public function test_changed_since_lists_posts_edited_after_the_change(): void {
		$a       = $this->page( 'draft', 'A' );
		$b       = $this->page( 'draft', 'B' );
		$journal = array(
			'before'  => array(),
			'created' => array( 1 ),
			'after'   => array(
				$a => Change_Journal::fingerprint( $a ),
				$b => Change_Journal::fingerprint( $b ),
			),
		);
		$id      = Review_Queue::record_applied( 'uamswp/update-page', array(), $journal );

		$this->assertSame( array(), Review_Queue::changed_since( $id ) );
		wp_update_post( array( 'ID' => $b, 'post_title' => 'B edited' ) );
		$this->assertSame( array( $b ), Review_Queue::changed_since( $id ) );
		$this->assertSame( array(), Review_Queue::changed_since( 999999 ) );
		$GLOBALS['wpdb']->update( Review_Queue::table(), array( 'status' => 'undone' ), array( 'id' => $id ) );
		$this->assertSame( array(), Review_Queue::changed_since( $id ), 'only an applied change has anything to compare' );
	}

	public function test_undo_refuses_a_change_that_is_not_applied(): void {
		$held = Review_Queue::hold( 'uamswp/update-page', array(), array(), array() );

		foreach ( array( 999999, $held['change_id'] ) as $id ) {
			$r = Review_Queue::undo( $id );
			$this->assertWPError( $r );
			$this->assertSame( 'uamswp_change', $r->get_error_code() );
			$this->assertSame( "Change #{$id} is not an applied change.", $r->get_error_message() );
		}
	}

	public function test_undo_stops_when_a_post_changed_since_unless_told_to_go_ahead(): void {
		$a  = $this->page( 'draft', 'A' );
		$id = Review_Queue::record_applied( 'uamswp/update-page', array(), array( 'before' => array( $a => Change_Journal::snapshot( $a ) ), 'created' => array(), 'after' => array( $a => Change_Journal::fingerprint( $a ) ) ) );
		wp_update_post( array( 'ID' => $a, 'post_title' => 'Edited later' ) );

		$r = Review_Queue::undo( $id );

		$this->assertWPError( $r );
		$this->assertSame( 'uamswp_changed_since', $r->get_error_code() );
		$this->assertSame( "These records changed after the AI change: {$a}. Undo would also remove those later edits.", $r->get_error_message() );
		$this->assertSame( array( 'changed' => array( $a ) ), $r->get_error_data() );
		$this->assertSame( 'applied', Review_Queue::get( $id )['status'] );

		$this->assertSame( array( 'restored' => array( $a ), 'trashed' => array() ), Review_Queue::undo( $id, true ) );
		$this->assertSame( 'A', get_post( $a )->post_title );
	}

	public function test_undo_trashes_what_the_change_created_and_restores_the_rest(): void {
		$kept    = $this->page( 'draft', 'Kept' );
		$snap    = Change_Journal::snapshot( $kept );
		$created = $this->page( 'draft', 'Created' );
		$gone    = $this->page( 'draft', 'Already trashed' );
		wp_trash_post( $gone );
		wp_update_post( array( 'ID' => $kept, 'post_title' => 'Changed by the AI' ) );
		$id = Review_Queue::record_applied(
			'uamswp/create-page',
			array(),
			array(
				'before'  => array( $kept => $snap ),
				'created' => array( $created, $gone, 999999 ),
				'after'   => array( $kept => Change_Journal::fingerprint( $kept ) ),
			)
		);

		$r = Review_Queue::undo( $id );

		$row = Review_Queue::get( $id );
		$this->assertSame( array( 'restored' => array( $kept ), 'trashed' => array( $created ) ), $r );
		$this->assertSame( 'trash', get_post_status( $created ) );
		$this->assertSame( 'Kept', get_post( $kept )->post_title );
		$this->assertSame( 'undone', $row['status'] );
		$this->assertSame( (string) $this->admin, $row['undone_by'] );
		$this->assertNotNull( $row['undone_at'] );
		$this->assertContains( 'uamswp/undo-change', self::audited( $this->admin ) );
		$this->assertWPError( Review_Queue::undo( $id ), 'an undone change cannot be undone again' );
	}

	/* What a client is told (#65) -------------------------------------- */

	public function test_the_hold_rule_names_both_kinds_of_held_change(): void {
		$this->assertStringContainsString( 'Changes to published content', Review_Queue::HOLD_RULE );
		$this->assertStringContainsString( 'publishing or scheduling a draft', Review_Queue::HOLD_RULE );
		$this->assertStringContainsString( 'Tools > AI Changes', Review_Queue::HOLD_RULE );
	}

	public function test_the_hold_rule_matches_what_is_held(): void {
		$draft = $this->page( 'draft' );
		$live  = $this->page( 'publish' );

		$this->assertSame( array( $live ), Review_Queue::live_targets( 'uamswp/update-page', array( 'post_id' => $live ) ), 'a change to published content' );
		$this->assertSame( array( $draft ), Review_Queue::live_targets( 'uamswp/set-status', array( 'post_id' => $draft, 'status' => 'publish' ) ), 'publishing a draft' );
		$this->assertSame( array( $draft ), Review_Queue::live_targets( 'uamswp/set-status', array( 'post_id' => $draft, 'status' => 'future' ) ), 'scheduling a draft' );
		$this->assertSame( array(), Review_Queue::live_targets( 'uamswp/update-page', array( 'post_id' => $draft ) ), 'a change to a draft that does not publish it' );
	}

	public function test_describe_site_gives_the_hold_rule(): void {
		$this->assertContains( Review_Queue::HOLD_RULE, \UAMSWP\MCP\Abilities\Discovery::describe_site()['rules'] );
	}

	public function test_the_server_instructions_give_the_hold_rule(): void {
		if ( ! class_exists( \WP\MCP\Core\McpAdapter::class ) ) {
			$this->markTestSkipped( 'Needs the MCP Adapter.' );
		}
		rest_get_server(); // The adapter creates its servers on rest_api_init.
		$server = \WP\MCP\Core\McpAdapter::instance()->get_server( \UAMSWP\MCP\Mcp\Server::ID );
		$this->assertNotNull( $server, 'the uamswp server is registered' );

		$this->assertStringContainsString( Review_Queue::HOLD_RULE, $server->get_server_description() );
	}
}
