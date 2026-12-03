<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Change_Journal;
use UamswpMcp\Tests\Support\IntegrationTestCase;

require_once dirname( __DIR__ ) . '/Support/FacetWpStandIn.php';
require_once dirname( __DIR__ ) . '/Support/RelevanssiStandIn.php';

/**
 * Change_Journal::restore(): an undo puts back a post's terms and asks the
 * search and filter plugins to re-index it; a snapshot without a post row
 * changes nothing. ChangeJournalTablesTest covers the custom-table rows, and
 * ChangeJournalTest the fingerprints.
 *
 * Hand mutations, each applied alone and reverted (October 12, 2026): restoring
 * from a snapshot without a post row, not restoring terms, not re-indexing in
 * Relevanssi or re-indexing differently all fail a test here. Restoring terms
 * of a taxonomy that is gone survives as equivalent: wp_set_object_terms()
 * refuses an unknown taxonomy and writes nothing.
 *
 * @see includes/services/class-change-journal.php
 */
final class ChangeJournalRestoreTest extends IntegrationTestCase {

	public function test_terms_come_back_and_search_and_filters_reindex(): void {
		$news   = self::factory()->category->create( array( 'name' => 'News' ) );
		$events = self::factory()->category->create( array( 'name' => 'Events' ) );
		$id     = self::factory()->post->create( array( 'post_category' => array( $news ) ) );
		$snap   = Change_Journal::snapshot( $id );
		wp_set_post_categories( $id, array( $events ) );
		$snap['terms']['zz_gone_tax'] = array( 1 ); // A taxonomy since removed: skipped.
		$GLOBALS['relevanssi_stand_in_indexed'] = array();
		$facet = count( FWP()->indexer->indexed );

		Change_Journal::restore( $id, $snap );

		$this->assertSame( array( $news ), wp_get_post_categories( $id ) );
		$this->assertSame( array( array( 'post' => $id, 'remove_first' => true, 'custom_fields' => array( 'zz_stand_in_field' ), 'bypass_global_post' => true ) ), $GLOBALS['relevanssi_stand_in_indexed'] );
		$this->assertSame( array( $id ), array_slice( FWP()->indexer->indexed, $facet ) );
	}

	public function test_a_snapshot_without_a_post_row_changes_nothing(): void {
		$id = self::factory()->post->create( array( 'post_title' => 'Kept' ) );
		update_post_meta( $id, 'zz_meta', 'kept' );

		Change_Journal::restore( $id, array( 'post' => null, 'meta' => array(), 'terms' => array(), 'tables' => array() ) );

		$this->assertSame( 'Kept', get_the_title( $id ) );
		$this->assertSame( 'kept', get_post_meta( $id, 'zz_meta', true ), 'post meta was not cleared' );
	}
}
