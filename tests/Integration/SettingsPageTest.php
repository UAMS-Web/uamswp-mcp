<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Admin\Settings;
use UAMSWP\MCP\Plugin;
use UamswpMcp\Tests\Support\IntegrationTestCase;

require_once dirname( __DIR__, 2 ) . '/admin/class-settings.php';

/**
 * Settings > UAMSWP MCP against real users and roles (#68): who the page
 * lists, and what a save keeps. SettingsTest (Unit) covers each branch with
 * stand-ins; this file checks that WordPress' own user query finds a role that
 * can edit providers but not posts, as Find-a-Doc's doc_editor can.
 *
 * @see admin/class-settings.php
 */
final class SettingsPageTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! post_type_exists( 'provider' ) ) {
			$this->markTestSkipped( 'Needs Find-a-Doc.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::register();
	}

	public function tear_down(): void {
		remove_role( 'test_doc_editor' );
		delete_option( Plugin::OPTION );
		parent::tear_down();
	}

	/** A user whose only role has provider capabilities and no edit_posts, like doc_editor. */
	private function provider_editor(): int {
		$caps = array( 'read' => true, 'upload_files' => true );
		foreach ( array( 'edit_posts', 'edit_published_posts' ) as $meta ) {
			$caps[ get_post_type_object( 'provider' )->cap->$meta ] = true;
		}
		add_role( 'test_doc_editor', 'Test doc editor', $caps );
		$id = self::factory()->user->create( array( 'role' => 'test_doc_editor', 'display_name' => 'Dee Doc' ) );
		$this->assertFalse( user_can( $id, 'edit_posts' ), 'the role cannot edit posts' );
		return $id;
	}

	private static function page(): string {
		ob_start();
		Settings::render();
		return (string) ob_get_clean();
	}

	public function test_the_page_lists_provider_editors_and_post_editors_but_not_subscribers(): void {
		$doc    = $this->provider_editor();
		$editor = self::factory()->user->create( array( 'role' => 'editor', 'display_name' => 'Ed Itor' ) );
		$sub    = self::factory()->user->create( array( 'role' => 'subscriber', 'display_name' => 'Sue Scriber' ) );

		$html = self::page();

		$this->assertStringContainsString( '[allowed_users][]" value="' . $doc . '"', $html );
		$this->assertStringContainsString( '[allowed_users][]" value="' . $editor . '"', $html );
		$this->assertStringNotContainsString( '[allowed_users][]" value="' . $sub . '"', $html );
	}

	public function test_a_listed_provider_editor_can_be_ticked_and_saved(): void {
		$doc = $this->provider_editor();
		$this->assertStringContainsString( 'value="' . $doc . '"', self::page() );

		update_option( Plugin::OPTION, array( 'allowed_users' => array( (string) $doc ), 'shown_users' => (string) $doc ) );

		$this->assertSame( array( $doc ), Plugin::settings()['allowed_users'] );
	}

	public function test_a_save_keeps_allowed_users_the_page_did_not_list_and_drops_unticked_ones(): void {
		$sub    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( Plugin::OPTION, array( 'allowed_users' => array( $sub, $editor ) ) );
		$html = self::page();
		$this->assertStringContainsString( 'Also allowed, not listed above: ' . get_userdata( $sub )->user_login . '. Saving keeps them.', $html );
		$this->assertSame( 1, preg_match( '/\[shown_users\]" value="([0-9,]*)"/', $html, $m ) );

		// The editor is listed and left unticked; the subscriber is not listed.
		update_option( Plugin::OPTION, array( 'shown_users' => $m[1] ) );

		$this->assertSame( array( $sub ), Plugin::settings()['allowed_users'] );
	}
}
