<?php

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Services\Block_Compiler;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Block_Compiler's field handling and section types, on a block of its own:
 * acf/zz-builder, with one field of each kind the compiler converts, and
 * acf/zz-bare, which has no field group. Both are registered for each test
 * and removed after it. Every block is allowed, unless a test narrows the
 * list. BlockCompilerTest covers the real theme blocks, the editor markup
 * and the template whitelists.
 *
 * Hand mutations of compile_section(), acf_block(), row_count_problem() and
 * flatten_into(), each applied alone and reverted: 38 of 40 fail at least one
 * test here, in BlockCompilerTest or in ContentTest (October 12, 2026, PHP
 * 8.4, WordPress 7.1.3). Two survive as equivalent, because the error they
 * follow already stops the compile: building a section block the whitelist
 * refused, and leaving the choice loop with break instead of return.
 *
 * Line 110 (no WP_Block_Editor_Context) is not run: that class exists from
 * WordPress 5.8, and the plugin needs 6.9.
 *
 * @see includes/services/class-block-compiler.php
 */
final class BlockCompilerFieldsTest extends IntegrationTestCase {

	/** @var bool|string[] What the allowed-blocks filters answer. */
	private $allowed = true;

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF PRO.' );
		}
		$old_hook = has_filter( 'allowed_block_types' ); // Read before this test adds its own filter.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = fn () => $this->allowed;
		add_filter( 'allowed_block_types_all', $answer, 999 ); // After the UAMS 2020 theme's list at 100 and 110.
		if ( $old_hook ) {
			// An older UAMS 2020 theme answers on the old hook, which runs after the new one; see BlockCompilerTest.
			$this->setExpectedDeprecated( 'allowed_block_types' );
			add_filter( 'allowed_block_types', $answer, 99 );
		}
		foreach ( array( 'acf/zz-builder', 'acf/zz-bare' ) as $name ) {
			register_block_type( $name, array( 'render_callback' => static fn () => '<div>ok</div>' ) );
		}
		$f = static fn ( string $name, string $type, array $more = array() ): array => array_merge( array( 'key' => "field_zzb_{$name}", 'name' => $name, 'label' => $name, 'type' => $type ), $more );
		acf_add_local_field_group(
			array(
				'key'      => 'group_zz_builder',
				'title'    => 'ZZ builder',
				'location' => array( array( array( 'param' => 'block', 'operator' => '==', 'value' => 'acf/zz-builder' ) ) ),
				'fields'   => array(
					$f( 'term', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'select' ) ),
					$f( 'terms', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'multi_select' ) ),
					$f( 'ticks', 'taxonomy', array( 'taxonomy' => 'category', 'field_type' => 'checkbox' ) ),
					$f( 'page', 'post_object', array( 'post_type' => array( 'page' ) ) ),
					$f( 'pages', 'post_object', array( 'post_type' => array( 'page' ), 'multiple' => 1 ) ),
					$f( 'links', 'relationship', array( 'post_type' => array( 'page' ) ) ),
					$f( 'photo', 'image' ),
					$f( 'doc', 'file' ),
					$f( 'pics', 'gallery' ),
					$f( 'pick', 'select', array( 'choices' => array( 'a' => 'A', '2' => 'Two' ) ) ),
					$f( 'picks', 'select', array( 'choices' => array( 'a' => 'A', 'b' => 'B', '3' => 'Three' ), 'multiple' => 1 ) ),
					$f( 'way', 'radio', array( 'choices' => array( 'left' => 'Left', 'right' => 'Right' ) ) ),
					$f( 'size', 'button_group', array( 'choices' => array( 'sm' => 'Small' ) ) ),
					$f( 'open', 'select', array( 'choices' => array() ) ),
					$f( 'rows', 'repeater', array( 'max' => 2, 'sub_fields' => array( $f( 'row_text', 'text' ) ) ) ),
					$f( 'rich', 'wysiwyg' ),
					$f( 'plain', 'text' ),
				),
			)
		);
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_remove_local_field_group' ) ) {
			acf_remove_local_field_group( 'group_zz_builder' );
		}
		foreach ( array( 'acf/zz-builder', 'acf/zz-bare' ) as $name ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		parent::tear_down();
	}

	private static function compile( array $sections, ?string $template = null ) {
		return ( new Block_Compiler() )->compile( $sections, null, 'page', $template );
	}

	/** The block's ACF data, without the _name => field key pairs. */
	private static function data( string $out ): array {
		$data = parse_blocks( $out )[0]['attrs']['data'];
		return array_filter( $data, static fn ( $k ) => '_' !== $k[0], ARRAY_FILTER_USE_KEY );
	}

	/** The errors of a refused compile, as path => message. */
	private function errors( $out ): array {
		$this->assertWPError( $out );
		$this->assertSame( 'uamswp_compile', $out->get_error_code() );
		return wp_list_pluck( $out->get_error_data()['errors'], 'message', 'field' );
	}

	/* Field conversion ---------------------------------------------------------- */

	public function test_each_field_kind_is_stored_as_the_editor_stores_it(): void {
		$heart = self::factory()->category->create( array( 'name' => 'Heart' ) );
		$lungs = self::factory()->category->create( array( 'name' => 'Lungs' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Clinic', 'post_name' => 'clinic' ) );
		$other = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Lab' ) );
		$photo = self::factory()->attachment->create_object( array( 'file' => 'a.jpg', 'post_mime_type' => 'image/jpeg' ) );
		$doc   = self::factory()->attachment->create_object( array( 'file' => 'a.pdf', 'post_mime_type' => 'application/pdf' ) );

		$out = self::compile(
			array(
				array(
					'type'   => 'zz-builder',
					'fields' => array(
						'term'  => 'Heart',
						'terms' => array( 'Heart', $lungs ),
						'ticks' => 'Lungs',
						'page'  => 'clinic',
						'pages' => array( $page, 'Lab' ),
						'links' => $other,
						'photo' => $photo,
						'doc'   => (string) $doc,
						'pics'  => array( $photo, $doc ),
						'pick'  => 2,
						'picks' => array( 'a', 3 ),
						'way'   => 'right',
						'size'  => 'sm',
						'open'  => 'anything',
						'rows'  => array( array( 'row_text' => 'One' ), array( 'row_text' => 'Two' ) ),
						'rich'  => '<p>Hi</p><script>bad()</script>',
						'plain' => 7,
					),
				),
			)
		);

		$this->assertSame(
			array(
				'term'            => (string) $heart,
				'terms'           => array( (string) $heart, (string) $lungs ),
				'ticks'           => array( (string) $lungs ),
				'page'            => (string) $page,
				'pages'           => array( (string) $page, (string) $other ),
				'links'           => array( (string) $other ),
				'photo'           => (string) $photo,
				'doc'             => (string) $doc,
				'pics'            => array( (string) $photo, (string) $doc ),
				'pick'            => '2',
				'picks'           => array( 'a', '3' ),
				'way'             => 'right',
				'size'            => 'sm',
				'open'            => 'anything',
				'rows_0_row_text' => 'One',
				'rows_1_row_text' => 'Two',
				'rows'            => 2,
				'rich'            => '<p>Hi</p>bad()',
				'plain'           => '7',
			),
			self::data( $out )
		);
		$this->assertSame( 'field_zzb_term', parse_blocks( $out )[0]['attrs']['data']['_term'] );
		$this->assertSame( 'auto', parse_blocks( $out )[0]['attrs']['mode'] );
	}

	/* Field errors --------------------------------------------------------------- */

	public function test_each_reference_that_is_not_there_is_reported_by_its_path(): void {
		self::factory()->category->create( array( 'name' => 'Heart care' ) );
		self::factory()->category->create( array( 'name' => 'Heart surgery' ) );

		$out = self::compile(
			array(
				array(
					'type'   => 'zz-builder',
					'fields' => array(
						'term'  => 'Heart',
						'pages' => array( 'zz no such page' ),
						'photo' => 'https://elsewhere.example/a.jpg',
						'pics'  => array( 'not an image' ),
					),
				),
			)
		);

		$this->assertSame(
			array(
				'sections[0].fields.term'  => '"Heart" matches several category terms; use the id or slug.',
				'sections[0].fields.pages' => 'No post matches "zz no such page".',
				'sections[0].fields.photo' => 'URL is not in the media library. Use media-from-url first (alt text is required).',
				'sections[0].fields.pics'  => 'Expected an attachment ID or media library URL.',
			),
			$this->errors( $out )
		);
		$this->assertSame( array( 'Heart care', 'Heart surgery' ), array_column( $out->get_error_data()['errors'][0]['candidates'], 'name' ), 'term candidates are passed on' );
	}

	public function test_a_post_reference_error_names_its_candidates(): void {
		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Clinic north' ) );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Clinic south' ) );
		self::factory()->post->create( array( 'post_title' => 'Clinic news' ) ); // A post: not a candidate for a page field.

		$out = self::compile( array( array( 'type' => 'zz-builder', 'fields' => array( 'page' => 'Clinic' ) ) ) );

		$this->assertSame( array( 'sections[0].fields.page' => '"Clinic" matches several posts; use the id.' ), $this->errors( $out ) );
		$this->assertSame( array( 'Clinic north', 'Clinic south' ), array_column( $out->get_error_data()['errors'][0]['candidates'], 'title' ) );
	}

	public function test_a_choice_that_is_not_offered_is_refused(): void {
		$this->assertSame(
			array(
				'sections[0].fields.pick'  => '"c" is not a valid choice. Choices: a, 2',
				'sections[0].fields.picks' => '"z" is not a valid choice. Choices: a, b, 3',
				'sections[0].fields.way'   => '"up" is not a valid choice. Choices: left, right',
			),
			$this->errors( self::compile( array( array( 'type' => 'zz-builder', 'fields' => array( 'pick' => 'c', 'picks' => array( 'a', 'z' ), 'way' => 'up' ) ) ) ) )
		);
	}

	public function test_too_many_rows_and_an_unknown_field_are_refused(): void {
		$this->assertSame(
			array(
				'sections[0].fields.nope' => 'Unknown field for acf/zz-builder. Fields: term, terms, ticks, page, pages, links, photo, doc, pics, pick, picks, way, size, open, rows, rich, plain',
				'sections[0].fields.nada' => 'Unknown field for acf/zz-builder. Fields: term, terms, ticks, page, pages, links, photo, doc, pics, pick, picks, way, size, open, rows, rich, plain',
				'sections[0].fields.rows' => '3 rows; this field needs at most 2.',
			),
			$this->errors( self::compile( array( array( 'type' => 'zz-builder', 'fields' => array( 'nope' => 1, 'nada' => 2, 'rows' => array( array(), array(), array() ) ) ) ) ) )
		);
	}

	public function test_a_block_without_a_field_group_is_refused(): void {
		$this->assertSame(
			array( 'sections[0]' => 'No ACF field group is attached to acf/zz-bare.' ),
			$this->errors( self::compile( array( array( 'type' => 'zz-bare' ) ) ) )
		);
	}

	/* Section types --------------------------------------------------------------- */

	public function test_a_section_needs_a_type(): void {
		$need = 'Each section needs a "type": prose, html, section, or a block name such as cta.';

		$this->assertSame(
			array( 'sections[0]' => $need, 'sections[1]' => $need ),
			$this->errors( self::compile( array( array( 'markdown' => 'no type' ), 'just text' ) ) )
		);
	}

	public function test_html_is_kept_safe_and_follows_the_allowed_blocks(): void {
		$out = self::compile( array( array( 'type' => 'html', 'html' => '<p class="x">Hi</p><script>bad()</script>' ) ) );
		$this->assertSame( '<!-- wp:html --><p class="x">Hi</p>bad()<!-- /wp:html -->', $out );

		$this->allowed = array( 'core/paragraph' );
		$this->assertSame(
			array( 'sections[0]' => 'Block core/html is not allowed on this template. Allowed: core/paragraph' ),
			$this->errors( self::compile( array( array( 'type' => 'html', 'html' => 'x' ) ) ) )
		);
	}

	public function test_a_site_that_allows_no_blocks_refuses_every_section(): void {
		$this->allowed = false;
		$this->assertSame(
			array( 'sections[0]' => 'Block core/html is not allowed: no blocks are allowed on this template.' ),
			$this->errors( self::compile( array( array( 'type' => 'html', 'html' => 'x' ) ) ) )
		);

		$this->allowed = true;
		$this->assertIsString( self::compile( array( array( 'type' => 'html', 'html' => 'x' ) ) ) );
	}

	public function test_a_section_wraps_its_children_in_a_uams_section_block(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/uams-section' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}

		$out = self::compile(
			array(
				array(
					'type'             => 'section',
					'heading'          => 'Our team',
					'hide_heading'     => 1,
					'background_color' => 'bg-gray',
					'sections'         => array(
						array( 'type' => 'prose', 'markdown' => 'One' ),
						array( 'type' => 'zz-builder', 'fields' => array( 'plain' => 'Two' ) ),
					),
				),
			)
		);
		$block = parse_blocks( $out )[0];

		$this->assertSame( 'acf/uams-section', $block['blockName'] );
		$this->assertSame( 'preview', $block['attrs']['mode'] );
		$this->assertSame( array( 'section_heading' => 'Our team', 'section_hide_heading' => '1', 'section_background_color' => 'bg-gray' ), array_intersect_key( $block['attrs']['data'], array_flip( array( 'section_heading', 'section_hide_heading', 'section_background_color' ) ) ) );
		$this->assertSame( array( 'core/paragraph', 'acf/zz-builder' ), array_column( $block['innerBlocks'], 'blockName' ) );
		$this->assertCount( 2, $block['innerContent'] );
	}

	public function test_a_section_takes_its_defaults_and_reports_its_children(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/uams-section' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}

		$data = parse_blocks( self::compile( array( array( 'type' => 'section' ) ) ) )[0]['attrs']['data'];
		$this->assertSame( array( '', '0', 'bg-auto' ), array( $data['section_heading'], $data['section_hide_heading'], $data['section_background_color'] ) );

		$this->assertSame(
			array( 'sections[0].sections[1]' => $this->errors( self::compile( array( array( 'markdown' => 'x' ) ) ) )['sections[0]'] ),
			$this->errors( self::compile( array( array( 'type' => 'section', 'sections' => array( array( 'type' => 'prose', 'markdown' => 'ok' ), array( 'markdown' => 'no type' ) ) ) ) ) )
		);
	}

	public function test_a_section_block_that_is_not_allowed_is_refused(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'acf/uams-section' ) ) {
			$this->markTestSkipped( 'Needs the uams-2020 theme blocks.' );
		}
		$this->allowed = array( 'core/paragraph' );

		$this->assertSame(
			array( 'sections[0]' => 'Block acf/uams-section is not allowed on this template. Allowed: core/paragraph' ),
			$this->errors( self::compile( array( array( 'type' => 'section', 'sections' => array( array( 'type' => 'prose', 'markdown' => 'ok' ) ) ) ) ) )
		);
	}
}
