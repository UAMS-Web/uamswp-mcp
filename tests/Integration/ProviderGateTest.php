<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Provider_Gate;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use UamswpMcp\Tests\Support\ProviderFixture;
use UamswpMcp\Tests\Support\SetsAsideSiteTables;

/**
 * Provider_Gate, the Phase 0 gate: build_input() rebuilds a provider as writer
 * input, write_twin() saves that input as a draft twin, compare() reports every
 * difference between the two.
 *
 * ClinicalWriterTest runs the whole gate once on a real provider and expects no
 * differences. This file pins each step on its own, including what it leaves
 * out and every kind of difference compare() reports. ProviderGateTablesTest
 * covers the custom-table and FacetWP parts, which need tables this file does
 * not create.
 *
 * Fields with exact shapes come from a local ACF field group this file adds to
 * providers (group_uamswp_gate_test), so each case does not depend on how
 * Find-a-Doc's own provider fields are set up.
 *
 * No mutation run reaches this code from the Integration suite. Hand
 * mutations instead: 57, each applied alone and reverted, run against this
 * file, ProviderGateTablesTest, GateCleanupTest and ClinicalWriterTest
 * (October 8, 2026, PHP 8.4, WordPress 7.0.6). 52 fail at least one test,
 * covering every check in build_input(), write_twin(), is_twin(),
 * remove_twin() and compare() and in their private helpers. Five survive as
 * equivalent:
 *
 * - remove_twin() also editing the id and post_id columns: they hold one
 *   number, never a list, so without_id() leaves them alone anyway.
 * - usable_raw() accepting null: both callers check isset() first, which is
 *   false for null.
 * - normalize() without false or null in its "no value" list, or without its
 *   true branch: (string) false and (string) null are '', and (string) true
 *   is '1', which is what those branches return. Only [] needs the list.
 *
 * ProviderGateListsTest (Unit) covers without_id() and mapped_columns() with
 * a mutation run.
 *
 * @see includes/services/class-provider-gate.php
 */
final class ProviderGateTest extends IntegrationTestCase {

	use ProviderFixture;
	use SetsAsideSiteTables;

	public static function wpSetUpBeforeClass(): void {
		self::set_aside_site_tables( array( 'uamswp_physicians', 'uamswp_locations', 'facetwp_index' ) );
	}

	public static function wpTearDownAfterClass(): void {
		self::restore_site_tables();
	}

	const GROUP = 'group_uamswp_gate_test';

	/** A taxonomy no plugin registers. */
	const NO_TAX = 'uamswp_gate_no_such_tax';

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_add_local_field_group' ) || ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'ACF PRO and Find-a-Doc are required.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		acf_add_local_field_group(
			array(
				'key'      => self::GROUP,
				'title'    => 'Gate test fields',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'provider' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_gt_flag', 'name' => 'gate_t_flag', 'type' => 'true_false' ),
					array( 'key' => 'field_gt_text', 'name' => 'gate_t_text', 'type' => 'text' ),
					array( 'key' => 'field_gt_single', 'name' => 'gate_t_single', 'type' => 'post_object', 'multiple' => 0, 'return_format' => 'id' ),
					array( 'key' => 'field_gt_many', 'name' => 'gate_t_many', 'type' => 'relationship', 'return_format' => 'id' ),
					array( 'key' => 'field_gt_tax', 'name' => 'gate_t_tax', 'type' => 'taxonomy', 'taxonomy' => self::NO_TAX, 'field_type' => 'multi_select', 'return_format' => 'id' ),
					array(
						'key'        => 'field_gt_rows',
						'name'       => 'gate_t_rows',
						'type'       => 'repeater',
						'sub_fields' => array(
							array( 'key' => 'field_gt_rows_text', 'name' => 'text', 'type' => 'text' ),
							array( 'key' => 'field_gt_rows_flag', 'name' => 'flag', 'type' => 'true_false' ),
							array(
								'key'               => 'field_gt_rows_note',
								'name'              => 'note',
								'type'              => 'text',
								'conditional_logic' => array( array( array( 'field' => 'field_gt_rows_flag', 'operator' => '==', 'value' => '1' ) ) ),
							),
							array( 'key' => 'field_gt_rows_tax', 'name' => 'tax', 'type' => 'taxonomy', 'taxonomy' => self::NO_TAX, 'field_type' => 'multi_select', 'return_format' => 'id' ),
							array( 'key' => 'field_gt_rows_link', 'name' => 'link', 'type' => 'post_object', 'multiple' => 0, 'return_format' => 'id' ),
							array(
								'key'        => 'field_gt_rows_box',
								'name'       => 'box',
								'type'       => 'group',
								'sub_fields' => array(
									array( 'key' => 'field_gt_rows_box_link', 'name' => 'link', 'type' => 'post_object', 'multiple' => 0, 'return_format' => 'id' ),
								),
							),
						),
					),
					array(
						'key'        => 'field_gt_box',
						'name'       => 'gate_t_box',
						'type'       => 'group',
						'sub_fields' => array(
							// Shown only when the top-level gate_t_flag is on: a sub-field's rule may name a field outside its group.
							array(
								'key'               => 'field_gt_box_text',
								'name'              => 'text',
								'type'              => 'text',
								'conditional_logic' => array( array( array( 'field' => 'field_gt_flag', 'operator' => '==', 'value' => '1' ) ) ),
							),
							array( 'key' => 'field_gt_box_flag', 'name' => 'flag', 'type' => 'true_false' ),
							array( 'key' => 'field_gt_box_link', 'name' => 'link', 'type' => 'post_object', 'multiple' => 0, 'return_format' => 'id' ),
							array(
								'key'        => 'field_gt_box_inner',
								'name'       => 'inner',
								'type'       => 'group',
								'sub_fields' => array(
									array( 'key' => 'field_gt_box_inner_link', 'name' => 'link', 'type' => 'post_object', 'multiple' => 0, 'return_format' => 'id' ),
								),
							),
						),
					),
					array(
						'key'        => 'field_gt_empty',
						'name'       => 'gate_t_empty',
						'type'       => 'group',
						'sub_fields' => array(
							array( 'key' => 'field_gt_empty_link', 'name' => 'link', 'type' => 'post_object', 'multiple' => 0, 'return_format' => 'id' ),
						),
					),
				),
			)
		);
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( self::GROUP );
		}
		parent::tear_down();
	}

	/** A bare provider post: none of Find-a-Doc's fields are set, and no excerpt (the factory makes one up). */
	private function provider( array $args = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_type' => 'provider', 'post_status' => 'publish', 'post_title' => 'Doe, Jane', 'post_excerpt' => '' ), $args ) );
	}

	/* build_input() ------------------------------------------------------ */

	public function test_build_input_keeps_what_the_form_would_submit_and_nothing_else(): void {
		$linked = self::factory()->post->create();
		$ref    = $this->provider();
		update_field( 'field_gt_flag', 1, $ref );
		update_field( 'field_gt_tax', array( 5 ), $ref );
		update_field(
			'field_gt_rows',
			array(
				// Flag off: the note is hidden. The missing taxonomy and the blank link are not sent, and
				// the group of one blank link comes out empty, so it is not sent either.
				array( 'field_gt_rows_text' => 'first', 'field_gt_rows_flag' => 0, 'field_gt_rows_note' => 'hidden', 'field_gt_rows_tax' => array( 5 ), 'field_gt_rows_link' => '', 'field_gt_rows_box' => array( 'field_gt_rows_box_link' => '' ) ),
				// Flag on: the note is sent. Blank text is a value the form sends.
				array( 'field_gt_rows_text' => '', 'field_gt_rows_flag' => 1, 'field_gt_rows_note' => 'shown', 'field_gt_rows_box' => array( 'field_gt_rows_box_link' => $linked ) ),
			),
			$ref
		);
		update_field( 'field_gt_box', array( 'field_gt_box_text' => 'boxed', 'field_gt_box_flag' => 1, 'field_gt_box_link' => '', 'field_gt_box_inner' => array( 'field_gt_box_inner_link' => '' ) ), $ref );
		update_field( 'field_gt_empty', array( 'field_gt_empty_link' => '' ), $ref );

		$built = ( new Provider_Gate() )->build_input( $ref );
		$in    = $built['input'];

		$this->assertSame( true, $in['gate_t_flag'], 'a true_false field is sent as a boolean' );
		$this->assertArrayNotHasKey( 'gate_t_tax', $in );
		$this->assertContains( 'gate_t_tax (taxonomy ' . self::NO_TAX . ' is not registered)', $built['skipped'] );
		$this->assertSame(
			array(
				array( 'text' => 'first', 'flag' => false ),
				array( 'text' => '', 'flag' => true, 'note' => 'shown', 'box' => array( 'link' => (string) $linked ) ),
			),
			$in['gate_t_rows']
		);
		$this->assertSame( array( 'text' => 'boxed', 'flag' => true ), $in['gate_t_box'], 'blank link and the empty inner group left out; text shown by the top-level flag' );
		$this->assertArrayNotHasKey( 'gate_t_empty', $in, 'a group with nothing to send is not sent' );
		$this->assertArrayNotHasKey( 'gate_t_text', $in, 'an unset field is not sent' );
	}

	public function test_a_sub_field_hidden_by_a_top_level_rule_is_left_out(): void {
		$ref = $this->provider();
		update_field( 'field_gt_flag', 0, $ref );
		update_field( 'field_gt_box', array( 'field_gt_box_text' => 'boxed', 'field_gt_box_flag' => 0 ), $ref );

		$in = ( new Provider_Gate() )->build_input( $ref )['input'];

		$this->assertSame( array( 'flag' => false ), $in['gate_t_box'] );
	}

	public function test_a_link_to_a_deleted_post_is_dropped_and_named(): void {
		$gone = self::factory()->post->create();
		$ref  = $this->provider();
		update_field( 'field_gt_single', $gone, $ref );
		wp_delete_post( $gone, true );

		$built = ( new Provider_Gate() )->build_input( $ref );

		$this->assertArrayNotHasKey( 'gate_t_single', $built['input'] );
		$this->assertContains( 'gate_t_single link(s) to deleted post(s) ' . $gone, $built['skipped'] );
	}

	/* write_twin() ------------------------------------------------------- */

	public function test_the_twin_is_a_draft_named_after_the_reference_with_its_featured_image(): void {
		$made = self::provider_through_writer();
		$this->assertIsArray( $made['result'] );
		$ref   = $made['result']['post_id'];
		$image = self::factory()->attachment->create_object( 'headshot.jpg', $ref, array( 'post_mime_type' => 'image/jpeg' ) );
		set_post_thumbnail( $ref, $image );
		$gate = new Provider_Gate();

		$input = $gate->build_input( $ref )['input'];
		// Find-a-Doc's form has a featured-image field (_thumbnail_id), so the input carries the image
		// too. Without it, as when that field is hidden, the twin still gets the reference's image.
		$this->assertSame( (string) $image, (string) $input['_thumbnail_id'] );
		unset( $input['_thumbnail_id'] );

		[ $twin ] = self::tolerating_fad_warnings( static fn () => $gate->write_twin( $ref, $input ) );

		$this->assertIsInt( $twin, is_wp_error( $twin ) ? wp_json_encode( $twin->get_error_data() ) : '' );
		$this->assertSame( 'draft', get_post_status( $twin ) );
		$this->assertSame( get_the_title( $ref ) . Provider_Gate::TWIN_SUFFIX, get_post( $twin )->post_title );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $twin ) );
		$this->assertTrue( Provider_Gate::is_twin( $twin ) );
	}

	public function test_without_a_featured_image_the_twin_stores_none(): void {
		$made = self::provider_through_writer();
		$this->assertIsArray( $made['result'] );
		$ref  = $made['result']['post_id'];
		$gate = new Provider_Gate();

		[ $twin ] = self::tolerating_fad_warnings( static fn () => $gate->write_twin( $ref, $gate->build_input( $ref )['input'] ) );

		$this->assertIsInt( $twin );
		// 1058617 on uamshealth.com: the gate once stored "0" here, where the form stores nothing.
		$this->assertFalse( metadata_exists( 'post', $twin, '_thumbnail_id' ) );
	}

	public function test_a_writer_refusal_comes_back_as_the_error_and_writes_nothing(): void {
		$ref    = $this->provider();
		$before = (int) wp_count_posts( 'provider' )->draft;

		$twin = ( new Provider_Gate() )->write_twin( $ref, array( 'physician_first_name' => 'Only' ) );

		$this->assertWPError( $twin, 'the form refuses a provider without its required fields' );
		$this->assertSame( $before, (int) wp_count_posts( 'provider' )->draft );
	}

	/* is_twin() ---------------------------------------------------------- */

	public function test_only_an_unpublished_provider_with_the_twin_title_is_a_twin(): void {
		$title = 'Doe, Jane' . Provider_Gate::TWIN_SUFFIX;
		$this->assertTrue( Provider_Gate::is_twin( $this->provider( array( 'post_status' => 'draft', 'post_title' => $title ) ) ) );
		$this->assertTrue( Provider_Gate::is_twin( $this->provider( array( 'post_status' => 'trash', 'post_title' => $title ) ) ), 'a trashed twin' );
		$this->assertFalse( Provider_Gate::is_twin( $this->provider( array( 'post_status' => 'publish', 'post_title' => $title ) ) ) );
		$this->assertFalse( Provider_Gate::is_twin( $this->provider( array( 'post_status' => 'pending', 'post_title' => $title ) ) ) );
		$this->assertFalse( Provider_Gate::is_twin( $this->provider( array( 'post_status' => 'draft' ) ) ), 'not the twin title' );
		$this->assertFalse( Provider_Gate::is_twin( $this->provider( array( 'post_status' => 'draft', 'post_title' => $title . ' copy' ) ) ), 'the suffix must end the title' );
		$this->assertFalse( Provider_Gate::is_twin( self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => $title ) ) ), 'not a provider' );
		$this->assertFalse( Provider_Gate::is_twin( 0 ) );
	}

	/* compare() ---------------------------------------------------------- */

	public function test_identical_records_have_no_differences_and_deprecated_fields_are_named(): void {
		$out = ( new Provider_Gate() )->compare( $this->provider(), $this->provider( array( 'post_status' => 'draft' ) ) );

		$this->assertSame( array(), $out['diffs'] );
		$this->assertContains( 'Not compared (deprecated, not writable): physician_prefix, physician_academic_short_bio, physician_academic_office, physician_academic_map, physician_contact_information, physician_clinical_admin_title, physician_institute_affiliation, physician_academic_college, physician_academic_position.', $out['notes'] );
	}

	public function test_a_deprecated_field_is_not_compared(): void {
		$ref = $this->provider();
		update_post_meta( $ref, 'physician_prefix', 'Dr.' );

		$this->assertSame( array(), ( new Provider_Gate() )->compare( $ref, $this->provider() )['diffs'] );
	}

	public function test_a_different_value_is_reported_with_both_sides(): void {
		$ref  = $this->provider();
		$twin = $this->provider();
		update_field( 'field_gt_text', 'reference text', $ref );
		update_field( 'field_gt_text', ' twin text ', $twin );

		$this->assertSame(
			array( array( 'what' => 'acf:gate_t_text', 'reference' => 'reference text', 'twin' => ' twin text ' ) ),
			( new Provider_Gate() )->compare( $ref, $twin )['diffs']
		);
	}

	public function test_no_value_blank_and_empty_list_are_the_same_and_whitespace_is_ignored(): void {
		$ref  = $this->provider();
		$twin = $this->provider();
		update_field( 'field_gt_single', '', $twin ); // Stored blank; never set on the reference.
		update_post_meta( $ref, 'gate_t_many', '' ); // A list stored blank on one side, as an empty list on the other.
		update_post_meta( $twin, 'gate_t_many', array() );
		update_post_meta( $twin, 'gate_t_rows', array() );
		update_post_meta( $twin, '_gate_t_rows', 'field_gt_rows' );
		update_field( 'field_gt_text', 'same', $ref );
		update_field( 'field_gt_text', "  same\n", $twin );

		$this->assertSame( array(), ( new Provider_Gate() )->compare( $ref, $twin )['diffs'] );
	}

	public function test_a_value_loaded_as_true_equals_a_stored_one(): void {
		// ACF reads a stored true_false as '1'; a filter on the load may hand back true instead.
		$ref  = $this->provider();
		$twin = $this->provider();
		update_field( 'field_gt_flag', 1, $twin );
		$as_true = static function ( $value, $post_id ) use ( $ref ) {
			return (int) $post_id === $ref ? true : $value;
		};
		add_filter( 'acf/load_value/key=field_gt_flag', $as_true, 10, 2 );

		$this->assertSame( array(), ( new Provider_Gate() )->compare( $ref, $twin )['diffs'] );
	}

	public function test_a_link_to_a_deleted_post_counts_as_no_link(): void {
		$gone = self::factory()->post->create();
		$ref  = $this->provider();
		$twin = $this->provider();
		update_field( 'field_gt_single', $gone, $ref );
		wp_delete_post( $gone, true );
		$gate = new Provider_Gate();

		$this->assertSame( array(), $gate->compare( $ref, $twin )['diffs'], 'the form would drop it too' );

		$kept = self::factory()->post->create();
		update_field( 'field_gt_single', $kept, $ref );
		$this->assertSame( array( 'acf:gate_t_single' ), array_column( $gate->compare( $ref, $twin )['diffs'], 'what' ), 'a link to a live post still counts' );
	}

	public function test_long_values_are_shortened_to_sixty_characters(): void {
		$ref  = $this->provider();
		$twin = $this->provider();
		$long = str_repeat( 'é', 61 );
		update_field( 'field_gt_text', $long, $ref );
		update_field( 'field_gt_text', str_repeat( 'é', 60 ), $twin );

		$diff = ( new Provider_Gate() )->compare( $ref, $twin )['diffs'][0];

		$this->assertSame( str_repeat( 'é', 57 ) . '...', $diff['reference'] );
		$this->assertSame( str_repeat( 'é', 60 ), $diff['twin'], 'sixty characters are shown whole' );
	}

	public function test_post_row_differences_are_reported(): void {
		$parent = $this->provider();
		$ref    = $this->provider( array( 'post_excerpt' => 'Short bio.', 'menu_order' => 2 ) );
		$twin   = $this->provider( array( 'post_parent' => $parent ) );

		$this->assertSame(
			array(
				array( 'what' => 'post:post_excerpt', 'reference' => 'Short bio.', 'twin' => '' ),
				array( 'what' => 'post:post_parent', 'reference' => '0', 'twin' => (string) $parent ),
				array( 'what' => 'post:menu_order', 'reference' => '2', 'twin' => '0' ),
			),
			( new Provider_Gate() )->compare( $ref, $twin )['diffs']
		);
	}

	public function test_term_differences_are_reported_by_taxonomy(): void {
		$a    = self::factory()->term->create( array( 'taxonomy' => 'language', 'name' => 'Spanish' ) );
		$b    = self::factory()->term->create( array( 'taxonomy' => 'language', 'name' => 'Arabic' ) );
		$ref  = $this->provider();
		$twin = $this->provider();
		wp_set_object_terms( $ref, array( $a, $b ), 'language' );
		wp_set_object_terms( $twin, array( $b, $a ), 'language' );
		$gate = new Provider_Gate();

		$this->assertSame( array(), $gate->compare( $ref, $twin )['diffs'], 'the same terms in another order' );

		wp_set_object_terms( $twin, array( $b ), 'language' );
		$ids = array( $a, $b );
		sort( $ids );
		$this->assertSame(
			array( array( 'what' => 'terms:language', 'reference' => implode( ',', $ids ), 'twin' => (string) $b ) ),
			$gate->compare( $ref, $twin )['diffs']
		);
	}

	public function test_without_the_custom_tables_only_the_facetwp_and_table_checks_are_skipped(): void {
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'uamswp_physicians' ) ), 'this file runs without the custom table' );

		$out = ( new Provider_Gate() )->compare( $this->provider(), $this->provider( array( 'post_status' => 'draft' ) ) );

		$this->assertCount( 1, $out['notes'], 'only the deprecated-fields note: ' . implode( ' | ', $out['notes'] ) );
	}
}
