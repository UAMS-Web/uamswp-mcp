<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Reference_Resolver;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Reference_Resolver's lookups that the tool tests do not reach: a term by
 * name when its slug differs, a term found by a partial search, an unknown
 * taxonomy, and an attachment found by its media-library URL. The tool tests
 * (DiscoveryTest, AcfWriterTest, ContentTest) cover the rest through the tools.
 *
 * Hand mutations, each applied alone and reverted, every one failing a test
 * here (October 12, 2026): accepting an unknown taxonomy, dropping the name
 * lookup, not taking a single search match, not trimming, and dropping the
 * media-library URL lookup.
 *
 * @see includes/services/class-reference-resolver.php
 */
final class ReferenceResolverTest extends IntegrationTestCase {

	public function test_a_term_is_found_by_slug_then_name_then_a_single_search_match(): void {
		$r      = new Reference_Resolver();
		$by_any = self::factory()->category->create( array( 'name' => 'Cardiology', 'slug' => 'zz-heart' ) );

		$this->assertSame( $by_any, $r->term( 'category', 'zz-heart' ), 'by slug' );
		$this->assertSame( $by_any, $r->term( 'category', 'Cardiology' ), 'by name, though the slug differs' );
		$this->assertSame( $by_any, $r->term( 'category', ' Cardio ' ), 'one search match, trimmed' );
		$this->assertSame( $by_any, $r->term( 'category', (string) $by_any ), 'by ID' );

		$clinic = self::factory()->category->create( array( 'name' => 'Cardiology Clinic', 'slug' => 'zz-clinic' ) );
		$this->assertSame( $by_any, $r->term( 'category', 'Cardiology' ), 'an exact name wins over a search that also finds Cardiology Clinic' );
		$this->assertSame( $clinic, $r->term( 'category', 'Cardiology Clinic' ) );
	}

	public function test_a_term_in_an_unknown_taxonomy_is_refused(): void {
		$out = ( new Reference_Resolver() )->term( 'zz_no_such_tax', 'x' );

		$this->assertSame( 'uamswp_bad_taxonomy', $out->get_error_code() );
		$this->assertSame( 'Taxonomy zz_no_such_tax is not registered on this site.', $out->get_error_message() );
	}

	public function test_an_attachment_is_found_by_its_media_library_url(): void {
		$id  = self::factory()->attachment->create_object( array( 'file' => '2026/10/zz-photo.jpg', 'post_mime_type' => 'image/jpeg' ) );
		$url = wp_get_upload_dir()['baseurl'] . '/2026/10/zz-photo.jpg';

		$this->assertSame( $id, ( new Reference_Resolver() )->attachment( $url ) );
		$this->assertSame( 'uamswp_remote_image', ( new Reference_Resolver() )->attachment( wp_get_upload_dir()['baseurl'] . '/2026/10/zz-missing.jpg' )->get_error_code() );
	}
}
