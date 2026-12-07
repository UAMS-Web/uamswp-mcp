<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Change_Journal::fingerprint() and unchanged(): what counts as a record
 * changing after an AI change, which decides whether Undo asks first (#66).
 *
 * Opening a record's edit screen must not count. Measured on October 8, 2026,
 * on a provider and a page, after an approved change:
 * - SEOPress 5.5.1 rewrites _seopress_analysis_data, and
 *   deletes _seopress_analysis_target_kw and adds it back, with the same value
 *   on the provider and blank on the page, which had none;
 * - Relevanssi Premium 2.30.3 adds _relevanssi_related_posts on the page;
 * - SEOPress 7.6.1 changed nothing but the edit lock.
 * A real edit must still count.
 *
 * Hand mutations, each applied alone and reverted, every one failing at
 * least one test here (October 8, 2026, PHP 8.4, WordPress 7.0.6): each of the
 * four cache keys taken out of volatile_meta(); meta rows kept in meta_id order,
 * blank rows kept, no sort, a sort by key only, or a sort with <=>; post_modified
 * counted; unchanged() without the 0.5.1 fallback, with && for ||, or with the
 * fallback reading rows as a set or skipping this version's cache keys.
 *
 * @see includes/services/class-change-journal.php
 */
final class ChangeJournalTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		Review_Queue::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function page(): int {
		return self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Page' ) );
	}

	/** The fingerprint 0.5.1 stored: edit locks and the AI marker left out, meta in meta_id order. */
	private static function fingerprint_051( int $id ): string {
		$s = Change_Journal::snapshot( $id );
		unset( $s['post']['post_modified'], $s['post']['post_modified_gmt'] );
		$s['meta'] = array_values(
			array_filter(
				$s['meta'],
				static function ( array $m ): bool {
					return ! in_array( $m['meta_key'], array( '_edit_lock', '_edit_last', Audit_Log::META ), true );
				}
			)
		);
		return md5( (string) wp_json_encode( $s ) );
	}

	#[DataProvider('caches')]
	public function test_a_cache_written_or_deleted_on_its_own_is_not_a_change( string $key ): void {
		$id = $this->page();
		add_post_meta( $id, $key, array( 'score' => 1 ) );
		$hash = Change_Journal::fingerprint( $id );

		update_post_meta( $id, $key, array( 'score' => 2, 'links' => 3 ) );
		$this->assertSame( $hash, Change_Journal::fingerprint( $id ), 'rewritten' );
		delete_post_meta( $id, $key );
		$this->assertSame( $hash, Change_Journal::fingerprint( $id ), 'deleted' );
	}

	public static function caches(): array {
		return array(
			'_seopress_analysis_data'        => array( '_seopress_analysis_data' ),
			'_seopress_content_analysis_api' => array( '_seopress_content_analysis_api' ),
			'_seopress_analysis_data_oxygen' => array( '_seopress_analysis_data_oxygen' ),
			'_relevanssi_related_posts'      => array( '_relevanssi_related_posts' ),
			'_edit_lock'                     => array( '_edit_lock' ),
		);
	}

	public function test_a_field_deleted_and_added_back_unchanged_is_not_a_change(): void {
		$id = $this->page();
		add_post_meta( $id, '_seopress_analysis_target_kw', 'dermatology' );
		add_post_meta( $id, 'zz_last', 'x' );
		$hash = Change_Journal::fingerprint( $id );

		// What SEOPress 5.5.1 does when the edit screen opens: the row comes back with a new meta_id.
		delete_post_meta( $id, '_seopress_analysis_target_kw' );
		update_post_meta( $id, '_seopress_analysis_target_kw', 'dermatology' );

		$this->assertSame( $hash, Change_Journal::fingerprint( $id ) );
	}

	public function test_a_blank_field_added_or_removed_is_not_a_change(): void {
		$id   = $this->page();
		$hash = Change_Journal::fingerprint( $id );

		add_post_meta( $id, '_seopress_analysis_target_kw', '' );
		$this->assertSame( $hash, Change_Journal::fingerprint( $id ) );
	}

	public function test_values_of_one_key_are_compared_as_a_set_of_strings(): void {
		$id = $this->page();
		// '9' and ' 9' are equal to PHP's <=>, which would leave their order to the database.
		// (Not '9 ': MySQL matches '9' to it when deleting.)
		foreach ( array( '9', ' 9', '10', 'a' ) as $v ) {
			add_post_meta( $id, 'multi', $v );
		}
		$hash = Change_Journal::fingerprint( $id );

		delete_post_meta( $id, 'multi', '9' );
		add_post_meta( $id, 'multi', '9' );
		$this->assertSame( $hash, Change_Journal::fingerprint( $id ), 'same values, another order' );

		delete_post_meta( $id, 'multi', '10' );
		add_post_meta( $id, 'multi', '11' );
		$this->assertNotSame( $hash, Change_Journal::fingerprint( $id ), 'one value changed' );
	}

	public function test_real_edits_are_changes(): void {
		$id   = $this->page();
		add_post_meta( $id, 'note', 'first' );
		$hash = Change_Journal::fingerprint( $id );

		update_post_meta( $id, 'note', 'second' );
		$this->assertNotSame( $hash, Change_Journal::fingerprint( $id ), 'a value' );
		update_post_meta( $id, 'note', 'first' );
		$this->assertSame( $hash, Change_Journal::fingerprint( $id ) );

		update_post_meta( $id, 'note', '' );
		$this->assertNotSame( $hash, Change_Journal::fingerprint( $id ), 'a value cleared' );
		update_post_meta( $id, 'note', 'first' );

		add_post_meta( $id, 'other', 'new' );
		$this->assertNotSame( $hash, Change_Journal::fingerprint( $id ), 'a new field' );
		delete_post_meta( $id, 'other' );

		wp_update_post( array( 'ID' => $id, 'post_title' => 'Edited' ) );
		$this->assertNotSame( $hash, Change_Journal::fingerprint( $id ), 'the post row' );
	}

	public function test_a_fingerprint_stored_by_051_still_works(): void {
		// Rows out of key order, a blank row and a cache: 0.5.1's fingerprint and this version's differ.
		$id = $this->page();
		add_post_meta( $id, 'zz', 'last' );
		add_post_meta( $id, 'aa', 'first' );
		add_post_meta( $id, 'blank', '' );
		add_post_meta( $id, '_seopress_analysis_data', array( 'score' => 1 ) );
		$hash = self::fingerprint_051( $id );
		$this->assertNotSame( $hash, Change_Journal::fingerprint( $id ) );

		$this->assertTrue( Change_Journal::unchanged( $id, $hash ) );
		update_post_meta( $id, 'note', 'edited' );
		$this->assertFalse( Change_Journal::unchanged( $id, $hash ) );
	}

	public function test_unchanged_reads_this_versions_fingerprint(): void {
		$id   = $this->page();
		add_post_meta( $id, '_seopress_analysis_data', array( 'score' => 1 ) );
		$hash = Change_Journal::fingerprint( $id );
		update_post_meta( $id, '_seopress_analysis_data', array( 'score' => 2 ) );

		$this->assertTrue( Change_Journal::unchanged( $id, $hash ) );
		$this->assertFalse( Change_Journal::unchanged( $id, md5( 'something else' ) ) );
	}

	#[DataProvider('post_types')]
	public function test_undo_goes_ahead_after_the_edit_screen_rewrote_its_caches( string $type ): void {
		if ( ! post_type_exists( $type ) ) {
			$this->markTestSkipped( "Needs the {$type} post type." );
		}
		$id = self::factory()->post->create( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Doe, Jane' ) );
		add_post_meta( $id, '_seopress_analysis_target_kw', 'dermatology' );
		add_post_meta( $id, '_seopress_analysis_data', array( 'entries' => 21 ) );
		$change = Review_Queue::record_applied(
			'uamswp/update-page',
			array(),
			array( 'before' => array( $id => Change_Journal::snapshot( $id ) ), 'created' => array(), 'after' => array( $id => Change_Journal::fingerprint( $id ) ) )
		);

		// The edit screen opens; nothing is saved.
		update_post_meta( $id, '_seopress_analysis_data', array( 'entries' => 20 ) );
		delete_post_meta( $id, '_seopress_analysis_target_kw' );
		update_post_meta( $id, '_seopress_analysis_target_kw', 'dermatology' );
		add_post_meta( $id, '_relevanssi_related_posts', '52034,52242' );
		update_post_meta( $id, '_edit_lock', time() . ':1' );
		$this->assertSame( array(), Review_Queue::changed_since( $change ) );

		// A person edits a field by hand.
		update_post_meta( $id, '_seopress_titles_desc', 'Hand edit.' );
		$this->assertSame( array( $id ), Review_Queue::changed_since( $change ) );
	}

	public static function post_types(): array {
		return array(
			'page'     => array( 'page' ),
			'provider' => array( 'provider' ),
		);
	}
}
