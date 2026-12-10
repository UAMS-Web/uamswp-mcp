<?php

namespace UamswpMcp\Tests\Integration;

use ReflectionProperty;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Mcp\Server;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;
use WP_REST_Request;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Transport\HttpTransport;

/**
 * What the MCP server class hands the adapter, adds to a tool error, and does
 * around a request to its route (#116).
 *
 * @see includes/mcp/class-server.php
 */
final class ServerTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_get_abilities();
		Audit_Log::install();
	}

	public function tear_down(): void {
		Server::leave( null, array(), self::request( '/mcp/' . Server::ROUTE ) );
		delete_option( Plugin::OPTION );
		parent::tear_down();
	}

	private static function request( string $route ): WP_REST_Request {
		return new WP_REST_Request( 'POST', $route );
	}

	/** Stands in for the adapter and keeps what create_server() was given. */
	private static function adapter(): object {
		return new class() {
			/** @var array<int,array<int,mixed>> */
			public array $calls = array();

			public function create_server( ...$args ): void {
				$this->calls[] = $args;
			}
		};
	}

	public function test_the_server_is_created_with_exactly_these_settings(): void {
		$adapter = self::adapter();
		Server::register( $adapter );

		$instructions = 'Create and update UAMS WordPress content: pages, posts, knowledge base articles, and uamshealth.com clinical content. New content is always a draft. ' . Review_Queue::HOLD_RULE . ' Tell the user when that happens. To find out later what happened to a change, call uamswp-get-change with its change number; do not assume it is still waiting. An administrator can undo an applied change, except a provider or location change made before ACF Custom Database Tables was turned off.';
		$this->assertNotSame( array(), Registry::registered_names() );
		$this->assertSame(
			array(
				array(
					'uamswp',
					'mcp',
					'uamswp',
					'UAMS Web Services',
					$instructions,
					UAMSWP_MCP_VERSION,
					array( HttpTransport::class ),
					ErrorLogMcpErrorHandler::class,
					null,
					Registry::registered_names(),
					array(),
					array(),
					array( Server::class, 'transport_permission' ),
				),
			),
			$adapter->calls
		);
	}

	public function test_registering_adds_the_error_details_filter_with_all_three_arguments(): void {
		remove_all_filters( 'mcp_adapter_tool_call_result' );
		Server::register( self::adapter() );

		$this->assertSame( 10, has_filter( 'mcp_adapter_tool_call_result', array( Server::class, 'error_details' ) ) );
		$callbacks = $GLOBALS['wp_filter']['mcp_adapter_tool_call_result']->callbacks[10];
		$this->assertSame( array( 3 ), array_values( array_column( $callbacks, 'accepted_args' ) ) );
	}

	public function test_registering_loads_the_abilities_when_nothing_has_yet(): void {
		$instance = new ReflectionProperty( \WP_Abilities_Registry::class, 'instance' );
		$instance->setAccessible( true );
		$loaded = $instance->getValue();
		$instance->setValue( null, null );
		$before = did_action( 'wp_abilities_api_init' );
		try {
			Server::register( self::adapter() );
			$this->assertSame( $before + 1, did_action( 'wp_abilities_api_init' ) );
		} finally {
			$instance->setValue( null, $loaded );
		}
	}

	public function test_error_details_appends_the_data_to_the_message(): void {
		$data = array(
			'errors' => array( array( 'field' => 'a/b', 'message' => 'Café is wrong.' ) ),
			'status' => 400,
		);
		$out  = Server::error_details( new WP_Error( 'uamswp_validation', 'Validation failed.', $data ), array(), 'uamswp-create-page' );

		$this->assertSame( 'Validation failed. Details: {"errors":[{"field":"a/b","message":"Café is wrong."}]}', $out->get_error_message() );
		$this->assertSame( 'uamswp_validation', $out->get_error_code() );
		$this->assertSame( $data, $out->get_error_data() );
	}

	public function test_error_details_leaves_other_names_alone(): void {
		$error = new WP_Error( 'x', 'No.', array( 'field' => 'a' ) );

		$this->assertSame( $error, Server::error_details( $error ) );
		$this->assertSame( $error, Server::error_details( $error, array(), null ), 'no tool name' );
		$this->assertSame( $error, Server::error_details( $error, array(), 'uamswp_create-page' ), 'the namespace ends at its hyphen' );
	}

	public function test_error_details_logs_the_refused_call_with_its_input(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$name = new class() {
			public function __toString(): string {
				return 'uamswp-server-probe';
			}
		};

		Server::error_details( new WP_Error( 'x', 'No.' ), array( 'title' => 'x' ), $name );

		$rows = Audit_Log::recent( 5, $user );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'uamswp/server-probe', $rows[0]['ability'] );
		$this->assertSame( 'title', $rows[0]['fields'] );
	}

	public function test_an_allowlist_saved_as_text_still_admits_its_users(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( Plugin::OPTION, array( 'allowed_users' => array( (string) $admin ) ) );
		$this->assertSame( array( (string) $admin ), get_option( Plugin::OPTION )['allowed_users'] );
		wp_set_current_user( $admin );

		$this->assertNull( Server::refusal() );
	}

	public function test_only_requests_to_this_route_are_served(): void {
		$response = array( 'any' => 'response' );

		$this->assertSame( $response, Server::enter( $response, array(), 'not a request' ) );
		$this->assertFalse( Server::serving() );
		Server::enter( $response, array(), self::request( '/mcp/other' ) );
		$this->assertFalse( Server::serving() );
		Server::enter( $response, array(), self::request( '/mcp/' . Server::ROUTE . '/sub' ) );
		$this->assertTrue( Server::serving() );
	}

	public function test_leaving_changes_only_a_refused_users_rest_forbidden(): void {
		$route = self::request( '/mcp/' . Server::ROUTE );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$forbidden = new WP_Error( 'rest_forbidden', 'Sorry.', array( 'status' => 403 ) );
		$this->assertSame( $forbidden, Server::leave( $forbidden, array(), $route ), 'a user who may connect keeps the response' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$ok = array( 'ok' => true );
		$this->assertSame( $ok, Server::leave( $ok, array(), $route ), 'a response that is no error stays' );
		$other = new WP_Error( 'rest_no_route', 'Missing.' );
		$this->assertSame( $other, Server::leave( $other, array(), $route ), 'another error stays' );
		$out = Server::leave( $forbidden, array(), $route );
		$this->assertSame( Server::refusal(), $out->get_error_message() );
		$this->assertSame( array( 'status' => 403 ), $out->get_error_data() );
	}
}
