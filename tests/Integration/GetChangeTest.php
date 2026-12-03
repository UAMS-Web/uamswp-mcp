<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * uamswp/get-change (#70): an MCP client reads what became of a change it
 * submitted, so it does not report a held change as still waiting after an
 * administrator acted on it. A caller reads their own changes; an
 * administrator reads any. The answer holds the change's state, never its
 * input, preview or snapshots.
 *
 * Hand mutations, each applied alone and reverted, every one failing at
 * least one test here (October 8, 2026, PHP 8.4, WordPress 7.1.3): anyone may
 * read; administrators not let through; a missing change readable by anyone;
 * the review note dropped; the input added to the answer; reviewed_by or
 * undone_by dropped; targets left as strings; a missing change not reported;
 * the server instructions not naming the tool.
 *
 * @see includes/services/class-review-queue.php
 * @see includes/abilities/class-discovery.php
 */
final class GetChangeTest extends IntegrationTestCase {

	/** @var int */
	private $admin;

	/** @var int */
	private $editor;

	public function set_up(): void {
		parent::set_up();
		wp_get_abilities();
		Review_Queue::install();
		Audit_Log::install();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( Plugin::OPTION, array_merge( Plugin::default_settings(), array( 'allowed_users' => array( $this->admin, $this->editor ) ) ) );
	}

	public function tear_down(): void {
		delete_option( Plugin::OPTION );
		parent::tear_down();
	}

	private static function read( int $id ) {
		return wp_get_ability( 'uamswp/get-change' )->execute( array( 'change_id' => $id ) );
	}

	/** A change the editor submitted that is held for review. */
	private function held_by_editor(): array {
		wp_set_current_user( $this->editor );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$held = Review_Queue::hold( 'uamswp/update-page', array( 'post_id' => $page, 'title' => 'Typed by the editor' ), array( $page ), array( 'would_write' => array( 'title' => 'Typed by the editor' ) ) );
		return array( $held['change_id'], $page );
	}

	public function test_the_submitter_reads_a_held_change_and_nothing_of_its_input(): void {
		[ $id, $page ] = $this->held_by_editor();

		$out = self::read( $id );

		$this->assertSame(
			array( 'change_id', 'ability', 'status', 'targets', 'submitted_by', 'submitted_at_utc', 'reviewed_by', 'reviewed_at_utc', 'undone_by', 'undone_at_utc', 'review_note' ),
			array_keys( $out )
		);
		$this->assertSame( $id, $out['change_id'] );
		$this->assertSame( 'uamswp/update-page', $out['ability'] );
		$this->assertSame( 'held', $out['status'] );
		$this->assertSame( array( $page ), $out['targets'] );
		$this->assertSame( $this->editor, $out['submitted_by'] );
		$this->assertSame( 0, $out['reviewed_by'] );
		$this->assertStringNotContainsString( 'Typed by the editor', (string) wp_json_encode( $out ) );
	}

	public function test_the_status_follows_approval_and_undo(): void {
		[ $id ] = $this->held_by_editor();
		wp_set_current_user( $this->admin );
		$this->assertNotWPError( Review_Queue::approve( $id ) );

		wp_set_current_user( $this->editor );
		$applied = self::read( $id );
		$this->assertSame( 'applied', $applied['status'] );
		$this->assertSame( $this->admin, $applied['reviewed_by'] );
		$this->assertNotSame( '', $applied['reviewed_at_utc'] );

		wp_set_current_user( $this->admin );
		$this->assertIsArray( Review_Queue::undo( $id, true ) );
		wp_set_current_user( $this->editor );
		$undone = self::read( $id );
		$this->assertSame( 'undone', $undone['status'] );
		$this->assertSame( $this->admin, $undone['undone_by'] );
		$this->assertNotSame( '', $undone['undone_at_utc'] );
	}

	public function test_an_applied_change_and_a_rejected_one_with_its_note(): void {
		wp_set_current_user( $this->editor );
		$page    = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$applied = Review_Queue::record_applied( 'uamswp/update-page', array(), array( 'before' => array( $page => Change_Journal::snapshot( $page ) ), 'created' => array(), 'after' => array( $page => Change_Journal::fingerprint( $page ) ) ) );
		$this->assertSame( 'applied', self::read( $applied )['status'] );
		$this->assertSame( '', self::read( $applied )['review_note'] );

		[ $held ] = $this->held_by_editor();
		wp_set_current_user( $this->admin );
		Review_Queue::reject( $held, 'Please use the approved wording.' );
		wp_set_current_user( $this->editor );
		$rejected = self::read( $held );
		$this->assertSame( 'rejected', $rejected['status'] );
		$this->assertSame( 'Please use the approved wording.', $rejected['review_note'] );
	}

	public function test_someone_elses_change_is_refused_and_a_missing_one_looks_the_same(): void {
		[ $id ] = $this->held_by_editor();
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( Plugin::OPTION, array_merge( Plugin::default_settings(), array( 'allowed_users' => array( $this->admin, $this->editor, $other ) ) ) );
		wp_set_current_user( $other );
		$ability = wp_get_ability( 'uamswp/get-change' );

		$this->assertFalse( $ability->check_permissions( array( 'change_id' => $id ) ) );
		$this->assertFalse( $ability->check_permissions( array( 'change_id' => 999999 ) ), 'no hint that it does not exist' );
		$this->assertSame( 'ability_invalid_permissions', self::read( $id )->get_error_code() );
	}

	public function test_an_administrator_reads_any_change_and_is_told_when_there_is_none(): void {
		[ $id ] = $this->held_by_editor();
		wp_set_current_user( $this->admin );

		$this->assertSame( 'held', self::read( $id )['status'] );
		$missing = self::read( 999999 );
		$this->assertWPError( $missing );
		$this->assertSame( 'There is no change #999999.', $missing->get_error_message() );
	}

	public function test_the_server_instructions_name_the_tool(): void {
		rest_get_server(); // The adapter creates its servers on rest_api_init.
		$server = \WP\MCP\Core\McpAdapter::instance()->get_server( \UAMSWP\MCP\Mcp\Server::ID );

		$this->assertStringContainsString( 'call uamswp-get-change with its change number', $server->get_server_description() );
		$this->assertStringEndsWith( 'An administrator can undo an applied change, except a provider or location change made before ACF Custom Database Tables was turned off.', $server->get_server_description(), 'not "every" change (#93)' );
	}
}
