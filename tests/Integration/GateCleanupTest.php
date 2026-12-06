<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Provider_Gate;
use UamswpMcp\Tests\Support\FindADocTables;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * The gate deletes its twin and takes it out of every list that links to it (October 2, 2026:
 * 22 trashed twins on the dev copy were still listed on conditions, treatments, clinical
 * resources, and areas of expertise).
 */
final class GateCleanupTest extends IntegrationTestCase {

	use FindADocTables;

	public static function wpSetUpBeforeClass(): void {
		self::create_find_a_doc_tables();
	}

	public static function wpTearDownAfterClass(): void {
		self::drop_find_a_doc_tables();
	}

	public function test_without_id_handles_each_stored_form(): void {
		$this->assertSame( serialize( array( '5', '7' ) ), Provider_Gate::without_id( serialize( array( '5', '99', '7' ) ), 99 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertSame( serialize( array( 5 ) ), Provider_Gate::without_id( serialize( array( 5, 99 ) ), 99 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertSame( '["5"]', Provider_Gate::without_id( '["5","99"]', 99 ) );
		$this->assertSame( '[5]', Provider_Gate::without_id( '{"0":5,"3":99}', 99 ) );
		$this->assertSame( '', Provider_Gate::without_id( serialize( array( '99' ) ), 99 ), 'emptied list is stored empty' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertNull( Provider_Gate::without_id( serialize( array( '990', '9' ) ), 99 ), 'no partial match' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->assertNull( Provider_Gate::without_id( 'plain text with 99 in it', 99 ) );
	}

	public function test_remove_twin_deletes_it_and_unlinks_it(): void {
		if ( ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'Needs Find-a-Doc.' );
		}
		$twin  = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'draft', 'post_title' => 'Doe, Jane' . Provider_Gate::TWIN_SUFFIX ) );
		$other = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'publish', 'post_title' => 'Roe, Rick' ) );
		$cond  = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish' ) );
		update_post_meta( $cond, 'condition_physicians', array( (string) $other, (string) $twin ) );
		update_post_meta( $cond, 'only_twin', array( (string) $twin ) );

		$r = Provider_Gate::remove_twin( $twin );
		$this->assertIsArray( $r );
		$this->assertSame( 2, $r['lists'] );
		$this->assertNull( get_post( $twin ), 'deleted for good, not trashed' );
		$this->assertSame( array( (string) $other ), get_post_meta( $cond, 'condition_physicians', true ) );
		$this->assertSame( '', get_post_meta( $cond, 'only_twin', true ) );

		$this->assertWPError( Provider_Gate::remove_twin( $other ), 'a real provider is never removed' );
		$this->assertNotNull( get_post( $other ) );
		$published_twin_title = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'publish', 'post_title' => 'X' . Provider_Gate::TWIN_SUFFIX ) );
		$this->assertWPError( Provider_Gate::remove_twin( $published_twin_title ), 'never a published post' );
	}
}
