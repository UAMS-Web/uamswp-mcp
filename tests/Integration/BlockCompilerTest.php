<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Block_Compiler;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Requires the WP test suite (core blocks registered).
 */
final class BlockCompilerTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		// Older UAMS 2020 themes set their block whitelist with the old allowed_block_types hook, which
		// WordPress still applies but reports as deprecated. Expected here; the site does the same.
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' );
		}
	}

	public function test_prose_compiles_to_core_blocks(): void {
		$c   = new Block_Compiler();
		$out = $c->compile(
			array( array( 'type' => 'prose', 'markdown' => "# Title\n\nHello **world**.\n\n- one\n- two\n\n> quoted" ) ),
			null,
			'page'
		);
		$this->assertIsString( $out );
		$this->assertStringContainsString( '<!-- wp:heading {"level":2} -->', $out );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $out );
		$this->assertStringContainsString( '<!-- wp:list -->', $out );
		$this->assertStringContainsString( '<!-- wp:list-item -->', $out );
		$this->assertStringContainsString( '<!-- wp:quote -->', $out );
		$blocks = parse_blocks( $out );
		$this->assertSame( 'core/heading', $blocks[0]['blockName'] );
	}

	/**
	 * Phase 1 exit item: the compiler must emit what the block editor saves.
	 * The fixture was saved in the real editor on a local copy of the site (WordPress 7.0.5, ACF PRO 6.8.10)
	 * with the values in acf-cta-action-bar.sections.json. The editor stored the first block with
	 * "mode":"preview" although both blocks register mode "auto"; mode only changes the editor UI,
	 * so it is normalized before comparing.
	 */
	public function test_acf_blocks_match_editor_markup(): void {
		$registry = \WP_Block_Type_Registry::get_instance();
		if ( ! $registry->is_registered( 'acf/cta' ) || ! $registry->is_registered( 'acf/action-bar' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO and the uams-2020 theme blocks.' );
		}
		$dir      = __DIR__ . '/fixtures/';
		$sections = json_decode( (string) file_get_contents( $dir . 'acf-cta-action-bar.sections.json' ), true );
		$expected = (string) file_get_contents( $dir . 'acf-cta-action-bar.html' );
		$expected = str_replace( '"mode":"preview"', '"mode":"auto"', $expected );

		$out = ( new Block_Compiler() )->compile( $sections, null, 'page' );

		$this->assertIsString( $out );
		$this->assertSame( $expected, $out );
	}

	/**
	 * Text over a field's limit is refused, as the editor's inputs refuse it. A required field
	 * the chosen layout shows must be supplied (blank is allowed, as in the editor). Hidden
	 * fields (conditional logic not met) are not checked.
	 */
	public function test_acf_block_limits_and_conditional_required(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/image-side' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}
		$image  = self::factory()->attachment->create();
		$errors = static function ( array $fields ) use ( $image ) {
			$base = array(
				'side_heading'                => 'Heading',
				'side_image_position'         => 'left',
				'side_image_background_color' => 'bg-auto',
				'side_image'                  => array( 'side_image_image' => $image ),
				// The editor always saves the button group; without it the staging theme's template
				// throws, which the compiler now reports.
				'side_cta'                    => array(
					'side_cta_text'        => '',
					'side_cta_url'         => '',
					'side_cta_description' => '',
				),
			);
			$out  = ( new Block_Compiler() )->compile( array( array( 'type' => 'image-side', 'fields' => array_merge( $base, $fields ) ) ), null, 'page' );
			return is_wp_error( $out ) ? wp_list_pluck( $out->get_error_data()['errors'], 'message', 'field' ) : array();
		};
		$f      = 'sections[0].fields.';

		$this->assertSame( array(), $errors( array( 'side_text_layout' => 'body-only', 'side_layout_body_text' => str_repeat( 'b', 449 ) ) ) );
		$this->assertSame(
			array( $f . 'side_layout_body_text' => '450 characters; the limit is 449.' ),
			$errors( array( 'side_text_layout' => 'body-only', 'side_layout_body_text' => str_repeat( 'b', 450 ) ) )
		);
		$this->assertSame(
			array( $f . 'side_heading' => '51 characters; the limit is 50.' ),
			$errors( array( 'side_text_layout' => 'body-only', 'side_layout_body_text' => 'ok', 'side_heading' => str_repeat( 'h', 51 ) ) )
		);
		$this->assertSame( array( $f . 'side_layout_body_text' => 'Required.' ), $errors( array( 'side_text_layout' => 'body-only' ) ) );
		// Left blank on purpose, as editors do: accepted.
		$this->assertSame( array(), $errors( array( 'side_text_layout' => 'body-only', 'side_layout_body_text' => '' ) ) );
		// Link-list shows its own body field; the hidden body-only field is not checked, even over its limit.
		$this->assertSame(
			array(
				$f . 'side_layout_link_text' => 'Required.',
				$f . 'side_link_list'        => 'Required.',
			),
			$errors( array( 'side_text_layout' => 'link-list', 'side_layout_body_text' => str_repeat( 'b', 450 ) ) )
		);
	}

	public function test_unknown_section_type_is_an_error(): void {
		$c   = new Block_Compiler();
		$out = $c->compile( array( array( 'type' => 'not-a-block' ) ), null, 'page' );
		$this->assertWPError( $out );
	}

	public function test_a_site_that_allows_no_blocks_refuses_every_section(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sections = array( array( 'type' => 'prose', 'markdown' => 'Hello' ) );
		$c        = new Block_Compiler();
		$this->assertIsString( $c->compile( $sections, null, 'page' ), 'the default site allows prose' );

		add_filter( 'allowed_block_types_all', '__return_false', 999 ); // After the UAMS 2020 theme's list at 100 and 110.
		$out = $c->compile( $sections, null, 'page' );
		$this->assertWPError( $out );
		$this->assertSame(
			array( 'Block core/paragraph is not allowed: no blocks are allowed on this template.' ),
			wp_list_pluck( $out->get_error_data()['errors'], 'message' )
		);
	}

	public function test_template_whitelist_applies_to_new_pages_and_template_changes(): void {
		$registry = \WP_Block_Type_Registry::get_instance();
		if ( ! $registry->is_registered( 'acf/hero' ) || ! $registry->is_registered( 'acf/cta' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$hero = array( array( 'type' => 'hero', 'fields' => array() ) );
		$c    = new Block_Compiler();
		$this->assertWPError( $c->compile( $hero, null, 'page', 'templates/marketing.php' ), 'new marketing page refuses hero' );
		// An empty hero has other errors (it needs at least one slide); only the whitelist matters here.
		$blocked = static function ( $out ): bool {
			return is_wp_error( $out ) && (bool) preg_grep( '/not allowed on this template/', wp_list_pluck( $out->get_error_data()['errors'], 'message' ) );
		};
		$this->assertFalse( $blocked( $c->compile( $hero, null, 'page', 'default' ) ), 'new default page allows hero' );
		$this->assertFalse( $blocked( $c->compile( $hero, null, 'page' ) ), 'no template given: default' );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertWPError( $c->compile( $hero, $page, 'page', 'templates/marketing.php' ), 'switching an existing page to marketing' );
		update_post_meta( $page, '_wp_page_template', 'templates/marketing.php' );
		$this->assertWPError( $c->compile( $hero, $page, 'page' ), 'existing marketing page' );
		$this->assertFalse( $blocked( $c->compile( $hero, $page, 'page', 'default' ) ), 'switching a marketing page back to default' );
		$this->assertSame( '', (string) get_post_meta( PHP_INT_MAX, '_wp_page_template', true ), 'no override left behind' );
	}
}
