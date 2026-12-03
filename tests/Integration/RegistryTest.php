<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Brand_Org;
use UAMSWP\MCP\Services\Plain_Search;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Registry's parts the ability tests do not reach: the enabled-categories
 * setting and a tool that throws. Also the hook setup of Brand_Org and
 * Plain_Search, which Plugin::boot() runs before any test starts.
 *
 * Hand mutations of the lines these tests cover, each applied alone and
 * reverted, every one failing a test here (October 12, 2026, PHP 8.4,
 * WordPress 7.1.3): ignoring the setting, not narrowing it to active
 * categories, taking the setting's order, registering an inactive category's
 * tools, not catching a throw, calling it saved, and the error text.
 *
 * @see includes/abilities/class-registry.php
 */
final class RegistryTest extends IntegrationTestCase {

	public function tear_down(): void {
		delete_option( Plugin::OPTION );
		parent::tear_down();
	}

	private static function enable( array $categories ): void {
		update_option( Plugin::OPTION, array_merge( Plugin::default_settings(), array( 'enabled_categories' => $categories ) ) );
	}

	public function test_the_setting_narrows_the_categories_to_those_also_active(): void {
		self::enable( array( 'zz-unknown', 'uamswp-content' ) );
		$this->assertSame( array( 'uamswp-content' ), Registry::active_categories(), 'only active ones' );
		self::enable( array( 'uamswp-content', 'uamswp-discovery' ) );
		$this->assertSame( array( 'uamswp-discovery', 'uamswp-content' ), Registry::active_categories(), 'in their own order, not the setting\'s' );

		self::enable( array() );
		$all = Registry::active_categories();
		$this->assertContains( 'uamswp-discovery', $all );
		$this->assertContains( 'uamswp-content', $all );
	}

	public function test_no_tools_are_registered_for_categories_that_are_off(): void {
		self::enable( array( 'zz-none' ) );
		$before = Registry::registered_names();

		Registry::register_abilities(); // Would report each tool as registered twice if it tried any.

		$this->assertSame( $before, Registry::registered_names() );
	}

	public function test_a_tool_that_throws_returns_an_error_with_where(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_get_abilities();
		$line = __LINE__ + 4; // The throw below.
		add_filter(
			'pre_option_blogname',
			static function () {
				throw new \RuntimeException( 'zz boom' );
			}
		);

		$out = wp_get_ability( 'uamswp/describe-site' )->execute( array() );

		$this->assertWPError( $out );
		$this->assertSame( 'uamswp_exception', $out->get_error_code() );
		$this->assertSame( 'Unexpected error: zz boom (RegistryTest.php:' . $line . ').', $out->get_error_message() );
	}

	public function test_brand_org_and_plain_search_hook_in(): void {
		Brand_Org::hooks();
		Plain_Search::hooks();

		foreach ( Brand_Org::FIELDS as $key ) {
			$this->assertSame( 10, has_filter( 'acf/load_field/key=' . $key, array( Brand_Org::class, 'show' ) ) );
		}
		$this->assertSame( 10, has_filter( 'relevanssi_search_ok', array( Plain_Search::class, 'relevanssi_search_ok' ) ) );
	}
}
