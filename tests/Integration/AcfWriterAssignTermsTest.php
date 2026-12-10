<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Acf_Writer;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * A taxonomy value the user may not assign is refused (#147). ACF PRO 6.8.13
 * ignores such a value on save without saying so, and the write would report
 * success.
 *
 * The tests register a post type, a taxonomy with a capability of its own and a
 * local field group, all removed again after each test.
 *
 * @see includes/services/class-acf-writer.php
 */
final class AcfWriterAssignTermsTest extends IntegrationTestCase {

	const TYPE = 'zz_assign';

	const TAXONOMY = 'zz_topic';

	const CAPABILITY = 'assign_zz_topics';

	const REFUSED = 'Your account may not assign zz_topic terms, so this field cannot be set. Leave it out, or ask someone who may.';

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO.' );
		}
		register_post_type( self::TYPE, array( 'public' => true, 'supports' => array( 'title' ) ) );
		register_taxonomy( self::TAXONOMY, self::TYPE, array( 'capabilities' => array( 'assign_terms' => self::CAPABILITY ) ) );
		$f = static fn ( string $name, string $type, array $more = array() ): array => array_merge( array( 'key' => "field_zza_{$name}", 'name' => $name, 'label' => $name, 'type' => $type ), $more );
		$topic = array( 'taxonomy' => self::TAXONOMY, 'field_type' => 'select' );
		acf_add_local_field_group(
			array(
				'key'      => 'group_zz_assign',
				'title'    => 'ZZ assign',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => self::TYPE ) ) ),
				'fields'   => array(
					$f( 'plain', 'text' ),
					$f( 'topic', 'taxonomy', $topic + array( 'save_terms' => 1, 'load_terms' => 1 ) ),
					$f( 'noted', 'taxonomy', $topic + array( 'save_terms' => 0 ) ),
					$f( 'info', 'group', array( 'sub_fields' => array( $f( 'info_topic', 'taxonomy', $topic + array( 'save_terms' => 1 ) ) ) ) ),
				),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( 'group_zz_assign' );
		}
		unregister_taxonomy( self::TAXONOMY );
		unregister_post_type( self::TYPE );
		parent::tear_down();
	}

	private static function write( array $fields, array $args = array() ) {
		return ( new Acf_Writer() )->write(
			array_merge(
				array(
					'post_type' => self::TYPE,
					'post'      => array( 'post_title' => 'ZZ' ),
					'fields'    => $fields,
				),
				$args
			)
		);
	}

	private static function term( string $name ): int {
		return (int) wp_insert_term( $name, self::TAXONOMY )['term_id'];
	}

	private static function posts(): int {
		return count( get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'any', 'fields' => 'ids' ) ) );
	}

	/** @param mixed $result */
	private function assert_refused( $result, string $field ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'uamswp_validation', $result->get_error_code() );
		$this->assertSame(
			array(
				array(
					'field'   => $field,
					'message' => self::REFUSED,
				),
			),
			$result->get_error_data()['errors']
		);
	}

	public function test_a_user_who_may_not_assign_the_terms_creates_nothing(): void {
		$heart = self::term( 'Heart' );

		$this->assert_refused( self::write( array( 'topic' => $heart ) ), 'topic' );
		$this->assert_refused( self::write( array( 'topic' => $heart ), array( 'dry_run' => true ) ), 'topic' );
		$this->assert_refused( self::write( array( 'topic' => '' ) ), 'topic' );
		$this->assert_refused( self::write( array( 'info' => array( 'info_topic' => $heart ) ) ), 'info.info_topic' );
		$this->assertSame( 0, self::posts() );
	}

	public function test_a_refused_update_changes_nothing(): void {
		wp_get_current_user()->add_cap( self::CAPABILITY );
		$heart = self::term( 'Heart' );
		$lungs = self::term( 'Lungs' );
		$id    = self::write( array( 'topic' => $heart ) )['post_id'];
		wp_get_current_user()->add_cap( self::CAPABILITY, false );

		$this->assert_refused(
			self::write(
				array(
					'plain' => 'Changed',
					'topic' => $lungs,
				),
				array(
					'post_id' => $id,
					'post'    => array( 'post_title' => 'Renamed' ),
				)
			),
			'topic'
		);

		$this->assertSame( 'ZZ', get_the_title( $id ) );
		$this->assertSame( '', (string) get_post_meta( $id, 'plain', true ) );
		$this->assertSame( array( $heart ), wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'ids' ) ) );

		// Leaving the field out is allowed, and keeps the terms.
		$this->assertIsArray( self::write( array( 'plain' => 'Changed' ), array( 'post_id' => $id, 'post' => array() ) ) );
		$this->assertSame( 'Changed', get_post_meta( $id, 'plain', true ) );
		$this->assertSame( array( $heart ), wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'ids' ) ) );
	}

	public function test_a_user_who_may_assign_the_terms_stores_them(): void {
		wp_get_current_user()->add_cap( self::CAPABILITY );
		$heart = self::term( 'Heart' );

		$out = self::write( array( 'topic' => $heart ) );

		$this->assertIsArray( $out );
		$this->assertSame( array( $heart ), wp_get_object_terms( $out['post_id'], self::TAXONOMY, array( 'fields' => 'ids' ) ) );
	}

	public function test_a_field_that_does_not_save_terms_needs_no_capability(): void {
		$heart = self::term( 'Heart' );

		$out = self::write( array( 'noted' => $heart ) );

		$this->assertIsArray( $out );
		$this->assertSame( (string) $heart, (string) get_post_meta( $out['post_id'], 'noted', true ) );
	}
}
