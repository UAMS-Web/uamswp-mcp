<?php

namespace UamswpMcp\Tests\Integration;

use RuntimeException;
use UAMSWP\MCP\Services\Block_Compiler;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Fixes from the October 2, 2026 test run on the dev copy ("UAMS AI Tool Bugs Found in Testing")
 * and the image size gap found against communications.uams.edu/web/image-sizes-and-character-limits.
 */
final class ToolFixesTest extends IntegrationTestCase {

	/** Compiling runs the UAMS 2020 theme's old allowed_block_types hook; see BlockCompilerTest. */
	private function expect_theme_notice(): void {
		if ( has_filter( 'allowed_block_types' ) ) {
			$this->setExpectedDeprecated( 'allowed_block_types' );
		}
	}

	private static function errors( $out ): array {
		return is_wp_error( $out ) ? wp_list_pluck( (array) ( $out->get_error_data()['errors'] ?? array() ), 'message', 'field' ) : array();
	}

	/** A test-only ACF block whose template throws, with a text field and a size-limited image. */
	private function register_test_block(): void {
		if ( ! function_exists( 'acf_register_block_type' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO.' );
		}
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/zz-test' ) ) {
			return;
		}
		acf_register_block_type(
			array(
				'name'            => 'zz-test',
				'title'           => 'ZZ test',
				'render_callback' => static function () {
					if ( 'boom' === get_field( 'zz_text' ) ) {
						throw new RuntimeException( 'Template failed' );
					}
					echo 'ok';
				},
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_zz_test',
				'title'    => 'ZZ test',
				'fields'   => array(
					array( 'key' => 'field_zz_text', 'name' => 'zz_text', 'label' => 'Text', 'type' => 'text' ),
					array( 'key' => 'field_zz_image', 'name' => 'zz_image', 'label' => 'Image', 'type' => 'image', 'min_width' => 1000, 'min_height' => 500 ),
				),
				'location' => array( array( array( 'param' => 'block', 'operator' => '==', 'value' => 'acf/zz-test' ) ) ),
			)
		);
		add_filter(
			'allowed_block_types_all',
			static function ( $allowed ) {
				return is_array( $allowed ) ? array_merge( $allowed, array( 'acf/zz-test' ) ) : $allowed;
			},
			999
		);
	}

	public function test_get_schema_finds_blocks_whose_names_start_with_a_c_or_f(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/cta' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}
		foreach ( array( 'cta', 'acf/cta', 'action-bar', 'call-out' ) as $asked ) {
			$r = \UAMSWP\MCP\Abilities\Discovery::get_schema( array( 'block' => $asked ) );
			$this->assertIsArray( $r, $asked );
		}
		$this->assertSame( 'acf/cta', \UAMSWP\MCP\Abilities\Discovery::get_schema( array( 'block' => 'acf/cta' ) )['block'] );
		$this->assertWPError( \UAMSWP\MCP\Abilities\Discovery::get_schema( array( 'block' => 'not-a-block' ) ) );
	}

	public function test_repeater_row_count_and_unknown_group_keys(): void {
		$this->expect_theme_notice();
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/action-bar' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/acf-cta-action-bar.sections.json' ), true );
		$bar     = $fixture[1];
		$this->assertSame( 'action-bar', $bar['type'] );
		$one                                   = $bar;
		$one['fields']['action_bar_section']   = array_slice( $bar['fields']['action_bar_section'], 0, 1 );
		$this->assertSame(
			array( 'sections[0].fields.action_bar_section' => '1 row; this field needs 3 to 4.' ),
			self::errors( ( new Block_Compiler() )->compile( array( $one ), null, 'page' ) )
		);
		$five                                  = $bar;
		$five['fields']['action_bar_section']  = array_merge( $bar['fields']['action_bar_section'], $bar['fields']['action_bar_section'] );
		$five['fields']['action_bar_section']  = array_slice( $five['fields']['action_bar_section'], 0, 5 );
		$this->assertSame(
			array( 'sections[0].fields.action_bar_section' => '5 rows; this field needs 3 to 4.' ),
			self::errors( ( new Block_Compiler() )->compile( array( $five ), null, 'page' ) )
		);
		$this->assertSame( array(), self::errors( ( new Block_Compiler() )->compile( array( $bar ), null, 'page' ) ), 'the fixture itself is fine' );

		$typo                                                        = $bar;
		$typo['fields']['action_bar_section'][0]['action_bar_section_link'] = 'x';
		$errs = self::errors( ( new Block_Compiler() )->compile( array( $typo ), null, 'page' ) );
		$this->assertArrayHasKey( 'sections[0].fields.action_bar_section[0].action_bar_section_link', $errs );
		$this->assertStringStartsWith( 'Unknown field here. Fields: action_bar_section_heading', $errs['sections[0].fields.action_bar_section[0].action_bar_section_link'] );
	}

	public function test_section_kind_is_accepted_as_type(): void {
		$this->expect_theme_notice();
		$out = ( new Block_Compiler() )->compile( array( array( 'kind' => 'prose', 'markdown' => 'Hello.' ) ), null, 'page' );
		$this->assertIsString( $out );
		$this->assertStringContainsString( 'Hello.', $out );
	}

	public function test_a_block_that_throws_when_rendered_is_refused(): void {
		$this->expect_theme_notice();
		$this->register_test_block();
		$c = new Block_Compiler();
		$this->assertIsString( $c->compile( array( array( 'type' => 'zz-test', 'fields' => array( 'zz_text' => 'fine' ) ) ), null, 'page' ) );
		$errs = self::errors( $c->compile( array( array( 'type' => 'prose', 'markdown' => 'x' ), array( 'type' => 'zz-test', 'fields' => array( 'zz_text' => 'boom' ) ) ), null, 'page' ) );
		$this->assertCount( 1, $errs );
		$this->assertStringStartsWith( 'This block would break the page when shown: Template failed (ToolFixesTest.php:', $errs['sections[1]'] );
	}

	public function test_images_smaller_than_the_field_minimum_are_refused(): void {
		$this->expect_theme_notice();
		$this->register_test_block();
		$small = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $small, array( 'width' => 600, 'height' => 400 ) );
		$big = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $big, array( 'width' => 2000, 'height' => 1000 ) );
		$c = new Block_Compiler();
		$this->assertSame(
			array( 'sections[0].fields.zz_image' => "Image {$small} is 600x400; this field needs at least 1000x500." ),
			self::errors( $c->compile( array( array( 'type' => 'zz-test', 'fields' => array( 'zz_image' => $small ) ) ), null, 'page' ) )
		);
		$this->assertIsString( $c->compile( array( array( 'type' => 'zz-test', 'fields' => array( 'zz_image' => $big ) ) ), null, 'page' ) );
		$this->assertNull( \UAMSWP\MCP\Services\Acf_Schema::image_size_problem( array( 'min_width' => 1000 ), 'not an id' ) );
	}

	public function test_a_failure_after_the_save_says_so_and_is_recorded(): void {
		$this->expect_theme_notice();
		wp_get_abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$boom = static function () {
			throw new RuntimeException( 'Search indexing failed' );
		};
		add_action( 'wp_after_insert_post', $boom );
		$r = wp_get_ability( 'uamswp/create-page' )->execute( array( 'title' => 'Half saved', 'sections' => array( array( 'type' => 'prose', 'markdown' => 'Hi.' ) ) ) );
		remove_action( 'wp_after_insert_post', $boom );
		$this->assertWPError( $r );
		$this->assertStringStartsWith( 'Saved, but a later step failed: Search indexing failed (ToolFixesTest.php:', $r->get_error_message() );
		$this->assertMatchesRegularExpression( '/change #\d+ in Tools > AI Changes/', $r->get_error_message() );
		$saved = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'title' => 'Half saved', 'fields' => 'ids' ) );
		$this->assertCount( 1, $saved, 'the page itself was saved' );
	}

	public function test_outline_shows_link_urls(): void {
		$content = serialize_block(
			Block_Compiler::block(
				'acf/action-bar',
				array(
					'name' => 'acf/action-bar',
					'data' => array(
						'action_bar_section_0_action_bar_section_button_text' => 'Find a Doctor',
						'action_bar_section_0_action_bar_section_button_url'  => array( 'title' => '', 'url' => 'https://uamshealth.com/provider/', 'target' => '' ),
					),
				),
				''
			)
		);
		$fields = \UAMSWP\MCP\Services\Content_Reader::content_summary( $content, false )['outline'][0]['fields'];
		$this->assertSame( 'https://uamshealth.com/provider/', $fields['action_bar_section_0_action_bar_section_button_url'] );
	}
}
