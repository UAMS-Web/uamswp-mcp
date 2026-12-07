<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Abilities\Clinical;
use UAMSWP\MCP\Services\Clinical_Types;
use UamswpMcp\Tests\Support\IntegrationTestCase;

require_once dirname( __DIR__ ) . '/Support/FacetWpStandIn.php';

/**
 * Abilities\Clinical: Clinical::write(), the path every create-<type> and
 * update-<type> tool takes, and link_content()'s refusals. ClinicalWriterTest
 * runs Find-a-Doc's own save chain for providers; this class tests the rules
 * write() adds around it, mostly with conditions and treatments, which have
 * no required fields.
 *
 * Locations and areas of expertise have many required fields. Where a test
 * needs a valid one, it makes every field optional for that test through
 * ACF's acf/load_fields filter, which ACF applies on every read; the hooks are
 * reset after each test.
 *
 * Hand mutations of definitions(), write() and link_content(), each applied
 * alone and reverted: 36 of 37 fail at least one test here, in
 * ClinicalWriterTest or in the ProviderGate tests (October 12, 2026, PHP 8.4,
 * WordPress 7.1.3). One survives as equivalent: dropping the writer's own
 * warnings when the location warnings are added, because Acf_Writer adds none
 * today.
 *
 * @see includes/abilities/class-clinical.php
 */
final class ClinicalTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_save_post' ) || ! post_type_exists( 'condition' ) ) {
			$this->markTestSkipped( 'ACF PRO and Find-a-Doc are required.' );
		}
		$admin = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// Find-a-Doc grants its post-type capabilities on activation, which the test site skips.
		foreach ( array_keys( Clinical_Types::types() ) as $type ) {
			foreach ( (array) get_post_type_object( $type )->cap as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		wp_set_current_user( $admin->ID );
	}

	/** Make every ACF field optional for this test (see the class comment). */
	private static function nothing_required(): void {
		add_filter(
			'acf/load_fields',
			static fn ( $fields ) => array_map( static fn ( $f ) => is_array( $f ) ? array_merge( $f, array( 'required' => 0 ) ) : $f, (array) $fields )
		);
	}

	private function post( string $type, string $title, array $more = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_type' => $type, 'post_title' => $title, 'post_status' => 'publish' ), $more ) );
	}

	/* definitions() ---------------------------------------------------------- */

	public function test_a_type_the_site_does_not_have_gets_no_tools(): void {
		global $wp_post_types;
		$saved = $wp_post_types['treatment'];
		unset( $wp_post_types['treatment'] );
		try {
			$names = array_keys( Clinical::definitions() );
		} finally {
			$wp_post_types['treatment'] = $saved;
		}

		$this->assertNotContains( 'create-treatment', $names );
		$this->assertNotContains( 'update-treatment', $names );
		$this->assertContains( 'create-condition', $names );
		$this->assertContains( 'link-content', $names );
	}

	/* write(): post fields --------------------------------------------------- */

	public function test_post_fields_are_cleaned_and_passed_to_the_writer(): void {
		$parent = $this->post( 'condition', 'Heart disease' );
		$image  = self::factory()->attachment->create_object( array( 'file' => 'a.jpg', 'post_mime_type' => 'image/jpeg' ) );

		$out = Clinical::write(
			'condition',
			0,
			array(
				'title'          => '<b>Arrhythmia</b>',
				'slug'           => 'Heart Rhythm',
				'excerpt'        => 'Conditions do not take an excerpt.',
				'menu_order'     => '3',
				'parent'         => 'Heart disease',
				'featured_image' => $image,
				'dry_run'        => true,
			)
		);

		$this->assertTrue( $out['dry_run'] );
		$this->assertSame(
			array(
				'post_title'  => 'Arrhythmia',
				'post_name'   => 'heart-rhythm',
				'menu_order'  => 3,
				'post_parent' => $parent,
				'meta_input'  => array( '_thumbnail_id' => $image ),
			),
			$out['post']
		);
		$this->assertSame( array(), $out['warnings'] );
	}

	public function test_an_excerpt_is_taken_where_the_type_supports_it(): void {
		self::nothing_required();

		$out = Clinical::write( 'expertise', 0, array( 'title' => 'Cardiology', 'excerpt' => "Line one\n<b>Line</b> two", 'featured_image' => '', 'dry_run' => true ) );

		$this->assertSame( array( 'post_title' => 'Cardiology', 'post_excerpt' => "Line one\nLine two" ), $out['post'], 'a blank image is ignored' );
	}

	public function test_a_parent_or_image_that_is_not_there_is_refused(): void {
		$this->assertSame( 'No post matches "zz none".', Clinical::write( 'condition', 0, array( 'title' => 'T', 'parent' => 'zz none' ) )->get_error_message() );
		$this->assertSame( 'uamswp_remote_image', Clinical::write( 'condition', 0, array( 'title' => 'T', 'featured_image' => 'https://elsewhere.example/a.jpg' ) )->get_error_code() );
		$this->assertSame( 0, (int) ( new \WP_Query( array( 'post_type' => 'condition', 'title' => 'T', 'post_status' => 'any' ) ) )->found_posts );
	}

	public function test_a_parent_is_looked_up_among_the_same_type(): void {
		$own = $this->post( 'condition', 'Asthma' );
		$this->post( 'treatment', 'Asthma' );

		$this->assertSame( $own, Clinical::write( 'condition', 0, array( 'title' => 'T', 'parent' => 'Asthma', 'dry_run' => true ) )['post']['post_parent'] );
	}

	/* write(): locations --------------------------------------------------------- */

	public function test_a_location_ignores_a_parent_and_warns_about_high_visibility_fields(): void {
		self::nothing_required();

		$out = Clinical::write(
			'location',
			0,
			array(
				'title'   => 'Clinic',
				'parent'  => 'zz not looked up',
				'fields'  => array( 'location_closing' => '1', 'location_phone' => '(501) 555-0100', 'location_hidden' => '1' ),
				'dry_run' => true,
			)
		);

		$this->assertIsArray( $out, is_wp_error( $out ) ? wp_json_encode( $out->get_error_data() ) : '' );
		$this->assertSame( array( 'post_title' => 'Clinic' ), $out['post'], 'the parent comes from location_parent, not the input' );
		$this->assertSame(
			array(
				'High-visibility field changed: location_closing. Confirm with the location owner before publishing.',
				'High-visibility field changed: location_hidden. Confirm with the location owner before publishing.',
			),
			$out['warnings'],
			'one per high-visibility field given, in the configured order; not for the phone'
		);
	}

	/* write(): saving ---------------------------------------------------------------- */

	public function test_a_saved_write_keeps_its_token_reindexes_and_a_repeat_returns_the_first(): void {
		$before = count( FWP()->indexer->indexed );

		$first = Clinical::write( 'condition', 0, array( 'title' => 'Gout', 'client_token' => 'c-1' ) );
		$this->assertIsArray( $first, is_wp_error( $first ) ? wp_json_encode( $first->get_error_data() ) : '' );
		$id = $first['post_id'];
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'c-1', get_post_meta( $id, '_uamswp_mcp_client_token', true ) );
		$this->assertSame( array( $id ), array_slice( FWP()->indexer->indexed, $before ), 'FacetWP indexes the final post row' );

		$again = Clinical::write( 'condition', 0, array( 'title' => 'Gout', 'client_token' => 'c-1' ) );
		$this->assertTrue( $again['idempotent_replay'] );
		$this->assertSame( $id, $again['post_id'] );
		$this->assertNotSame( $id, Clinical::write( 'treatment', 0, array( 'title' => 'Gout', 'client_token' => 'c-1' ) )['post_id'], 'a token is per type' );

		$plain = Clinical::write( 'condition', 0, array( 'title' => 'No token' ) );
		$this->assertFalse( metadata_exists( 'post', $plain['post_id'], '_uamswp_mcp_client_token' ), 'no token, no meta row' );
	}

	public function test_an_update_with_a_token_updates_that_post(): void {
		$first = Clinical::write( 'condition', 0, array( 'title' => 'Gout', 'client_token' => 'c-2' ) )['post_id'];
		$other = $this->post( 'condition', 'Lupus' );

		$out = Clinical::write( 'condition', $other, array( 'title' => 'Lupus (SLE)', 'client_token' => 'c-2' ) );

		$this->assertSame( $other, $out['post_id'], 'not a replay of the post that holds the token' );
		$this->assertArrayNotHasKey( 'idempotent_replay', $out );
		$this->assertSame( 'Lupus (SLE)', get_the_title( $other ) );
		$this->assertSame( 'Gout', get_the_title( $first ) );
	}

	public function test_a_provider_write_refuses_derived_fields_and_posts_the_form_fields(): void {
		self::nothing_required();

		$this->assertSame( 'This field is derived on save and cannot be set directly.', Clinical::write( 'provider', 0, array( 'title' => 'P', 'fields' => array( 'physician_full_name' => 'X' ), 'dry_run' => true ) )->get_error_data()['errors'][0]['message'] );

		// ACF's own validation still asks for these three; nothing else is given.
		$loc = $this->post( 'location', 'Clinic' );
		$out = Clinical::write( 'provider', 0, array( 'title' => 'P', 'fields' => array( 'physician_first_name' => 'Jane', 'physician_last_name' => 'Doe', 'physician_locations' => array( $loc ) ), 'dry_run' => true ) );
		$this->assertIsArray( $out, is_wp_error( $out ) ? wp_json_encode( $out->get_error_data() ) : '' );
		$this->assertSame( 'Doe', $out['would_write']['physician_last_name'] );
		$this->assertSame( '', $out['would_write']['physician_middle_name'], 'read straight from the form post by Find-a-Doc, so posted blank as the form does' );
		$this->assertSame( '', $out['would_write']['physician_pedigree'] );
	}

	public function test_an_update_writes_that_post_and_a_writer_refusal_is_passed_on(): void {
		$id = $this->post( 'condition', 'Old name' );

		$this->assertSame( $id, Clinical::write( 'condition', $id, array( 'title' => 'New name' ) )['post_id'] );
		$this->assertSame( 'New name', get_the_title( $id ) );
		$this->assertSame( 'uamswp_validation', Clinical::write( 'condition', $id, array( 'fields' => array( 'zz_unknown' => 1 ) ) )->get_error_code() );
	}

	/* link_content(): refusals ------------------------------------------------------------ */

	public function test_link_refusals(): void {
		$cond = $this->post( 'condition', 'Gout' );
		$prov = $this->post( 'provider', 'Doe, Jane' );

		$this->assertSame( 'No relationship field from provider to provider.', Clinical::link_content( array( 'from' => $prov, 'from_type' => 'provider', 'to' => $prov, 'to_type' => 'provider' ) )->get_error_message() );
		$this->assertSame( 'uamswp_no_post', Clinical::link_content( array( 'from' => 999999, 'from_type' => 'condition', 'to' => $prov, 'to_type' => 'provider' ) )->get_error_code() );
		$this->assertSame( 'uamswp_no_post', Clinical::link_content( array( 'from' => $cond, 'from_type' => 'condition', 'to' => 999999, 'to_type' => 'provider' ) )->get_error_code() );
		$this->assertSame( 'uamswp_no_post', Clinical::link_content( array( 'from' => $prov, 'from_type' => 'condition', 'to' => $prov, 'to_type' => 'provider' ) )->get_error_code(), 'the source must be of from_type' );

		add_filter( 'acf/load_fields', static fn ( $fields ) => array_values( array_filter( (array) $fields, static fn ( $f ) => ( $f['name'] ?? '' ) !== 'condition_physicians' ) ) );
		$this->assertSame( 'Field condition_physicians is not defined on condition.', Clinical::link_content( array( 'from' => $cond, 'from_type' => 'condition', 'to' => $prov, 'to_type' => 'provider' ) )->get_error_message() );
	}
}
