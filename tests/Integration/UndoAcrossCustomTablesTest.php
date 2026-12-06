<?php

namespace UamswpMcp\Tests\Integration;

use ACFCustomDatabaseTables\Intercept\ACFUpdateFieldIntercept;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;

require_once dirname( __DIR__ ) . '/Support/CustomTablesStandIn.php';

/**
 * Undo across the switch off ACF Custom Database Tables (#93).
 *
 * While that plugin is active, a provider's or location's mapped values live
 * only in its tables, and a snapshot's post meta is older. Once the plugin is
 * turned off the site reads post meta, so undoing a change made before then
 * would show those older values. Such a change cannot be undone, not even
 * "anyway"; every other change can.
 *
 * The test install does not have the plugin. tests/Support/CustomTablesStandIn.php
 * stands in for its save intercept: hooked means the plugin is active. The
 * journals here are built by hand: a snapshot holds a table row only for a
 * table that exists when the snapshot is taken, and Change_Journal looks for
 * the tables once per request.
 *
 * Hand mutations, each applied alone and reverted, every one failing at least
 * one test here (October 9, 2026, PHP 8.4, WordPress 7.1.3): undo_blocked()
 * ignored by undo() or only without "anyway"; blocking while the plugin is
 * active, for a change made after the switch, or without a table row; not
 * blocking a change journaled before the flag existed; finish() not recording
 * the plugin's state.
 *
 * @see includes/services/class-review-queue.php
 * @see includes/services/class-change-journal.php
 */
final class UndoAcrossCustomTablesTest extends IntegrationTestCase {

	/** @var array{0: ACFUpdateFieldIntercept, 1: string} */
	private $intercept;

	public function set_up(): void {
		parent::set_up();
		Review_Queue::install();
		Audit_Log::install();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( Plugin::OPTION, array_merge( Plugin::default_settings(), array( 'allowed_users' => array( $admin ) ) ) );
		wp_set_current_user( $admin );
		$this->intercept = array( new ACFUpdateFieldIntercept(), '_update_value' );
	}

	public function tear_down(): void {
		delete_option( Plugin::OPTION );
		parent::tear_down();
	}

	private function custom_tables_on(): void {
		add_filter( 'acf/pre_update_value', $this->intercept, 5 );
	}

	/**
	 * An applied change to a page now titled "After", whose snapshot says "Before".
	 *
	 * @param bool|null $custom_tables The journal's record of the plugin; null for a journal from before 0.5.6.
	 * @param bool      $table_row     Whether the record had a custom-table row.
	 * @return array{0: int, 1: int} change ID, page ID
	 */
	private function applied( ?bool $custom_tables, bool $table_row ): array {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Before', 'post_status' => 'draft' ) );
		$snap = Change_Journal::snapshot( $page );
		// As on a site that has the tables: a row for a provider, none (null) for a page.
		// No fixed id: a site that has the tables already has a row with id 1.
		$snap['tables'] = array(
			'wptests_uamswp_physicians' => $table_row ? array( 'post_id' => (string) $page, 'physician_npi' => '1234567893' ) : null,
			'wptests_uamswp_locations'  => null,
		);
		wp_update_post( array( 'ID' => $page, 'post_title' => 'After' ) );
		$journal = array(
			'before'  => array( $page => $snap ),
			'created' => array(),
			'after'   => array( $page => Change_Journal::fingerprint( $page ) ),
		);
		if ( null !== $custom_tables ) {
			$journal['custom_tables'] = $custom_tables;
		}
		return array( Review_Queue::record_applied( 'uamswp/update-page', array(), $journal ), $page );
	}

	public function test_a_change_from_before_the_switch_cannot_be_undone_even_anyway(): void {
		[ $id, $page ] = $this->applied( true, true );

		$reason = Review_Queue::undo_blocked( $id );
		$this->assertSame( 'It was made while ACF Custom Database Tables kept provider and location values, and that plugin has since been turned off. Undoing it would put back out-of-date values. Edit the records by hand instead.', $reason );

		foreach ( array( false, true ) as $anyway ) {
			$out = Review_Queue::undo( $id, $anyway );
			$this->assertWPError( $out );
			$this->assertSame( 'uamswp_custom_tables_off', $out->get_error_code() );
			$this->assertSame( $reason, $out->get_error_message() );
		}
		$this->assertSame( 'After', get_the_title( $page ), 'nothing was written back' );
		$this->assertSame( 'applied', Review_Queue::get( $id )['status'] );
	}

	public function test_while_the_plugin_is_still_active_it_can_be_undone(): void {
		[ $id, $page ] = $this->applied( true, true );
		$this->custom_tables_on();

		$this->assertNull( Review_Queue::undo_blocked( $id ) );
		$this->assertIsArray( Review_Queue::undo( $id ) );
		$this->assertSame( 'Before', get_the_title( $page ) );
	}

	public function test_a_change_made_after_the_switch_can_be_undone(): void {
		[ $id, $page ] = $this->applied( false, true );

		$this->assertNull( Review_Queue::undo_blocked( $id ) );
		$this->assertIsArray( Review_Queue::undo( $id ) );
		$this->assertSame( 'Before', get_the_title( $page ) );
	}

	public function test_a_change_to_records_without_a_table_row_can_be_undone(): void {
		[ $id, $page ] = $this->applied( true, false );

		$this->assertNull( Review_Queue::undo_blocked( $id ) );
		$this->assertIsArray( Review_Queue::undo( $id ) );
		$this->assertSame( 'Before', get_the_title( $page ) );
	}

	public function test_a_change_journaled_before_the_flag_existed_counts_as_from_before_the_switch(): void {
		[ $id ] = $this->applied( null, true );

		$this->assertNotNull( Review_Queue::undo_blocked( $id ) );
		$this->assertSame( 'uamswp_custom_tables_off', Review_Queue::undo( $id, true )->get_error_code() );
	}

	public function test_only_an_applied_change_is_checked(): void {
		[ $id ] = $this->applied( true, true );
		$this->assertNotNull( Review_Queue::undo_blocked( $id ) );
		global $wpdb;
		$wpdb->update( Review_Queue::table(), array( 'status' => 'undone' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB

		$this->assertNull( Review_Queue::undo_blocked( $id ) );
		$this->assertNull( Review_Queue::undo_blocked( 999999 ) );
	}

	public function test_the_journal_records_whether_the_plugin_was_writing(): void {
		Change_Journal::start();
		$this->assertFalse( Change_Journal::finish()['custom_tables'] );

		$this->custom_tables_on();
		Change_Journal::start();
		$this->assertTrue( Change_Journal::finish()['custom_tables'] );
	}
}
