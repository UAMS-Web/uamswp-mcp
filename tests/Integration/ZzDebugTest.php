<?php

declare( strict_types=1 );

use UamswpMcp\Tests\Support\FindADocTables;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use UamswpMcp\Tests\Support\ProviderFixture;

/** Temporary: what the writer stores under the CI's ACF PRO. Removed before review. */
final class ZzDebugTest extends IntegrationTestCase {

	use ProviderFixture;
	use FindADocTables;

	public static function wpSetUpBeforeClass(): void {
		self::create_find_a_doc_tables();
	}

	public static function wpTearDownAfterClass(): void {
		self::drop_find_a_doc_tables();
	}

	public function test_dump(): void {
		if ( ! function_exists( 'acf_save_post' ) || ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'ACF PRO and Find-a-Doc are required.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$made = self::provider_through_writer();
		$id   = $made['result']['post_id'] ?? 0;
		$out  = array( 'acf' => ACF_VERSION, 'warnings' => array_slice( $made['warnings'], 0, 8 ), 'made' => array( $made['region'], $made['portal'], $made['location'] ) );
		foreach ( array( 'physician_locations', 'physician_region', 'physician_portal', 'physician_title', 'physician_gmb_cat', 'physician_degree' ) as $name ) {
			$field        = acf_get_field( $name );
			$out[ $name ] = array(
				'meta'  => get_post_meta( $id, $name, true ),
				'field' => get_field( $name, $id, false ),
				'def'   => array_intersect_key( (array) $field, array_flip( array( 'key', 'type', 'taxonomy', 'load_terms', 'save_terms', 'conditional_logic' ) ) ),
			);
		}
		$out['location'] = array(
			'region_meta' => get_post_meta( $made['location'], 'location_region', true ),
			'region'      => get_field( 'location_region', $made['location'] ),
			'portal'      => get_field( 'location_portal', $made['location'] ),
		);
		fwrite( STDERR, "\nDBG " . wp_json_encode( $out ) . "\n" );
		$this->assertTrue( true );
	}
}
