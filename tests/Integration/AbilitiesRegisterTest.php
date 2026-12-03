<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Abilities\Registry;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;
use WP_REST_Request;

final class AbilitiesRegisterTest extends IntegrationTestCase {

	public function test_discovery_and_content_abilities_register(): void {
		wp_get_abilities();
		$names = Registry::registered_names();
		foreach ( array( 'uamswp/describe-site', 'uamswp/get-schema', 'uamswp/create-page', 'uamswp/set-status', 'uamswp/media-from-url' ) as $n ) {
			$this->assertContains( $n, $names );
			$this->assertNotNull( wp_get_ability( $n ) );
		}
	}

	public function test_writes_default_to_draft_and_respect_permissions(): void {
		wp_get_abilities();
		$input = array( 'title' => 'MCP test page', 'sections' => array( array( 'type' => 'prose', 'markdown' => 'Hello.' ) ) );
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' ); // UAMS 2020 theme; see BlockCompilerTest.
		}

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$r = wp_get_ability( 'uamswp/create-page' )->execute( $input );
		$this->assertIsArray( $r );
		$this->assertSame( 'draft', $r['status'] );

		// No allowlist: administrators only, even for users the tool's own capability check would pass.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertFalse( wp_get_ability( 'uamswp/create-page' )->check_permissions( $input ) );

		// On the allowlist, the editor gets in and an administrator who is not listed does not.
		update_option( \UAMSWP\MCP\Plugin::OPTION, array_merge( \UAMSWP\MCP\Plugin::default_settings(), array( 'allowed_users' => array( $editor ) ) ) );
		$this->assertTrue( wp_get_ability( 'uamswp/create-page' )->check_permissions( $input ) );
		wp_set_current_user( $admin );
		$this->assertFalse( wp_get_ability( 'uamswp/create-page' )->check_permissions( $input ) );

		// A listed subscriber still lacks edit_posts.
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_option( \UAMSWP\MCP\Plugin::OPTION, array_merge( \UAMSWP\MCP\Plugin::default_settings(), array( 'allowed_users' => array( $sub ) ) ) );
		wp_set_current_user( $sub );
		$this->assertFalse( wp_get_ability( 'uamswp/create-page' )->check_permissions( $input ) );
		delete_option( \UAMSWP\MCP\Plugin::OPTION );
	}

	public function test_abilities_are_not_on_the_core_rest_api(): void {
		wp_get_abilities();
		$this->assertFalse( (bool) wp_get_ability( 'uamswp/describe-site' )->get_meta_item( 'show_in_rest' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/uamswp/describe-site/run' ) );
		$this->assertSame( 404, $res->get_status() );
	}

	public function test_search_lists_recent_items_for_a_blank_query_and_finds_titles(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$old = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Zebra Clinic Hours', 'post_status' => 'publish', 'post_modified' => '2020-01-01 00:00:00' ) );
		$new = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Stroke Program', 'post_status' => 'draft' ) );
		self::factory()->post->create( array( 'post_type' => 'post', 'post_title' => 'Stroke news', 'post_status' => 'publish' ) );

		$blank = \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => '' ) );
		$ids   = wp_list_pluck( $blank['results'], 'post_id' );
		$this->assertContains( $old, $ids );
		$this->assertContains( $new, $ids );

		$hit = \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => 'Stroke' ) );
		$this->assertSame( array( $new ), wp_list_pluck( $hit['results'], 'post_id' ), 'only the page, not the post with the same word' );
	}

	public function test_search_is_not_taken_over_by_site_search_plugins(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Audiology Clinic', 'post_status' => 'publish' ) );
		// Stand-ins for Relevanssi (posts_pre_query, honors relevanssi_search_ok) and Ajax Search Pro
		// (posts_results): both replace any search with results of their own, here none.
		$relevanssi = static function ( $posts, $q ) {
			return ( array_key_exists( 's', $q->query ) && apply_filters( 'relevanssi_search_ok', true, $q ) ) ? array() : $posts;
		};
		$asp        = static function ( $posts, $q ) {
			return array_key_exists( 's', $q->query ) ? array() : $posts;
		};
		add_filter( 'posts_pre_query', $relevanssi, 99, 2 );
		add_filter( 'posts_results', $asp, 999, 2 );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'page', 's' => 'Audiology', 'suppress_filters' => false ) ), 'the stand-ins do take over an ordinary search' );

		$hit = \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => 'Audiology' ) );
		$this->assertSame( array( $page ), wp_list_pluck( $hit['results'], 'post_id' ) );
		$blank = \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => '' ) );
		$this->assertContains( $page, wp_list_pluck( $blank['results'], 'post_id' ) );
		$this->assertSame( $page, ( new \UAMSWP\MCP\Services\Reference_Resolver() )->post( array( 'page' ), 'Audiology' ) );
		remove_filter( 'posts_pre_query', $relevanssi, 99 );
		remove_filter( 'posts_results', $asp, 999 );
	}

	public function test_mcp_errors_carry_their_details(): void {
		$err = new WP_Error( 'uamswp_validation', 'Validation failed.', array( 'errors' => array( array( 'field' => 'sections[0]', 'message' => 'Block acf/hero is not allowed.' ) ), 'status' => 400 ) );
		$out = \UAMSWP\MCP\Mcp\Server::error_details( $err, array(), 'uamswp-create-page' );
		$this->assertStringContainsString( 'Block acf/hero is not allowed.', $out->get_error_message() );
		$this->assertStringNotContainsString( '"status"', $out->get_error_message() );
		$this->assertSame( $err, \UAMSWP\MCP\Mcp\Server::error_details( $err, array(), 'other-plugin-tool' ), 'other tools untouched' );
		$plain = new WP_Error( 'x', 'No post 5.' );
		$this->assertSame( 'No post 5.', \UAMSWP\MCP\Mcp\Server::error_details( $plain, array(), 'uamswp-get-content' )->get_error_message() );
	}

	public function test_rate_limited_calls_are_logged(): void {
		wp_get_abilities();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		update_option( \UAMSWP\MCP\Plugin::OPTION, array_merge( \UAMSWP\MCP\Plugin::default_settings(), array( 'rate_limit_writes' => 1 ) ) );
		$in = array( 'title' => 'rate', 'dry_run' => true );
		self::same_minute();
		wp_get_ability( 'uamswp/create-page' )->execute( $in );
		$second = wp_get_ability( 'uamswp/create-page' )->execute( $in );
		$this->assertWPError( $second );
		$rows = array_filter( \UAMSWP\MCP\Services\Audit_Log::recent( 10, $admin ), static function ( $r ) { return 'uamswp/create-page' === $r['ability']; } );
		$this->assertCount( 2, $rows, 'the refused call has its own row' );
		delete_option( \UAMSWP\MCP\Plugin::OPTION );
	}

	public function test_search_and_lookup_cover_the_sites_own_statuses(): void {
		// uamshealth.com registers Edit Flow statuses such as inactive (2,112 providers).
		register_post_status( 'inactive', array( 'label' => 'Inactive', 'internal' => false ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Zanzibar Clinic', 'post_status' => 'inactive' ) );
		$this->assertContains( 'inactive', \UAMSWP\MCP\Services\Plain_Search::content_statuses() );
		$this->assertNotContains( 'trash', \UAMSWP\MCP\Services\Plain_Search::content_statuses() );
		$hit = \UAMSWP\MCP\Abilities\Discovery::search_content( array( 'post_type' => 'page', 'query' => 'Zanzibar' ) );
		$this->assertSame( array( $id ), wp_list_pluck( $hit['results'], 'post_id' ) );
		$this->assertSame( $id, ( new \UAMSWP\MCP\Services\Reference_Resolver() )->post( array( 'page' ), 'Zanzibar' ) );
		unset( $GLOBALS['wp_post_statuses']['inactive'] );
	}

	public function test_refused_calls_are_logged_once(): void {
		wp_get_abilities();
		$sub   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$rows  = static function ( int $user ): array {
			return array_values( array_filter( \UAMSWP\MCP\Services\Audit_Log::recent( 50, $user ), static function ( $r ) { return 'uamswp/create-page' === $r['ability']; } ) );
		};

		// Denied: logged from the permission check, once even when checked twice (MCP Adapter, then execute).
		wp_set_current_user( $sub );
		$this->assertFalse( wp_get_ability( 'uamswp/create-page' )->check_permissions( array( 'title' => 'x' ) ) );
		$this->assertWPError( wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'x' ) ) );
		$denied = $rows( $sub );
		$this->assertCount( 1, $denied );
		$this->assertSame( 'error', $denied[0]['outcome'] );
		$this->assertSame( 'Your account cannot edit pages, posts or providers on this site, so it cannot use these tools.', $denied[0]['message'] );

		// Invalid input: WordPress refuses before the plugin runs; the MCP result filter logs it.
		wp_set_current_user( $admin );
		$bad = wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'x', 'bogus' => 1 ) );
		$this->assertWPError( $bad );
		\UAMSWP\MCP\Mcp\Server::error_details( $bad, array( 'title' => 'x', 'bogus' => 1 ), 'uamswp-create-page' );
		$this->assertCount( 1, $rows( $admin ) );
	}

	/**
	 * WordPress 7.1's wp_ability_invoked path: Audit_Log::on_invoked() writes an 'attempt' row
	 * before anything else runs, and record() (or refused(), through record()) finishes that same
	 * row. A priority 11 listener reads the table straight after on_invoked() (priority 10).
	 */
	public function test_invoked_attempts_end_as_one_finished_row(): void {
		$version = get_bloginfo( 'version' );
		if ( version_compare( $version, '7.1-alpha', '<' ) ) {
			$this->markTestSkipped( "WordPress {$version} has no wp_ability_invoked action (added in 7.1), so Audit_Log::on_invoked() never runs; refused calls are logged by Audit_Log::refused() alone, which test_refused_calls_are_logged_once covers." );
		}

		wp_get_abilities();
		$rows     = static function ( int $user ): array {
			return array_values( array_filter( \UAMSWP\MCP\Services\Audit_Log::recent( 50, $user ), static function ( $r ) { return 'uamswp/create-page' === $r['ability']; } ) );
		};
		$seen     = array();
		$listener = static function ( $ability ) use ( &$seen, $rows ) {
			if ( 'uamswp/create-page' === $ability ) {
				$seen[] = $rows( get_current_user_id() );
			}
		};
		add_action( 'wp_ability_invoked', $listener, 11 );
		$fired = did_action( 'wp_ability_invoked' );

		// A call that runs: the attempt row becomes the finished row, not a second one.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->assertIsArray( wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'invoked', 'dry_run' => true ) ) );
		$this->assertSame( $fired + 1, did_action( 'wp_ability_invoked' ), 'wp_ability_invoked fired for the call' );
		$this->assertCount( 1, $seen[0], 'on_invoked() wrote one row before the call ran' );
		$this->assertSame( 'attempt', $seen[0][0]['outcome'] );
		$done = $rows( $admin );
		$this->assertCount( 1, $done, 'record() finished the attempt row instead of adding one' );
		$this->assertSame( $seen[0][0]['id'], $done[0]['id'] );
		$this->assertSame( 'dry_run', $done[0]['outcome'] );

		// A refused call: attempt row, finished by refused() as an error, and logged once when retried.
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $sub );
		$this->assertWPError( wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'x' ) ) );
		$this->assertCount( 1, $seen[1], 'on_invoked() wrote one row before the permission check' );
		$this->assertSame( 'attempt', $seen[1][0]['outcome'] );
		$this->assertWPError( wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'x' ) ) );
		$this->assertSame( $fired + 3, did_action( 'wp_ability_invoked' ), 'wp_ability_invoked fired for each call' );
		$denied = $rows( $sub );
		$this->assertCount( 1, $denied, 'a refused call is logged once' );
		$this->assertSame( $seen[1][0]['id'], $denied[0]['id'] );
		$this->assertSame( 'error', $denied[0]['outcome'] );
		$this->assertSame( 'Your account cannot edit pages, posts or providers on this site, so it cannot use these tools.', $denied[0]['message'] );
		remove_action( 'wp_ability_invoked', $listener, 11 );
	}

	public function test_ai_touched_rows_are_marked_in_admin_lists(): void {
		require_once UAMSWP_MCP_DIR . 'admin/class-settings.php';
		set_current_screen( 'edit-page' );
		$touched = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$plain   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $touched, \UAMSWP\MCP\Services\Audit_Log::META, wp_json_encode( array( 'user' => 1, 'ability' => 'uamswp/create-page', 'time' => time() ) ) );
		$this->assertContains( 'uamswp-mcp-ai', \UAMSWP\MCP\Admin\Settings::origin_row_class( array( 'type-page' ), array(), $touched ) );
		$this->assertNotContains( 'uamswp-mcp-ai', \UAMSWP\MCP\Admin\Settings::origin_row_class( array( 'type-page' ), array(), $plain ) );
		set_current_screen( 'front' );
	}

	public function test_live_edits_wait_for_review_and_every_change_can_be_undone(): void {
		wp_get_abilities();
		\UAMSWP\MCP\Services\Review_Queue::install();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' );
		}
		$live = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Live page', 'post_status' => 'publish', 'post_content' => 'Original.' ) );
		update_post_meta( $live, 'note', 'kept' );
		$before = \UAMSWP\MCP\Services\Change_Journal::fingerprint( $live );

		// A live edit is held, not applied.
		$held = wp_get_ability( 'uamswp/update-page' )->execute( array( 'post_id' => $live, 'title' => 'Changed title' ) );
		$this->assertTrue( $held['held_for_review'] );
		$this->assertSame( 'Live page', get_the_title( $live ) );
		$this->assertSame( $before, \UAMSWP\MCP\Services\Change_Journal::fingerprint( $live ) );

		// Reject leaves it alone; approve applies it; undo restores it exactly.
		$this->assertTrue( \UAMSWP\MCP\Services\Review_Queue::reject( $held['change_id'] ) );
		$this->assertSame( 'Live page', get_the_title( $live ) );
		$held2 = wp_get_ability( 'uamswp/update-page' )->execute( array( 'post_id' => $live, 'title' => 'Changed title' ) );
		$this->assertIsArray( \UAMSWP\MCP\Services\Review_Queue::approve( $held2['change_id'] ) );
		clean_post_cache( $live );
		$this->assertSame( 'Changed title', get_the_title( $live ) );
		$this->assertIsArray( \UAMSWP\MCP\Services\Review_Queue::undo( $held2['change_id'] ) );
		clean_post_cache( $live );
		$this->assertSame( 'Live page', get_the_title( $live ) );
		$this->assertSame( $before, \UAMSWP\MCP\Services\Change_Journal::fingerprint( $live ) );

		// Publishing a draft is held too.
		$draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$pub   = wp_get_ability( 'uamswp/set-status' )->execute( array( 'post_id' => $draft, 'status' => 'publish', 'confirm' => true ) );
		$this->assertTrue( $pub['held_for_review'] );
		$this->assertSame( 'draft', get_post_status( $draft ) );

		// Drafts change at once and can be undone; undoing a creation trashes the new post.
		$new = wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'New draft', 'sections' => array( array( 'type' => 'prose', 'markdown' => 'One.' ) ) ) );
		$this->assertArrayHasKey( 'change_id', $new );
		$edit = wp_get_ability( 'uamswp/update-page' )->execute( array( 'post_id' => $new['post_id'], 'title' => 'New draft edited' ) );
		$this->assertArrayNotHasKey( 'held_for_review', $edit );
		$this->assertIsArray( \UAMSWP\MCP\Services\Review_Queue::undo( $edit['change_id'] ) );
		clean_post_cache( $new['post_id'] );
		$this->assertSame( 'New draft', get_the_title( $new['post_id'] ) );
		$this->assertIsArray( \UAMSWP\MCP\Services\Review_Queue::undo( $new['change_id'] ) );
		$this->assertSame( 'trash', get_post_status( $new['post_id'] ) );

		// A later edit by someone else stops a plain undo.
		$edit2 = wp_get_ability( 'uamswp/update-page' )->execute( array( 'post_id' => $draft, 'title' => 'AI title' ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_excerpt' => 'Human edit later' ), array( 'ID' => $draft ) );
		clean_post_cache( $draft );
		$this->assertWPError( \UAMSWP\MCP\Services\Review_Queue::undo( $edit2['change_id'] ) );
		$this->assertIsArray( \UAMSWP\MCP\Services\Review_Queue::undo( $edit2['change_id'], true ) );
	}

	public function test_people_groups_come_from_the_registered_taxonomies(): void {
		if ( ! post_type_exists( 'uamspeople' ) ) {
			$this->markTestSkipped( 'UAMSWP People Showcase is not installed in the test site.' );
		}
		$tax = \UAMSWP\MCP\Abilities\People::taxonomies();
		$this->assertArrayHasKey( 'uamspeople-categories', $tax );
		$this->assertNotSame( '', $tax['uamspeople-categories']['label'] );
		$this->assertTrue( \UAMSWP\MCP\Plugin::instance()->integration( 'people' ) );
	}

	public function test_publish_requires_confirm(): void {
		wp_get_abilities();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$r  = wp_get_ability( 'uamswp/set-status' )->execute( array( 'post_id' => $id, 'status' => 'publish' ) );
		$this->assertWPError( $r );
		// Confirmed, it still waits for an administrator (publishing makes it live); approval publishes it.
		\UAMSWP\MCP\Services\Review_Queue::install();
		$r = wp_get_ability( 'uamswp/set-status' )->execute( array( 'post_id' => $id, 'status' => 'publish', 'confirm' => true ) );
		$this->assertTrue( $r['held_for_review'] );
		$r = \UAMSWP\MCP\Services\Review_Queue::approve( $r['change_id'] );
		$this->assertSame( 'publish', $r['status'] );
	}
}
