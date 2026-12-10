<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Acf_Writer;
use UamswpMcp\Tests\Support\FindADocTables;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use UamswpMcp\Tests\Support\ProviderFixture;

/**
 * Runs only when ACF PRO and UAMSWP-Find-a-Doc are loaded in the test install.
 * This is the automated form of the Phase 0 gate; wp uamswp-mcp diff-provider is the
 * same check against a real reference record on staging.
 */
final class ClinicalWriterTest extends IntegrationTestCase {

	use ProviderFixture;
	use FindADocTables;

	public static function wpSetUpBeforeClass(): void {
		self::create_find_a_doc_tables();
	}

	public static function wpTearDownAfterClass(): void {
		self::drop_find_a_doc_tables();
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_save_post' ) || ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'ACF PRO and Find-a-Doc are required.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_provider_derivations_run_through_writer(): void {
		$made     = self::provider_through_writer();
		$r        = $made['result'];
		$location = $made['location'];
		// Fields Find-a-Doc reads from the form post (pedigree was not given here) are posted blank,
		// as the admin form posts them, so none of them is reported missing.
		$this->assertSame( array(), array_values( array_filter( $made['warnings'], static function ( $w ) { return false !== strpos( $w, 'Undefined array key' ); } ) ), implode( ' | ', $made['warnings'] ) );
		$this->assertIsArray( $r, is_wp_error( $r ) ? wp_json_encode( $r->get_error_data() ) : '' );
		$id = $r['post_id'];
		$this->assertStringStartsWith( 'Jane Q Doe', (string) get_field( 'physician_full_name', $id, false ), 'full name derived by physician_save_post' );
		// Taxonomy fields read back as a list of IDs (one here).
		$this->assertSame( array( $made['region'] ), array_map( 'intval', (array) get_field( 'physician_region', $id, false ) ), 'region copied from location' );
		$this->assertSame( array( $made['portal'] ), array_map( 'intval', (array) get_field( 'physician_portal', $id, false ) ), 'portal copied from location' );
		$this->assertContains( $id, array_map( 'intval', (array) get_field( 'physician_locations', $location, false ) ), 'bidirectional sync wrote the location side' );

		// The Phase 0 gate on this provider: rebuild it as input, write a twin, compare. No featured
		// image here, which is the case where the gate once stored "0" (1058617 on uamshealth.com).
		// A link to a location that was deleted since, as on 40 providers on uamshealth.com; the form
		// drops it on save, so the gate does too. The link is planted after the deletion, because
		// Find-a-Doc now removes a post's links as it is deleted.
		$gone = self::factory()->post->create( array( 'post_type' => 'location', 'post_status' => 'publish' ) );
		wp_delete_post( $gone, true );
		update_post_meta( $id, 'physician_locations', array_merge( array_map( 'strval', (array) get_post_meta( $id, 'physician_locations', true ) ), array( (string) $gone ) ) );
		$gate  = new \UAMSWP\MCP\Services\Provider_Gate();
		$built = $gate->build_input( $id );
		$this->assertStringContainsString( 'deleted post', implode( ' ', $built['skipped'] ) );
		set_error_handler( static function ( $no, $str, $file ) { return false !== stripos( $file, 'Find-a-Doc' ); }, E_WARNING | E_NOTICE );
		try {
			$twin = $gate->write_twin( $id, $built['input'] );
		} finally {
			restore_error_handler();
		}
		$this->assertIsInt( $twin, is_wp_error( $twin ) ? wp_json_encode( $twin->get_error_data() ) : '' );
		$out = $gate->compare( $id, $twin );
		$this->assertSame( array(), $out['diffs'], wp_json_encode( $out['diffs'] ) );
	}

	public function test_brand_org_setting_shows_the_hidden_field(): void {
		$rule = static function (): array {
			if ( function_exists( 'acf_get_store' ) ) {
				acf_get_store( 'fields' )->reset(); // Fields are cached per request once loaded.
			}
			return array(
				'tab'   => acf_get_field( 'field_physician_brand_tab' )['conditional_logic'] ?? null,
				'field' => acf_get_field( 'field_physician_brandorg' )['conditional_logic'] ?? null,
			);
		};
		delete_option( \UAMSWP\MCP\Plugin::OPTION );
		$off = $rule();
		$this->assertNotEmpty( $off['tab'], 'hidden by Find-a-Doc by default' );
		$this->assertNotEmpty( $off['field'] );

		update_option( \UAMSWP\MCP\Plugin::OPTION, array_merge( \UAMSWP\MCP\Plugin::default_settings(), array( 'brandorg_editable' => true ) ) );
		$on = $rule();
		$this->assertEmpty( $on['tab'] );
		$this->assertEmpty( $on['field'] );
		delete_option( \UAMSWP\MCP\Plugin::OPTION );
	}

	public function test_validation_sees_the_submitted_values(): void {
		// Some Find-a-Doc validators read $_POST['acf'], as the admin form's validation request has it.
		$seen = null;
		$spy  = static function ( $valid, $value ) use ( &$seen ) {
			$seen = $_POST['acf']['field_physician_last_name'] ?? 'MISSING'; // phpcs:ignore WordPress.Security.NonceVerification
			return $valid;
		};
		add_filter( 'acf/validate_value/key=field_physician_first_name', $spy, 10, 2 );
		( new Acf_Writer() )->write(
			array(
				'post_type' => 'provider',
				'post'      => array( 'post_title' => 'Spy, Test' ),
				'fields'    => array( 'physician_first_name' => 'Test', 'physician_last_name' => 'Spy' ),
				'reject'    => \UAMSWP\MCP\Services\Clinical_Types::rejected_fields( 'provider' ),
				'dry_run'   => true,
			)
		);
		remove_filter( 'acf/validate_value/key=field_physician_first_name', $spy, 10 );
		$this->assertSame( 'Spy', $seen );
		$this->assertArrayNotHasKey( 'acf', $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function test_links_to_deleted_posts_are_dropped_and_mirroring_is_reported(): void {
		// Find-a-Doc grants its post-type capabilities to roles on activation, which the test site skips.
		$admin = wp_get_current_user();
		foreach ( array( 'condition', 'provider' ) as $type ) {
			foreach ( (array) get_post_type_object( $type )->cap as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		$provider = self::factory()->post->create( array( 'post_type' => 'provider', 'post_title' => 'Link, Test', 'post_status' => 'publish' ) );
		$gone     = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'publish' ) );
		$cond     = self::factory()->post->create( array( 'post_type' => 'condition', 'post_title' => 'Test Condition', 'post_status' => 'publish' ) );
		// The link is stored after the delete: Find-a-Doc unlinks a provider as it is deleted, so only
		// a link left over from elsewhere is still stale.
		wp_delete_post( $gone, true );
		update_field( 'condition_physicians', array( $gone ), $cond );

		$r = \UAMSWP\MCP\Abilities\Clinical::link_content( array( 'from' => $cond, 'from_type' => 'condition', 'to' => $provider, 'to_type' => 'provider', 'dry_run' => true ) );
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() . ' ' . wp_json_encode( $r->get_error_data() ) : '' );
		$this->assertSame( array( $gone ), $r['dropped_missing'] );
		$this->assertSame( array( $provider ), $r['now_linked_to'] );
		$this->assertTrue( $r['mirrored'], 'condition_physicians is two-way (ACF Extended)' );
		$this->assertTrue( \UAMSWP\MCP\Services\Clinical_Types::mirrored( array( 'name' => 'physician_locations' ) ) );
		$this->assertFalse( \UAMSWP\MCP\Services\Clinical_Types::mirrored( array( 'name' => 'something_else' ) ) );
	}

	/**
	 * A role like Find-a-Doc's doc_editor: provider capabilities, no edit_posts, and no rights
	 * over other people's providers. Returns the new user, logged in.
	 */
	private function provider_editor(): int {
		wp_get_abilities();
		$caps = array( 'read' => true, 'upload_files' => true );
		foreach ( (array) get_post_type_object( 'provider' )->cap as $meta => $cap ) {
			if ( ! in_array( $meta, array( 'publish_posts', 'read', 'edit_others_posts', 'delete_others_posts' ), true ) ) {
				$caps[ $cap ] = true;
			}
		}
		add_role( 'test_doc_editor', 'Test doc editor', $caps );
		$doc = self::factory()->user->create( array( 'role' => 'test_doc_editor' ) );
		wp_set_current_user( $doc );
		return $doc;
	}

	public function test_allowlisted_provider_editor_gets_provider_tools_only(): void {
		$doc = $this->provider_editor();
		$this->assertFalse( current_user_can( 'edit_posts' ) );
		$this->assertTrue( \UAMSWP\MCP\Plugin::can_edit_any_content() );

		$this->assertFalse( \UAMSWP\MCP\Mcp\Server::transport_permission(), 'not on the allowlist' );
		update_option( \UAMSWP\MCP\Plugin::OPTION, array_merge( \UAMSWP\MCP\Plugin::default_settings(), array( 'allowed_users' => array( $doc ) ) ) );
		$this->assertTrue( \UAMSWP\MCP\Mcp\Server::transport_permission(), 'on the allowlist' );
		$this->assertTrue( wp_get_ability( 'uamswp/create-provider' )->check_permissions( array( 'title' => 'x' ) ) );
		$this->assertTrue( wp_get_ability( 'uamswp/describe-site' )->check_permissions( array() ) );
		$this->assertFalse( wp_get_ability( 'uamswp/create-page' )->check_permissions( array( 'title' => 'x' ) ) );
		$this->assertFalse( wp_get_ability( 'uamswp/list-modules-pages' )->check_permissions( array() ) );

		// link-content: allowed from providers (their own type), not from types they cannot edit.
		// Refusal on a provider someone else owns is its own test, below.
		$link = wp_get_ability( 'uamswp/link-content' );
		$this->assertTrue( $link->check_permissions( array( 'from' => 1, 'from_type' => 'provider', 'to' => 2, 'to_type' => 'condition' ) ) );
		$this->assertFalse( $link->check_permissions( array( 'from' => 1, 'from_type' => 'condition', 'to' => 2, 'to_type' => 'provider' ) ) );
		$own  = self::factory()->post->create( array( 'post_type' => 'provider', 'post_title' => 'Own, Provider', 'post_status' => 'draft', 'post_author' => $doc ) );
		$cond = self::factory()->post->create( array( 'post_type' => 'condition', 'post_title' => 'Link Test Condition', 'post_status' => 'publish' ) );
		$ok   = \UAMSWP\MCP\Abilities\Clinical::link_content( array( 'from' => $own, 'from_type' => 'provider', 'to' => $cond, 'to_type' => 'condition', 'dry_run' => true ) );
		// The bare test draft fails required-field validation, as any edit of it would; what
		// matters here is that the permission check let it through.
		$this->assertNotSame( 'uamswp_forbidden', is_wp_error( $ok ) ? $ok->get_error_code() : '' );

		// Unpublished pages stay out of sight.
		$draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Secret Draft Page', 'post_status' => 'draft' ) );
		$pub   = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Public Page', 'post_status' => 'publish' ) );
		$ids   = wp_list_pluck( \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => '' ) )['results'], 'post_id' );
		$this->assertContains( $pub, $ids );
		$this->assertNotContains( $draft, $ids );
		$this->assertSame( array(), \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => '', 'status' => 'draft' ) )['results'] );
		$this->assertNull( \UAMSWP\MCP\Abilities\Discovery::resolve_reference( array( 'reference' => 'Secret Draft Page', 'post_type' => 'page' ) )['resolved'] );
		$this->assertWPError( \UAMSWP\MCP\Abilities\Discovery::get_content( array( 'post_id' => $draft ) ) );

		delete_option( \UAMSWP\MCP\Plugin::OPTION );
		remove_role( 'test_doc_editor' );
	}

	/**
	 * link-content defers to WordPress's edit_post check on the source provider, so whether a
	 * provider editor is refused on someone else's provider is Find-a-Doc's decision. Releases
	 * without the author rule and editor groups (2.2.13 and the 2.3.0 build) let
	 * any holder of the provider capabilities edit every provider; there is nothing to refuse there.
	 */
	public function test_provider_editor_cannot_link_from_someone_elses_provider(): void {
		$doc = $this->provider_editor();
		try {
			$other = self::factory()->post->create( array( 'post_type' => 'provider', 'post_title' => 'Other, Provider', 'post_status' => 'draft', 'post_author' => 1 ) );
			if ( user_can( $doc, 'edit_post', $other ) ) {
				$this->markTestSkipped( 'This Find-a-Doc does not enforce provider ownership: a provider editor may edit a provider someone else owns, in wp-admin too, so link-content has nothing to refuse.' );
			}
			$cond = self::factory()->post->create( array( 'post_type' => 'condition', 'post_title' => 'Link Test Condition', 'post_status' => 'publish' ) );
			$no   = \UAMSWP\MCP\Abilities\Clinical::link_content( array( 'from' => $other, 'from_type' => 'provider', 'to' => $cond, 'to_type' => 'condition', 'dry_run' => true ) );
			$this->assertWPError( $no );
			$this->assertSame( 'uamswp_forbidden', $no->get_error_code() );
		} finally {
			remove_role( 'test_doc_editor' );
		}
	}

	public function test_pending_uses_the_sites_review_status(): void {
		global $wp_post_statuses;
		$id    = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'draft' ) );
		$saved = $wp_post_statuses['pending'] ?? null;
		register_post_status( 'pending-review', array( 'label' => 'Pending Review' ) );
		unset( $wp_post_statuses['pending'] ); // What Edit Flow does on uamshealth.com.
		try {
			$r = \UAMSWP\MCP\Abilities\Content::set_status( array( 'post_id' => $id, 'status' => 'pending' ) );
		} finally {
			if ( $saved ) {
				$wp_post_statuses['pending'] = $saved;
			}
			unset( $wp_post_statuses['pending-review'] );
		}
		$this->assertSame( 'pending-review', $r['status'] );
		$r2 = \UAMSWP\MCP\Abilities\Content::set_status( array( 'post_id' => $id, 'status' => 'pending' ) );
		$this->assertSame( 'pending', $r2['status'], 'core pending where it is registered' );
	}
}
