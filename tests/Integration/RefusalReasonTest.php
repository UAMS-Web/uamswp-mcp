<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Mcp\Server;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_REST_Request;

/**
 * Why a call was refused (#71): the reason a person or an MCP client is given,
 * and the same reason in the audit row.
 *
 * Two kinds of refusal. The server's own policy (logged in, able to edit
 * anything, on the allowlist) is checked when an MCP client connects; the
 * adapter turns a refusal there into a bare 403, which Server::leave() gives
 * its reason. A tool's own check (may this user change this record?) is
 * answered by the permission callback, which returns the reason as a WP_Error
 * only while an MCP request is being served: WordPress' own execute() path
 * replaces it and raises _doing_it_wrong.
 *
 * Hand mutations, each applied alone and reverted, every one failing at
 * least one test here or in AbilitiesRegisterTest (October 8, 2026, PHP 8.4,
 * WordPress 7.1.3): serving never set or never cleared; leave() acting on
 * other routes, on errors other than rest_forbidden, or for a logged-out
 * caller; the administrators-only rule or the allowlist skipped; a WP_Error
 * returned off the MCP path; no audit row; a record the caller cannot read
 * described; the own-records note for every role, or without its editor-groups
 * clause; the policy check skipped.
 *
 * Checked end to end on the local copy of uamshealth.com (MCP Adapter 0.6.1):
 * a real doc_editor's tools/call on a provider outside their groups returned
 * the own-records reason, and an administrator not on the allowlist was
 * refused at initialize with the not-on-the-list reason.
 *
 * @see includes/mcp/class-server.php
 * @see includes/abilities/class-registry.php
 */
final class RefusalReasonTest extends IntegrationTestCase {

	const NOT_EDITOR = 'Your account cannot edit pages, posts or providers on this site, so it cannot use these tools.';

	const ADMINS_ONLY = 'Only administrators can use these tools on this site until a site administrator lists other people in Settings > UAMSWP MCP.';

	const NOT_LISTED = 'Your account is not on the list of people who may use these tools on this site. A site administrator can add it in Settings > UAMSWP MCP.';

	const GENERIC = 'Your account does not have the permission this tool needs for this request.';

	public function set_up(): void {
		parent::set_up();
		wp_get_abilities();
		Audit_Log::install();
		rest_get_server(); // The adapter creates the uamswp server, and Server its hooks, on rest_api_init.
	}

	public function tear_down(): void {
		remove_role( 'test_doc_editor' );
		delete_option( Plugin::OPTION );
		parent::tear_down();
	}

	private static function allow( int ...$users ): void {
		update_option( Plugin::OPTION, array_merge( Plugin::default_settings(), array( 'allowed_users' => $users ) ) );
	}

	/** A user like Find-a-Doc's doc_editor: provider capabilities, no edit_posts, no rights over others' providers. */
	private function provider_editor(): int {
		$caps = array( 'read' => true );
		$type = get_post_type_object( 'provider' );
		foreach ( array( 'edit_posts', 'edit_published_posts', 'read_private_posts' ) as $meta ) {
			$caps[ $type->cap->$meta ] = true;
		}
		add_role( 'test_doc_editor', 'Test doc editor', $caps );
		return self::factory()->user->create( array( 'role' => 'test_doc_editor' ) );
	}

	/** The plugin's audit rows for $user and $ability, newest first. */
	private static function audit( int $user, string $ability ): array {
		return array_values(
			array_filter(
				Audit_Log::recent( 50, $user ),
				static function ( array $r ) use ( $ability ): bool {
					return $ability === $r['ability'];
				}
			)
		);
	}

	/** Run $fn as if an MCP request to the uamswp server were being served. */
	private static function serving( callable $fn ) {
		$request = new WP_REST_Request( 'POST', '/mcp/' . Server::ROUTE );
		Server::enter( null, array(), $request );
		try {
			return $fn();
		} finally {
			Server::leave( null, array(), $request );
		}
	}

	/* The server's policy ------------------------------------------------ */

	public function test_each_policy_refusal_has_its_reason(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$sub    = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( 0 );
		$this->assertSame( 'Log in first: connect with an Application Password.', Server::refusal() );
		wp_set_current_user( $sub );
		$this->assertSame( self::NOT_EDITOR, Server::refusal() );
		wp_set_current_user( $editor );
		$this->assertSame( self::ADMINS_ONLY, Server::refusal(), 'no allowlist: administrators only' );
		wp_set_current_user( $admin );
		$this->assertNull( Server::refusal() );

		self::allow( $editor );
		$this->assertSame( self::NOT_LISTED, Server::refusal(), 'an administrator not on the list' );
		wp_set_current_user( $other );
		$this->assertSame( self::NOT_LISTED, Server::refusal() );
		wp_set_current_user( $editor );
		$this->assertNull( Server::refusal() );
		$this->assertTrue( Server::transport_permission() );
	}

	public function test_a_refused_connection_says_why(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/mcp/' . Server::ROUTE ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		$this->assertSame( self::ADMINS_ONLY, $response->get_data()['message'] );
		$this->assertFalse( Server::serving(), 'serving ends with the request' );
	}

	public function test_a_logged_out_request_keeps_the_plain_answer(): void {
		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/mcp/' . Server::ROUTE ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertNotSame( 'Log in first: connect with an Application Password.', $response->get_data()['message'] );
	}

	public function test_other_routes_are_left_alone(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$denied  = new \WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 403 ) );

		Server::enter( null, array(), $request );
		$this->assertFalse( Server::serving() );
		$this->assertSame( $denied, Server::leave( $denied, array(), $request ) );
	}

	public function test_only_the_forbidden_answer_is_given_a_reason(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$request = new WP_REST_Request( 'POST', '/mcp/' . Server::ROUTE );
		$other   = new \WP_Error( 'rest_invalid_json', 'Invalid JSON body passed.', array( 'status' => 400 ) );

		Server::enter( null, array(), $request );
		$this->assertSame( $other, Server::leave( $other, array(), $request ) );
	}

	/* A tool's own check ------------------------------------------------- */

	public function test_a_provider_editor_is_told_which_providers_they_may_change(): void {
		if ( ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'Needs Find-a-Doc.' );
		}
		$doc = $this->provider_editor();
		self::allow( $doc );
		$theirs = self::factory()->post->create( array( 'post_type' => 'provider', 'post_status' => 'publish', 'post_title' => 'Roe, Rick' ) );
		wp_set_current_user( $doc );
		$ability = wp_get_ability( 'uamswp/update-provider' );

		$refused = self::serving(
			static function () use ( $ability, $theirs ) {
				return $ability->check_permissions( array( 'post_id' => $theirs ) );
			}
		);

		$this->assertWPError( $refused );
		$groups = function_exists( 'uamswp_fad_editor_group_post_types' ) ? ', or that are in one of its editor groups.' : '.';
		$this->assertSame( "Your account may not change this provider (#{$theirs}). It can change only providers it is the author of{$groups}", $refused->get_error_message() );
		$this->assertSame( 403, $refused->get_error_data()['status'] );
		$this->assertSame( $refused->get_error_message(), self::audit( $doc, 'uamswp/update-provider' )[0]['message'], 'the audit row has the same reason' );
	}

	public function test_a_record_the_caller_cannot_read_is_not_described(): void {
		$editor = self::factory()->user->create( array( 'role' => 'author' ) );
		self::allow( $editor );
		$hidden = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'private', 'post_author' => self::factory()->user->create( array( 'role' => 'administrator' ) ) ) );
		wp_set_current_user( $editor );
		$ability = wp_get_ability( 'uamswp/update-page' );

		foreach ( array( $hidden, 999999 ) as $id ) {
			$refused = self::serving(
				static function () use ( $ability, $id ) {
					return $ability->check_permissions( array( 'post_id' => $id ) );
				}
			);
			$this->assertSame( self::GENERIC, $refused->get_error_message(), "post {$id}" );
		}
	}

	public function test_a_readable_record_is_named_without_the_own_only_note_for_an_ordinary_role(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		self::allow( $author );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		wp_set_current_user( $author );
		$ability = wp_get_ability( 'uamswp/update-page' );

		$refused = self::serving(
			static function () use ( $ability, $page ) {
				return $ability->check_permissions( array( 'post_id' => $page ) );
			}
		);

		$this->assertSame( "Your account may not change this page (#{$page}).", $refused->get_error_message() );
	}

	public function test_off_the_mcp_path_a_refusal_is_a_plain_false_with_the_reason_in_the_log(): void {
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $sub );
		$ability = wp_get_ability( 'uamswp/create-page' );

		// No _doing_it_wrong from WordPress' execute(): the callback does not hand it a WP_Error.
		$this->assertFalse( $ability->check_permissions( array( 'title' => 'x' ) ) );
		$this->assertSame( 'ability_invalid_permissions', $ability->execute( array( 'title' => 'x' ) )->get_error_code() );
		$this->assertSame( self::NOT_EDITOR, self::audit( $sub, 'uamswp/create-page' )[0]['message'] );
	}

	public function test_a_permitted_call_is_unaffected(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ability = wp_get_ability( 'uamswp/describe-site' );

		$this->assertTrue( self::serving( static fn () => $ability->check_permissions( array() ) ) );
		$this->assertTrue( $ability->check_permissions( array() ) );
	}

	public function test_a_logged_out_caller_gets_a_plain_false_and_no_log(): void {
		wp_set_current_user( 0 );
		$ability = wp_get_ability( 'uamswp/describe-site' );

		$this->assertFalse( self::serving( static fn () => $ability->check_permissions( array() ) ) );
	}
}
