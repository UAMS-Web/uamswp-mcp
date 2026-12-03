<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * The audit trail of review actions in Tools > AI Changes (#69): every
 * Approve, Reject and Undo is a row, refusals included, each names its change
 * number, and Undo anyway is told apart from a plain Undo.
 *
 * Hand mutations, each applied alone and reverted, every one failing at
 * least one test here (October 8, 2026, PHP 8.4, WordPress 7.1.3): the
 * even_if_changed field or the "undone anyway" note dropped, or the forced
 * flag not passed from undo(); the change number left off a refusal's
 * message, or added twice; the success message dropped, here or in
 * Audit_Log::record(); a refused undo, reject or approve not recorded.
 *
 * @see includes/services/class-review-queue.php
 * @see includes/services/class-audit-log.php
 */
final class ReviewAuditTest extends IntegrationTestCase {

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

	/** This user's audit rows for $ability, oldest first, with the columns a test reads. */
	private function rows( string $ability ): array {
		$rows = array_values(
			array_filter(
				Audit_Log::recent( 100, $this->admin ),
				static function ( array $r ) use ( $ability ): bool {
					return 'uamswp/' . $ability === $r['ability'];
				}
			)
		);
		return array_reverse(
			array_map(
				static function ( array $r ): array {
					return array( $r['outcome'], $r['fields'], $r['message'] );
				},
				$rows
			)
		);
	}

	private function page(): int {
		return self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'A' ) );
	}

	/** An applied change to $page, as the writer records one. */
	private function applied( int $page ): int {
		return Review_Queue::record_applied(
			'uamswp/update-page',
			array(),
			array( 'before' => array( $page => Change_Journal::snapshot( $page ) ), 'created' => array(), 'after' => array( $page => Change_Journal::fingerprint( $page ) ) )
		);
	}

	public function test_a_refused_undo_and_undo_anyway_are_both_recorded_and_told_apart(): void {
		$page = $this->page();
		$id   = $this->applied( $page );
		wp_update_post( array( 'ID' => $page, 'post_title' => 'Edited by hand' ) );

		$this->assertWPError( Review_Queue::undo( $id ) );
		$this->assertIsArray( Review_Queue::undo( $id, true ) );

		$this->assertSame(
			array(
				array( 'error', 'change_id', "Change #{$id}: These records changed after the AI change: {$page}. Undo would also remove those later edits." ),
				array( 'ok', 'change_id,even_if_changed', "Change #{$id}, undone anyway." ),
			),
			$this->rows( 'undo-change' )
		);
	}

	public function test_a_plain_undo_is_recorded_once_with_its_change_number(): void {
		$id = $this->applied( $this->page() );

		Review_Queue::undo( $id );

		$this->assertSame( array( array( 'ok', 'change_id', "Change #{$id}." ) ), $this->rows( 'undo-change' ) );
	}

	public function test_undo_of_a_change_that_is_not_applied_is_recorded(): void {
		$held = Review_Queue::hold( 'uamswp/update-page', array(), array(), array() );

		Review_Queue::undo( $held['change_id'] );
		Review_Queue::undo( 999999, true );

		$this->assertSame(
			array(
				array( 'error', 'change_id', "Change #{$held['change_id']} is not an applied change." ),
				array( 'error', 'change_id,even_if_changed', 'Change #999999 is not an applied change.' ),
			),
			$this->rows( 'undo-change' )
		);
	}

	public function test_reject_is_recorded_whether_or_not_the_change_was_waiting(): void {
		$held = Review_Queue::hold( 'uamswp/update-page', array(), array(), array() );
		$id   = $held['change_id'];

		$this->assertTrue( Review_Queue::reject( $id ) );
		$this->assertFalse( Review_Queue::reject( $id ) );

		$this->assertSame(
			array(
				array( 'ok', 'change_id', "Change #{$id}." ),
				array( 'error', 'change_id', "Change #{$id} is not waiting for review." ),
			),
			$this->rows( 'reject-change' )
		);
	}

	public function test_approve_is_recorded_with_its_change_number_refusals_included(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Live' ) );
		$held = Review_Queue::hold( 'uamswp/update-page', array( 'post_id' => $page, 'title' => 'Approved title' ), array( $page ), array() );
		$id   = $held['change_id'];
		$gone = Review_Queue::hold( 'uamswp/no-such-tool', array(), array(), array() );

		$this->assertNotWPError( Review_Queue::approve( $id ) );
		$this->assertWPError( Review_Queue::approve( $id ) );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->assertWPError( Review_Queue::approve( $gone['change_id'] ) );

		$this->assertSame(
			array(
				array( 'ok', 'change_id', "Change #{$id}." ),
				array( 'error', 'change_id', "Change #{$id} is not waiting for review." ),
				array( 'error', 'change_id', "Change #{$gone['change_id']}: The tool uamswp/no-such-tool is not available." ),
			),
			$this->rows( 'approve-change' )
		);
	}

	public function test_a_review_row_keeps_no_input_text(): void {
		$held = Review_Queue::hold( 'uamswp/update-page', array( 'title' => 'Secret words' ), array(), array() );

		Review_Queue::reject( $held['change_id'], 'A note with words in it' );

		foreach ( Audit_Log::recent( 100, $this->admin ) as $row ) {
			$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $row ) );
			$this->assertStringNotContainsString( 'note with words', (string) wp_json_encode( $row ) );
		}
	}
}
