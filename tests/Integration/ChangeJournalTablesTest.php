<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Change_Journal;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use UamswpMcp\Tests\Support\SetsAsideSiteTables;

/**
 * Change_Journal and the custom tables of ACF Custom Database Tables: a
 * snapshot holds the post's row from each table, and restore() writes it back
 * (or removes a row the post did not have).
 *
 * Change_Journal looks for the tables once per request and site, and keeps
 * the answer. Other tests may already have looked, with no tables then, so this
 * test runs under a site number no other test uses (get_current_blog_id() reads
 * $GLOBALS['blog_id'] on a single site), restored afterward. The tables are real
 * ones, made before the test and dropped after: SHOW TABLES does not list
 * WordPress's per-test temporary tables.
 *
 * Hand mutations, each applied alone and reverted, every one failing this test
 * (October 12, 2026): not finding the tables, not saving the rows, keeping the
 * changed row, and not inserting the saved one.
 *
 * @see includes/services/class-change-journal.php
 */
final class ChangeJournalTablesTest extends IntegrationTestCase {

	use SetsAsideSiteTables;

	private const TABLES = array( 'uamswp_physicians', 'uamswp_locations' );

	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		self::set_aside_site_tables( self::TABLES );
		$charset = $wpdb->get_charset_collate();
		// phpcs:disable WordPress.DB
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}uamswp_physicians ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, post_id BIGINT UNSIGNED NOT NULL, physician_npi VARCHAR(20) NULL, PRIMARY KEY (id) ) ENGINE=InnoDB {$charset}" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}uamswp_locations ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, post_id BIGINT UNSIGNED NOT NULL, location_city VARCHAR(50) NULL, PRIMARY KEY (id) ) ENGINE=InnoDB {$charset}" );
		// phpcs:enable
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		foreach ( self::TABLES as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore WordPress.DB
		}
		self::restore_site_tables();
	}

	public function test_a_snapshot_holds_each_tables_row_and_restore_writes_it_back(): void {
		global $wpdb;
		$blog               = $GLOBALS['blog_id'];
		$GLOBALS['blog_id'] = 987654; // A site number no other test uses: a fresh look for the tables.
		try {
			$this->check_tables();
		} finally {
			$GLOBALS['blog_id'] = $blog;
		}
	}

	private function check_tables(): void {
		global $wpdb;
		$phys = $wpdb->prefix . 'uamswp_physicians';
		$locs = $wpdb->prefix . 'uamswp_locations';
		$id   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$wpdb->insert( $phys, array( 'post_id' => $id, 'physician_npi' => '1234567893' ) ); // phpcs:ignore WordPress.DB

		$snap   = Change_Journal::snapshot( $id );
		$before = Change_Journal::fingerprint( $id );
		$this->assertSame( array( $phys, $locs ), array_keys( $snap['tables'] ) );
		$this->assertSame( '1234567893', $snap['tables'][ $phys ]['physician_npi'] );
		$this->assertNull( $snap['tables'][ $locs ], 'no row in that table' );

		$wpdb->update( $phys, array( 'physician_npi' => '9999999999' ), array( 'post_id' => $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->insert( $locs, array( 'post_id' => $id, 'location_city' => 'Little Rock' ) ); // phpcs:ignore WordPress.DB
		$this->assertNotSame( $before, Change_Journal::fingerprint( $id ), 'a table change is a change' );

		Change_Journal::restore( $id, $snap );

		$this->assertSame( '1234567893', $wpdb->get_var( $wpdb->prepare( "SELECT physician_npi FROM {$phys} WHERE post_id = %d", $id ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$phys} WHERE post_id = %d", $id ) ), 'one row, not two' ); // phpcs:ignore WordPress.DB
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$locs} WHERE post_id = %d", $id ) ), 'the row it did not have is removed' ); // phpcs:ignore WordPress.DB
	}
}
